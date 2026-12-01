package update

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"runtime"
	"sort"
	"strings"
	"sync"
	"syscall"
	"time"

	"betternginx/agent/internal/ops"
)

// System is what an update needs from the host. The app wires systemctl and
// frankenphp in; tests use a fake.
type System interface {
	Stop(ctx context.Context, unit string) error
	Start(ctx context.Context, unit string) error
	// Artisan runs `php artisan <args>` of the current release as the panel user.
	Artisan(ctx context.Context, args ...string) (string, error)
	// ResetCaches deletes Laravel's bootstrap caches (config, routes, ...). They hold
	// absolute paths of the release they were built in, so after a switch artisan
	// would otherwise run with the other release's paths, migrations included.
	ResetCaches() error
	// Healthy waits until the panel answers (and its units are active) or ctx ends.
	Healthy(ctx context.Context) error
}

// stop order; start is the reverse, so the web panel is up before the worker
var Units = []string{"better-nginx-worker", "better-nginx-scheduler", "better-nginx-panel"}

var nameRe = regexp.MustCompile(`^better-nginx-([0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.]{1,20})?)-linux-(amd64|arm64)\.tar\.gz$`)

type Manager struct {
	InstallDir string // /opt/better-nginx: releases/<version>, current -> releases/<version>
	DataDir    string // /var/lib/better-nginx
	PublicKey  string // release key, root owned
	DBPath     string // the panel's sqlite file
	EnvFile    string // linked as backend/.env in every release
	Fallback   string // version to report when there is no release.json (dev builds)
	Sys        System
	Restart    func() // restarts the agent itself (new binary) after a finished update

	mu      sync.Mutex
	running bool
	// set between a finished update and the agent's restart: a rollback started in
	// that window would be cut off by the restart
	restarting bool
	now        func() time.Time
}

type Info struct {
	Name      string `json:"name"`
	Version   string `json:"version"`
	Arch      string `json:"arch"`
	BuiltAt   string `json:"built_at"`
	Commit    string `json:"commit"`
	Changelog string `json:"changelog"`
	Size      int64  `json:"size"`
	SHA256    string `json:"sha256"`
	Current   string `json:"current"`
	Newer     bool   `json:"newer"`
}

type Step struct {
	At      string `json:"at"`
	Message string `json:"message"`
	Error   bool   `json:"error,omitempty"`
}

type State struct {
	ID         string `json:"id"`
	Kind       string `json:"kind"`   // update | rollback
	Status     string `json:"status"` // running | succeeded | failed | interrupted
	From       string `json:"from"`
	To         string `json:"to"`
	StartedAt  string `json:"started_at"`
	FinishedAt string `json:"finished_at,omitempty"`
	Error      string `json:"error,omitempty"`
	RolledBack bool   `json:"rolled_back"`
	Snapshot   string `json:"snapshot,omitempty"`
	Steps      []Step `json:"steps"`
}

func (m *Manager) dir(parts ...string) string {
	return filepath.Join(append([]string{m.DataDir, "updates"}, parts...)...)
}
func (m *Manager) Incoming() string        { return m.dir("incoming") }
func (m *Manager) release(v string) string { return filepath.Join(m.InstallDir, "releases", v) }
func (m *Manager) current() string         { return filepath.Join(m.InstallDir, "current") }
func (m *Manager) clock() time.Time {
	if m.now != nil {
		return m.now()
	}
	return time.Now()
}

// CurrentVersion is the version `current` points at.
func (m *Manager) CurrentVersion() string {
	b, err := os.ReadFile(filepath.Join(m.current(), "release.json"))
	if err == nil {
		var mf Manifest
		if json.Unmarshal(b, &mf) == nil && ValidVersion(mf.Version) {
			return mf.Version
		}
	}
	return m.Fallback
}

// openNoFollow opens a regular file that is not a symlink.
func openNoFollow(path string) (*os.File, os.FileInfo, error) {
	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW, 0)
	if err != nil {
		return nil, nil, err
	}
	st, err := f.Stat()
	if err != nil || !st.Mode().IsRegular() {
		f.Close()
		return nil, nil, fmt.Errorf("%s is not a regular file", path)
	}
	return f, st, nil
}

