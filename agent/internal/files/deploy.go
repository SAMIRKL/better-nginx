package files

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"syscall"

	"betternginx/agent/internal/ops"
	"betternginx/agent/internal/policy"
)

const (
	maxChanges   = 200
	maxFileBytes = 2 << 20
)

// Change is one file action inside a deployment.
//
// ExpectedSHA256: nil = don't check, "" = file must not exist yet, "<hex>" = must match.
type Change struct {
	Path     string `json:"path"`
	Action   string `json:"action"` // write | delete | rename | symlink
	Content  string `json:"content,omitempty"`
	Mode     string `json:"mode,omitempty"` // octal, default 0644
	RenameTo string `json:"rename_to,omitempty"`
	// symlink: the link destination. must resolve inside the read roots
	LinkTarget     string  `json:"link_target,omitempty"`
	ExpectedSHA256 *string `json:"expected_sha256"`
}

type DeployParams struct {
	Changes  []Change `json:"changes"`
	TestOnly bool     `json:"test_only"`
	// nginx | php-fpm | none. what to test after writing
	Target string `json:"target"`
	// php-fpm binary to test with (target=php-fpm)
	PHPBinary string `json:"php_binary"`
	// systemd unit to reload for php-fpm, nginx always reloads its own
	Reload  bool   `json:"reload"`
	PHPUnit string `json:"php_unit"`

	// only set internally (backup restore), never from the socket
	AllowPrivateKeys bool `json:"-"`
	MaxChanges       int  `json:"-"`
}

type FileResult struct {
	Path          string `json:"path"`
	Action        string `json:"action"`
	RenameTo      string `json:"rename_to,omitempty"`
	ExistedBefore bool   `json:"existed_before"`
	BeforeSHA256  string `json:"before_sha256,omitempty"`
	AfterSHA256   string `json:"after_sha256,omitempty"`
}

type StepResult struct {
	OK     bool   `json:"ok"`
	Output string `json:"output"`
}

type DeployResult struct {
	// succeeded | tested | failed_test | failed_reload | conflict
	Status        string       `json:"status"`
	Files         []FileResult `json:"files"`
	Test          *StepResult  `json:"test,omitempty"`
	Reload        *StepResult  `json:"reload,omitempty"`
	RestoreStatus string       `json:"restore_status"` // not_needed | restored | restored_but_invalid | restore_failed
	RestoreTest   *StepResult  `json:"restore_test,omitempty"`
	Conflicts     []string     `json:"conflicts,omitempty"`
	Warnings      []string     `json:"warnings,omitempty"`
}

// Hooks lets the deployer test/reload without importing nginx/php packages
type Hooks struct {
	TestNginx   func(ctx context.Context) (bool, string, error)
	ReloadNginx func(ctx context.Context) (bool, string, []string, error)
	TestPHP     func(ctx context.Context, bin string) (bool, string, error)
	ReloadPHP   func(ctx context.Context, bin, unit string) (bool, string, error)
}

type Deployer struct {
	Policy   *policy.Policy
	LockPath string
	Hooks    Hooks
}

type original struct {
	path    string
	existed bool
	link    string
	content []byte
	mode    os.FileMode
	uid     int
	gid     int
}