func parseName(name string) (version, arch string, err error) {
	m := nameRe.FindStringSubmatch(name)
	if m == nil || filepath.Base(name) != name {
		return "", "", ops.Errf("invalid_params", "package name must look like better-nginx-1.2.3-linux-amd64.tar.gz")
	}
	return m[1], m[2], nil
}

// Inspect verifies a package in dir and reads its manifest.
func (m *Manager) inspectIn(dir, name string) (Info, Sidecar, error) {
	version, arch, err := parseName(name)
	if err != nil {
		return Info{}, Sidecar{}, err
	}
	if arch != runtime.GOARCH {
		return Info{}, Sidecar{}, ops.Errf("wrong_arch", "the package is for %s, this server is %s", arch, runtime.GOARCH)
	}
	sigF, _, err := openNoFollow(filepath.Join(dir, name+".sig"))
	if err != nil {
		return Info{}, Sidecar{}, ops.Errf("not_found", "signature file: %v", err)
	}
	sc, err := ParseSidecar(sigF)
	sigF.Close()
	if err != nil {
		return Info{}, Sidecar{}, ops.Errf("bad_signature", "%v", err)
	}
	if sc.Version != version || sc.Arch != arch {
		return Info{}, sc, ops.Errf("bad_signature", "the signature is for %s %s, the file name says %s %s", sc.Version, sc.Arch, version, arch)
	}
	pub, err := LoadPublicKey(m.PublicKey)
	if err != nil {
		return Info{}, sc, ops.Errf("no_release_key", "%v", err)
	}
	pkg, st, err := openNoFollow(filepath.Join(dir, name))
	if err != nil {
		return Info{}, sc, ops.Errf("not_found", "package: %v", err)
	}
	defer pkg.Close()
	if err := Verify(pkg, sc, pub); err != nil {
		return Info{}, sc, ops.Errf("bad_signature", "%v", err)
	}
	if _, err := pkg.Seek(0, io.SeekStart); err != nil {
		return Info{}, sc, err
	}
	mf, err := ReadManifest(pkg, version)
	if err != nil {
		return Info{}, sc, ops.Errf("bad_package", "%v", err)
	}
	cur := m.CurrentVersion()
	return Info{
		Name: name, Version: version, Arch: arch, BuiltAt: mf.BuiltAt, Commit: mf.Commit, Changelog: mf.Changelog,
		Size: st.Size(), SHA256: sc.SHA256, Current: cur, Newer: !ValidVersion(cur) || Compare(version, cur) > 0,
	}, sc, nil
}

func (m *Manager) Inspect(name string) (Info, error) {
	info, _, err := m.inspectIn(m.Incoming(), name)
	return info, err
}

// Packages lists what's waiting in incoming (names only, not verified).
func (m *Manager) Packages() []string {
	out := []string{}
	ents, _ := os.ReadDir(m.Incoming())
	for _, e := range ents {
		if nameRe.MatchString(e.Name()) {
			out = append(out, e.Name())
		}
	}
	return out
}

// Start copies the package out of the panel-writable incoming dir, verifies the
// copy (so it can't be swapped afterwards) and runs the update in the background.
func (m *Manager) Start(name string, allowDowngrade bool) (State, error) {
	if err := m.lock(); err != nil {
		return State{}, err
	}
	started := false
	defer func() {
		if !started {
			m.setRunning(false)
		}
	}()

	if _, _, err := parseName(name); err != nil {
		return State{}, err
	}
	staging := m.dir("staging")
	os.RemoveAll(staging)
	if err := os.MkdirAll(staging, 0o700); err != nil {
		return State{}, err
	}
	for _, f := range []string{name, name + ".sig"} {
		if err := copyNoFollow(filepath.Join(m.Incoming(), f), filepath.Join(staging, f)); err != nil {
			return State{}, ops.Errf("not_found", "%v", err)
		}
	}
	info, _, err := m.inspectIn(staging, name)
	if err != nil {
		return State{}, err
	}
	cur := m.CurrentVersion()
	if info.Version == cur {
		return State{}, ops.Errf("already_installed", "%s is already installed", cur)
	}
	if ValidVersion(cur) && Compare(info.Version, cur) < 0 && !allowDowngrade {
		return State{}, ops.Errf("downgrade", "%s is older than the installed %s", info.Version, cur)
	}

	st := m.newState("update", cur, info.Version)
	m.step(&st, "Package verified: "+info.SHA256, false)
	started = true
	go m.runUpdate(st, filepath.Join(staging, name), name)
	return st, nil
}