func (d *Deployer) Deploy(ctx context.Context, p DeployParams) (DeployResult, error) {
	res := DeployResult{Files: []FileResult{}, RestoreStatus: "not_needed"}

	limit := maxChanges
	if p.MaxChanges > 0 {
		limit = p.MaxChanges
	}
	if len(p.Changes) == 0 || len(p.Changes) > limit {
		return res, ops.Errf("invalid_params", "need between 1 and %d changes", limit)
	}
	switch p.Target {
	case "nginx", "php-fpm", "none":
	default:
		return res, ops.Errf("invalid_params", "target must be nginx, php-fpm or none")
	}

	// --- validate everything before touching anything
	type planned struct {
		Change
		real     string
		renameTo string
		mode     os.FileMode
	}
	var plan []planned
	touched := map[string]bool{}
	for _, c := range p.Changes {
		real, err := d.Policy.Check(policy.Write, c.Path)
		if err != nil {
			return res, ops.Errf("path_denied", "%v", err)
		}
		// writing through a symlink (sites-enabled/x -> ../sites-available/x) has to
		// update the file it points to. renaming a temp file over the link would
		// replace it with a copy and leave sites-available silently stale.
		if c.Action == "write" {
			if fi, err := os.Lstat(real); err == nil && fi.Mode()&os.ModeSymlink != 0 {
				dest, err := filepath.EvalSymlinks(real)
				if err != nil {
					return res, ops.Errf("path_denied", "broken symlink %s", c.Path)
				}
				if dest, err = d.Policy.Check(policy.Write, dest); err != nil {
					return res, ops.Errf("path_denied", "%s points to %v", c.Path, err)
				}
				real = dest
			}
		}
		if touched[real] {
			return res, ops.Errf("invalid_params", "%s appears twice in one deployment", c.Path)
		}
		touched[real] = true
		pl := planned{Change: c, real: real, mode: 0o644}
		switch c.Action {
		case "write":
			if len(c.Content) > maxFileBytes {
				return res, ops.Errf("invalid_params", "%s is larger than %d bytes", c.Path, maxFileBytes)
			}
			if !p.AllowPrivateKeys && HasPrivateKey([]byte(c.Content)) {
				return res, ops.Errf("private_key", "refusing to write private key material through config deploy (%s)", c.Path)
			}
			if c.Mode != "" {
				var m uint32
				if _, err := fmt.Sscanf(c.Mode, "%o", &m); err != nil || m > 0o777 || m&0o002 != 0 {
					return res, ops.Errf("invalid_params", "bad mode %q for %s", c.Mode, c.Path)
				}
				pl.mode = os.FileMode(m)
			}
		case "delete":
		case "symlink":
			if c.LinkTarget == "" || !filepath.IsAbs(c.LinkTarget) {
				return res, ops.Errf("invalid_params", "symlink %s needs an absolute link_target", c.Path)
			}
			if _, err := d.Policy.Check(policy.Read, c.LinkTarget); err != nil {
				return res, ops.Errf("path_denied", "symlink target: %v", err)
			}
		case "rename":
			to, err := d.Policy.Check(policy.Write, c.RenameTo)
			if err != nil {
				return res, ops.Errf("path_denied", "%v", err)
			}
			if touched[to] {
				return res, ops.Errf("invalid_params", "%s appears twice in one deployment", c.RenameTo)
			}
			touched[to] = true
			pl.renameTo = to
		default:
			return res, ops.Errf("invalid_params", "unknown action %q", c.Action)
		}
		plan = append(plan, pl)
	}

	// --- lock: one deploy at a time across the whole box
	unlock, err := d.lock()
	if err != nil {
		return res, ops.Errf("lock_failed", "could not take deploy lock: %v", err)
	}
	defer unlock()

	// --- preconditions (hash checks) + remember originals
	var originals []original
	seenOrig := map[string]bool{}
	remember := func(path string) (original, error) {
		o := original{path: path, uid: -1, gid: -1}
		st, err := os.Lstat(path)
		if os.IsNotExist(err) {
			return o, nil
		}
		if err != nil {
			return o, err
		}
		if st.Mode()&os.ModeSymlink != 0 {
			o.existed = true
			o.link, err = os.Readlink(path)
			return o, err
		}
		if !st.Mode().IsRegular() {
			return o, fmt.Errorf("%s is not a regular file", path)
		}
		b, err := os.ReadFile(path)
		if err != nil {
			return o, err
		}
		o.existed, o.content, o.mode = true, b, st.Mode().Perm()
		if sys, ok := st.Sys().(*syscall.Stat_t); ok {
			o.uid, o.gid = int(sys.Uid), int(sys.Gid)
		}
		return o, nil
	}
	for _, pl := range plan {
		targets := []string{pl.real}
		if pl.renameTo != "" {
			targets = append(targets, pl.renameTo)
		}
		for _, t := range targets {
			if seenOrig[t] {
				continue
			}
			o, err := remember(t)
			if err != nil {
				return res, ops.Errf("read_failed", "%v", err)
			}
			seenOrig[t] = true
			originals = append(originals, o)
		}
		o := findOrig(originals, pl.real)
		if pl.ExpectedSHA256 != nil {
			want := *pl.ExpectedSHA256
			got := ""
			if o.existed {
				got = Sha256(o.content)
			}
			if want != got {
				res.Conflicts = append(res.Conflicts, pl.Path)
			}
		}
		if pl.Action == "rename" {
			if !o.existed {
				res.Conflicts = append(res.Conflicts, pl.Path)
			}
			if findOrig(originals, pl.renameTo).existed {
				res.Conflicts = append(res.Conflicts, pl.RenameTo)
			}
		}
	}
	if len(res.Conflicts) > 0 {
		res.Status = "conflict"
		return res, nil
	}

	// --- write
	restore := func() string {
		failed := false
		for _, o := range originals {
			if o.existed && o.link != "" {
				os.Remove(o.path)
				if err := os.Symlink(o.link, o.path); err != nil {
					failed = true
				}
			} else if o.existed {
				if err := WriteAtomic(o.path, o.content, o.mode, o.uid, o.gid); err != nil {
					failed = true
				}
			} else if _, err := os.Lstat(o.path); err == nil {
				if err := os.Remove(o.path); err != nil {
					failed = true
				}
			}
		}
		if failed {
			return "restore_failed"
		}
		return "restored"
	}

	for _, pl := range plan {
		o := findOrig(originals, pl.real)
		fr := FileResult{Path: pl.Path, Action: pl.Action, RenameTo: pl.RenameTo, ExistedBefore: o.existed}
		if o.existed && o.link == "" {
			fr.BeforeSHA256 = Sha256(o.content)
		}
		var err error
		switch pl.Action {
		case "write":
			uid, gid := -1, -1
			if o.existed {
				uid, gid = o.uid, o.gid
			}
			mode := pl.mode
			if o.existed && o.link == "" && pl.Mode == "" {
				mode = o.mode
			}
			err = WriteAtomic(pl.real, []byte(pl.Content), mode, uid, gid)
			fr.AfterSHA256 = Sha256([]byte(pl.Content))
		case "delete":
			if o.existed {
				err = os.Remove(pl.real)
			}
		case "symlink":
			if o.existed {
				err = os.Remove(pl.real)
			}
			if err == nil {
				if err = os.MkdirAll(filepath.Dir(pl.real), 0o755); err == nil {
					err = os.Symlink(pl.LinkTarget, pl.real)
				}
			}
		case "rename":
			if err = os.MkdirAll(filepath.Dir(pl.renameTo), 0o755); err == nil {
				err = os.Rename(pl.real, pl.renameTo)
			}
			fr.AfterSHA256 = fr.BeforeSHA256
		}
		if err != nil {
			res.RestoreStatus = restore()
			res.Status = "failed_write"
			return res, ops.ErrWith("write_failed", fmt.Sprintf("writing %s failed: %v", pl.Path, err), res)
		}
		res.Files = append(res.Files, fr)
	}

	// --- test
	test := func() (bool, string, error) {
		switch p.Target {
		case "nginx":
			return d.Hooks.TestNginx(ctx)
		case "php-fpm":
			return d.Hooks.TestPHP(ctx, p.PHPBinary)
		}
		return true, "no test for target none", nil
	}
	ok, out, err := test()
	if err != nil {
		ok, out = false, err.Error()
	}
	res.Test = &StepResult{OK: ok, Output: out}

	retest := func() {
		rok, rout, rerr := test()
		if rerr != nil {
			rok, rout = false, rerr.Error()
		}
		res.RestoreTest = &StepResult{OK: rok, Output: rout}
		if res.RestoreStatus == "restored" && !rok {
			// the tree was already broken before we came, say it clearly
			res.RestoreStatus = "restored_but_invalid"
		}
	}

	if !ok {
		res.Status = "failed_test"
		res.RestoreStatus = restore()
		retest()
		return res, nil
	}

	if p.TestOnly {
		res.Status = "tested"
		res.RestoreStatus = restore()
		retest()
		return res, nil
	}

	// --- apply + verify
	if p.Reload {
		var rok bool
		var rout string
		var warnings []string
		var rerr error
		switch p.Target {
		case "nginx":
			rok, rout, warnings, rerr = d.Hooks.ReloadNginx(ctx)
		case "php-fpm":
			rok, rout, rerr = d.Hooks.ReloadPHP(ctx, p.PHPBinary, p.PHPUnit)
		default:
			rok = true
		}
		if rerr != nil {
			rok, rout = false, strings.TrimSpace(rout+"\n"+rerr.Error())
		}
		res.Reload = &StepResult{OK: rok, Output: rout}
		res.Warnings = warnings
		if !rok {
			res.Status = "failed_reload"
			res.RestoreStatus = restore()
			retest()
			// bring the running server back onto the restored config
			if res.RestoreTest != nil && res.RestoreTest.OK {
				switch p.Target {
				case "nginx":
					d.Hooks.ReloadNginx(ctx)
				case "php-fpm":
					d.Hooks.ReloadPHP(ctx, p.PHPBinary, p.PHPUnit)
				}
			}
			return res, nil
		}
	}

	res.Status = "succeeded"
	return res, nil
}

func findOrig(list []original, path string) original {
	for _, o := range list {
		if o.path == path {
			return o
		}
	}
	return original{path: path}
}

func (d *Deployer) lock() (func(), error) {
	if err := os.MkdirAll(filepath.Dir(d.LockPath), 0o750); err != nil {
		return nil, err
	}
	f, err := os.OpenFile(d.LockPath, os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, err
	}
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX); err != nil {
		f.Close()
		return nil, err
	}
	return func() {
		syscall.Flock(int(f.Fd()), syscall.LOCK_UN)
		f.Close()
	}, nil
}