func (m *Manager) lock() error {
	m.mu.Lock()
	defer m.mu.Unlock()
	switch {
	case m.running:
		return ops.Errf("update_running", "an update or rollback is already running")
	case m.restarting:
		return ops.Errf("update_running", "the agent is restarting after an update, try again in a few seconds")
	}
	m.running = true
	return nil
}

func (m *Manager) setRunning(v bool) {
	m.mu.Lock()
	m.running = v
	m.mu.Unlock()
}

func (m *Manager) newState(kind, from, to string) State {
	now := m.clock().UTC()
	return State{ID: now.Format("20060102-150405"), Kind: kind, Status: "running", From: from, To: to, StartedAt: now.Format(time.RFC3339), Steps: []Step{}}
}

func (m *Manager) step(st *State, msg string, isErr bool) {
	st.Steps = append(st.Steps, Step{At: m.clock().UTC().Format(time.RFC3339), Message: msg, Error: isErr})
	m.save(st)
}

func (m *Manager) save(st *State) {
	os.MkdirAll(m.dir(), 0o755)
	b, _ := json.MarshalIndent(st, "", "  ")
	writeAtomic(m.dir("state.json"), b, 0o644)
}

func (m *Manager) Status() (*State, error) {
	b, err := os.ReadFile(m.dir("state.json"))
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var st State
	return &st, json.Unmarshal(b, &st)
}

func (m *Manager) History() []State {
	var h []State
	if b, err := os.ReadFile(m.dir("history.json")); err == nil {
		json.Unmarshal(b, &h)
	}
	if h == nil {
		h = []State{}
	}
	return h
}

func (m *Manager) finish(st *State, status string, err error) {
	st.Status = status
	st.FinishedAt = m.clock().UTC().Format(time.RFC3339)
	if err != nil {
		st.Error = err.Error()
	}
	m.save(st)
	h := append([]State{*st}, m.History()...)
	if len(h) > 50 {
		h = h[:50]
	}
	b, _ := json.MarshalIndent(h, "", "  ")
	writeAtomic(m.dir("history.json"), b, 0o644)
}

// Recover marks an update that was running when the agent stopped.
func (m *Manager) Recover() {
	st, err := m.Status()
	if err != nil || st == nil || st.Status != "running" {
		return
	}
	m.step(st, "The agent stopped while this was running. Check `better-nginx status`; the previous release is still in "+filepath.Join(m.InstallDir, "releases"), true)
	m.finish(st, "interrupted", fmt.Errorf("interrupted"))
}

func (m *Manager) runUpdate(st State, pkg, name string) {
	defer m.setRunning(false)
	ctx, cancel := context.WithTimeout(context.Background(), 20*time.Minute)
	defer cancel()

	from, to := st.From, st.To
	newDir := m.release(to)
	switched, migrated, stopped := false, false, false

	fail := func(err error) {
		m.step(&st, "Failed: "+err.Error(), true)
		// put the old release back in place
		if stopped {
			if switched {
				if e := m.switchTo(from); e != nil {
					m.step(&st, "Could not switch back to "+from+": "+e.Error(), true)
				} else {
					m.step(&st, "Switched back to "+from, false)
				}
			}
			if migrated && st.Snapshot != "" {
				if e := m.restoreDB(st.Snapshot); e != nil {
					m.step(&st, "Could not restore the database: "+e.Error(), true)
				} else {
					m.step(&st, "Database restored from before the update", false)
				}
			}
			if switched {
				// the caches were built by the new code
				if out, e := m.Sys.Artisan(ctx, "optimize"); e != nil {
					m.step(&st, "artisan optimize on "+from+" failed: "+e.Error()+" "+out, true)
				}
			}
			ok := m.startUnits(ctx, &st) == nil && m.health(ctx, &st) == nil
			st.RolledBack = ok
			if ok {
				m.step(&st, from+" is running again", false)
			}
		}
		os.RemoveAll(newDir + ".partial")
		// unless switching back failed and it is what's running now
		if m.CurrentVersion() != to {
			os.RemoveAll(newDir)
		}
		m.finish(&st, "failed", err)
	}

	m.step(&st, "Unpacking "+to, false)
	os.RemoveAll(newDir + ".partial")
	if err := os.MkdirAll(filepath.Dir(newDir), 0o755); err != nil {
		fail(err)
		return
	}
	f, _, err := openNoFollow(pkg)
	if err != nil {
		fail(err)
		return
	}
	err = Extract(f, to, newDir+".partial")
	f.Close()
	if err != nil {
		fail(fmt.Errorf("unpacking: %w", err))
		return
	}
	os.RemoveAll(newDir)
	if err := os.Rename(newDir+".partial", newDir); err != nil {
		fail(err)
		return
	}
	if m.EnvFile != "" {
		os.Remove(filepath.Join(newDir, "backend", ".env"))
		if err := os.Symlink(m.EnvFile, filepath.Join(newDir, "backend", ".env")); err != nil {
			fail(err)
			return
		}
	}

	m.step(&st, "Stopping the panel", false)
	stopped = true
	for _, u := range Units {
		if err := m.Sys.Stop(ctx, u); err != nil {
			fail(fmt.Errorf("stopping %s: %w", u, err))
			return
		}
	}

	snap, err := m.snapshotDB(from, to)
	if err != nil {
		fail(fmt.Errorf("database copy: %w", err))
		return
	}
	st.Snapshot = snap
	m.step(&st, "Database copied to "+snap, false)

	if err := m.switchTo(to); err != nil {
		fail(err)
		return
	}
	switched = true
	m.step(&st, "Switched to "+to, false)

	migrated = true
	if out, err := m.Sys.Artisan(ctx, "migrate", "--force", "--no-interaction"); err != nil {
		fail(fmt.Errorf("migrations: %v %s", err, tail(out)))
		return
	}
	m.step(&st, "Migrations ran", false)
	if out, err := m.Sys.Artisan(ctx, "optimize"); err != nil {
		fail(fmt.Errorf("artisan optimize: %v %s", err, tail(out)))
		return
	}

	if err := m.startUnits(ctx, &st); err != nil {
		fail(err)
		return
	}
	if err := m.health(ctx, &st); err != nil {
		fail(err)
		return
	}

	m.step(&st, to+" is running", false)
	os.RemoveAll(m.dir("staging"))
	os.Remove(filepath.Join(m.Incoming(), name))
	os.Remove(filepath.Join(m.Incoming(), name+".sig"))
	m.prune(to, from)
	m.finish(&st, "succeeded", nil)
	m.restartSelf()
}

// Rollback goes back to the release before the last update, with the database
// as it was before that update. Changes made in the panel since are lost.
func (m *Manager) Rollback() (State, error) {
	if err := m.lock(); err != nil {
		return State{}, err
	}

	var last *State
	for _, h := range m.History() {
		if h.Kind == "update" && h.Status == "succeeded" {
			last = &h
			break
		}
	}
	cur := m.CurrentVersion()
	switch {
	case last == nil:
		m.setRunning(false)
		return State{}, ops.Errf("nothing_to_roll_back", "no finished update to roll back")
	case last.To != cur:
		m.setRunning(false)
		return State{}, ops.Errf("nothing_to_roll_back", "the last update installed %s but %s is running", last.To, cur)
	}
	if _, err := os.Stat(filepath.Join(m.release(last.From), "release.json")); err != nil {
		m.setRunning(false)
		return State{}, ops.Errf("previous_missing", "release %s is no longer on disk", last.From)
	}
	if _, err := os.Stat(last.Snapshot); last.Snapshot == "" || err != nil {
		m.setRunning(false)
		return State{}, ops.Errf("previous_missing", "the database copy from before %s is gone", last.To)
	}
	st := m.newState("rollback", cur, last.From)
	st.Snapshot = last.Snapshot
	m.step(&st, "Rolling back to "+last.From, false)
	go m.runRollback(st)
	return st, nil
}

func (m *Manager) runRollback(st State) {
	defer m.setRunning(false)
	ctx, cancel := context.WithTimeout(context.Background(), 15*time.Minute)
	defer cancel()

	m.step(&st, "Stopping the panel", false)
	for _, u := range Units {
		if err := m.Sys.Stop(ctx, u); err != nil {
			m.step(&st, err.Error(), true)
			m.startUnits(ctx, &st)
			m.finish(&st, "failed", fmt.Errorf("stopping %s: %w", u, err))
			return
		}
	}
	// keep what's there now, in case going back has to be undone by hand
	aside, err := m.snapshotDB(st.From, "rollback")
	if err == nil {
		m.step(&st, "Current database kept in "+aside, false)
	}
	steps := []func() error{
		func() error {
			if err := m.restoreDB(st.Snapshot); err != nil {
				return err
			}
			m.step(&st, "Database restored from "+st.Snapshot, false)
			return nil
		},
		func() error {
			if err := m.switchTo(st.To); err != nil {
				return err
			}
			m.step(&st, "Switched to "+st.To, false)
			return nil
		},
		func() error {
			out, err := m.Sys.Artisan(ctx, "optimize")
			if err != nil {
				return fmt.Errorf("artisan optimize: %v %s", err, tail(out))
			}
			return nil
		},
		func() error { return m.startUnits(ctx, &st) },
		func() error { return m.health(ctx, &st) },
	}
	for _, s := range steps {
		if err := s(); err != nil {
			m.step(&st, "Failed: "+err.Error()+". The files of both releases and both databases are still on disk.", true)
			m.finish(&st, "failed", err)
			return
		}
	}
	m.step(&st, st.To+" is running", false)
	m.finish(&st, "succeeded", nil)
	m.restartSelf()
}

func (m *Manager) startUnits(ctx context.Context, st *State) error {
	m.step(st, "Starting the panel", false)
	for i := len(Units) - 1; i >= 0; i-- {
		if err := m.Sys.Start(ctx, Units[i]); err != nil {
			return fmt.Errorf("starting %s: %w", Units[i], err)
		}
	}
	return nil
}

func (m *Manager) health(ctx context.Context, st *State) error {
	hctx, cancel := context.WithTimeout(ctx, 90*time.Second)
	defer cancel()
	if err := m.Sys.Healthy(hctx); err != nil {
		return fmt.Errorf("the panel did not come up: %w", err)
	}
	m.step(st, "The panel answers", false)
	return nil
}

func (m *Manager) restartSelf() {
	if m.Restart == nil {
		return
	}
	m.mu.Lock()
	m.restarting = true
	m.mu.Unlock()
	// let the last status requests see the result first
	time.AfterFunc(2*time.Second, func() {
		m.Restart()
		m.mu.Lock()
		m.restarting = false
		m.mu.Unlock()
	})
}

// switchTo points current at releases/<v> with one rename.
func (m *Manager) switchTo(v string) error {
	target := m.release(v)
	if _, err := os.Stat(filepath.Join(target, "release.json")); err != nil {
		return fmt.Errorf("release %s is not on disk", v)
	}
	tmp := m.current() + ".new"
	os.Remove(tmp)
	if err := os.Symlink(filepath.Join("releases", v), tmp); err != nil {
		return err
	}
	if err := os.Rename(tmp, m.current()); err != nil {
		return err
	}
	return m.Sys.ResetCaches()
}

func (m *Manager) snapshotDB(from, to string) (string, error) {
	dir := m.dir("snapshots", fmt.Sprintf("%s-%s-to-%s", m.clock().UTC().Format("20060102-150405"), from, to))
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return "", err
	}
	for _, sfx := range []string{"", "-wal", "-shm"} {
		src := m.DBPath + sfx
		if _, err := os.Lstat(src); errors.Is(err, os.ErrNotExist) && sfx != "" {
			continue
		}
		if err := copyNoFollow(src, filepath.Join(dir, filepath.Base(src))); err != nil {
			return "", err
		}
	}
	m.pruneSnapshots()
	return dir, nil
}

func (m *Manager) restoreDB(dir string) error {
	base := filepath.Base(m.DBPath)
	if _, err := os.Stat(filepath.Join(dir, base)); err != nil {
		return err
	}
	st, err := os.Stat(m.DBPath)
	if err != nil {
		return err
	}
	for _, sfx := range []string{"-wal", "-shm"} {
		os.Remove(m.DBPath + sfx)
	}
	for _, sfx := range []string{"", "-wal", "-shm"} {
		src := filepath.Join(dir, base+sfx)
		if _, err := os.Stat(src); err != nil {
			continue
		}
		if err := copyNoFollow(src, m.DBPath+sfx+".restore"); err != nil {
			return err
		}
		// same owner and mode as the live file, the panel user must keep writing it
		if sys, ok := st.Sys().(*syscall.Stat_t); ok {
			os.Chown(m.DBPath+sfx+".restore", int(sys.Uid), int(sys.Gid))
		}
		os.Chmod(m.DBPath+sfx+".restore", st.Mode().Perm())
		if err := os.Rename(m.DBPath+sfx+".restore", m.DBPath+sfx); err != nil {
			return err
		}
	}
	return nil
}

// keep the running release, the one before it and the newest other one
func (m *Manager) prune(keep ...string) {
	ents, err := os.ReadDir(filepath.Join(m.InstallDir, "releases"))
	if err != nil {
		return
	}
	type rel struct {
		name string
		mod  time.Time
	}
	var others []rel
	for _, e := range ents {
		if !e.IsDir() || contains(keep, e.Name()) {
			continue
		}
		info, err := e.Info()
		if err != nil {
			continue
		}
		others = append(others, rel{e.Name(), info.ModTime()})
	}
	sort.Slice(others, func(i, j int) bool { return others[i].mod.After(others[j].mod) })
	for i, r := range others {
		if i >= 1 || strings.HasSuffix(r.name, ".partial") {
			os.RemoveAll(filepath.Join(m.InstallDir, "releases", r.name))
		}
	}
}

func (m *Manager) pruneSnapshots() {
	ents, err := os.ReadDir(m.dir("snapshots"))
	if err != nil {
		return
	}
	names := []string{}
	for _, e := range ents {
		names = append(names, e.Name())
	}
	sort.Sort(sort.Reverse(sort.StringSlice(names)))
	// the history points at the newest ones; older copies only cost disk
	for i, n := range names {
		if i >= 6 {
			os.RemoveAll(m.dir("snapshots", n))
		}
	}
}

func contains(list []string, s string) bool {
	for _, x := range list {
		if x == s {
			return true
		}
	}
	return false
}

func tail(s string) string {
	s = strings.TrimSpace(s)
	if len(s) > 2000 {
		s = "…" + s[len(s)-2000:]
	}
	return s
}

func copyNoFollow(src, dst string) error {
	in, _, err := openNoFollow(src)
	if err != nil {
		return err
	}
	defer in.Close()
	out, err := os.OpenFile(dst, os.O_WRONLY|os.O_CREATE|os.O_TRUNC, 0o600)
	if err != nil {
		return err
	}
	if _, err := io.Copy(out, in); err != nil {
		out.Close()
		return err
	}
	if err := out.Sync(); err != nil {
		out.Close()
		return err
	}
	return out.Close()
}

func writeAtomic(path string, b []byte, mode os.FileMode) error {
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, b, mode); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}
