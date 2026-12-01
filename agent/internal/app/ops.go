package app

import (
	"context"
	"encoding/json"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"

	"betternginx/agent/internal/acme"
	"betternginx/agent/internal/backup"
	"betternginx/agent/internal/certs"
	"betternginx/agent/internal/files"
	"betternginx/agent/internal/logs"
	"betternginx/agent/internal/metrics"
	"betternginx/agent/internal/nginx"
	"betternginx/agent/internal/ops"
	"betternginx/agent/internal/policy"
	"betternginx/agent/internal/services"
)

type none struct{}

// h adapts a typed handler to ops.Handler with strict param decoding
func h[P any](fn func(ctx context.Context, p P) (any, error)) ops.Handler {
	return func(ctx context.Context, raw json.RawMessage) (any, error) {
		p, err := ops.Decode[P](raw)
		if err != nil {
			return nil, err
		}
		return fn(ctx, p)
	}
}

func (a *App) Register(r *ops.Registry) {
	// ---- agent / system
	r.Add("ping", 5*time.Second, h(func(ctx context.Context, _ none) (any, error) {
		return map[string]any{"pong": true, "version": Version}, nil
	}))
	r.Add("agent.info", 0, h(func(ctx context.Context, _ none) (any, error) {
		return map[string]any{
			"version":         Version,
			"started_at":      a.Started.UTC(),
			"init":            a.Services.Init(),
			"systemd":         a.Services.Available(),
			"ops":             r.Names(),
			"managed_dir":     a.Cfg.ManagedDirName,
			"acme_webroot":    a.Cfg.AcmeWebroot,
			"data_dir":        a.Cfg.DataDir,
			"package_install": a.Cfg.AllowPackageInstall,
			// the panel sets up the status endpoint at exactly this address
			"stub_status_url": a.Cfg.StubStatusURL,
			"roots": map[string]any{
				"read":  a.Policy.Roots(policy.Read),
				"write": a.Policy.Roots(policy.Write),
				"log":   a.Policy.Roots(policy.Log),
				"cert":  a.Policy.Roots(policy.Cert),
			},
			"log_files": a.Policy.Files(policy.Log),
		}, nil
	}))
	r.Add("system.info", 0, h(func(ctx context.Context, _ none) (any, error) {
		return metrics.SystemInfo(a.Services.Init()), nil
	}))
	r.Add("system.metrics", 0, h(func(ctx context.Context, _ none) (any, error) {
		return a.Metrics.Sample(), nil
	}))
	r.Add("system.ports", 0, h(func(ctx context.Context, _ none) (any, error) {
		return metrics.ListeningPorts(), nil
	}))

	r.Add("service.list", 0, h(func(ctx context.Context, _ none) (any, error) {
		units, err := a.Services.List(ctx)
		if err != nil {
			return nil, err
		}
		if units == nil {
			units = []services.Unit{}
		}
		return map[string]any{"init": a.Services.Init(), "available": a.Services.Available(), "units": units}, nil
	}))
	type serviceParams struct {
		Unit   string `json:"unit"`
		Action string `json:"action"`
	}
	r.Add("service.control", 120*time.Second, h(func(ctx context.Context, p serviceParams) (any, error) {
		// Better Nginx's own units are only stopped and started by updates. The panel
		// refuses this too, but a compromised panel shouldn't be able to stop the agent.
		if strings.HasPrefix(p.Unit, "better-nginx") {
			return nil, ops.Errf("unit_denied", "Better Nginx's own services are managed with systemctl on the server")
		}
		// nginx has its own op that tests the config first, don't let this bypass it
		if strings.HasPrefix(p.Unit, "nginx") || strings.HasPrefix(p.Unit, "openresty") || strings.HasPrefix(p.Unit, "angie") {
			return nil, ops.Errf("use_nginx_control", "use nginx.control for nginx, it tests the config first")
		}
		res, err := a.Services.Control(ctx, p.Unit, p.Action)
		if err != nil {
			return nil, err
		}
		state, _ := a.Services.IsActive(ctx, p.Unit)
		return map[string]any{"output": res.Combined(), "state": state}, nil
	}))

	// ---- nginx
	r.Add("nginx.detect", 0, h(func(ctx context.Context, _ none) (any, error) {
		a.Init(ctx)
		return a.Nginx.Status(ctx), nil
	}))
	r.Add("nginx.status", 0, h(func(ctx context.Context, _ none) (any, error) {
		return a.Nginx.Status(ctx), nil
	}))
	r.Add("nginx.test", 0, h(func(ctx context.Context, _ none) (any, error) {
		return a.Nginx.Test(ctx)
	}))
	r.Add("nginx.dump", 90*time.Second, h(func(ctx context.Context, _ none) (any, error) {
		return a.Nginx.Dump(ctx)
	}))
	type controlParams struct {
		Action string `json:"action"`
	}
	r.Add("nginx.control", 120*time.Second, h(func(ctx context.Context, p controlParams) (any, error) {
		switch p.Action {
		case "start", "stop", "reload", "restart":
		default:
			return nil, ops.Errf("invalid_params", "action must be start, stop, reload or restart")
		}
		return a.Nginx.Control(ctx, p.Action)
	}))
	r.Add("nginx.stub_status", 0, h(func(ctx context.Context, _ none) (any, error) {
		return nginx.FetchStubStatus(ctx, a.Cfg.StubStatusURL), nil
	}))

	// ---- php
	r.Add("php.detect", 120*time.Second, h(func(ctx context.Context, _ none) (any, error) {
		res := a.PHP.Detect(ctx)
		return res, nil
	}))
	r.Add("php.last", 0, h(func(ctx context.Context, _ none) (any, error) {
		return a.PHP.Last(), nil
	}))
	type phpBin struct {
		Binary string `json:"binary"`
	}
	r.Add("php.test", 0, h(func(ctx context.Context, p phpBin) (any, error) {
		ok, out, err := a.PHP.Test(ctx, p.Binary)
		if err != nil {
			return nil, ops.Errf("php_not_found", "%v", err)
		}
		return map[string]any{"ok": ok, "output": out}, nil
	}))
	type phpReload struct {
		Binary string `json:"binary"`
		Unit   string `json:"unit"`
	}
	r.Add("php.reload", 60*time.Second, h(func(ctx context.Context, p phpReload) (any, error) {
		ok, out, err := a.PHP.Test(ctx, p.Binary)
		if err != nil {
			return nil, ops.Errf("php_not_found", "%v", err)
		}
		if !ok {
			return nil, ops.ErrWith("config_test_failed", "php-fpm -t failed, not reloading", map[string]any{"output": out})
		}
		rok, rout, err := a.PHP.Reload(ctx, p.Binary, p.Unit)
		if err != nil {
			return nil, err
		}
		return map[string]any{"ok": rok, "output": rout}, nil
	}))
	r.Add("php.processes", 0, h(func(ctx context.Context, _ none) (any, error) {
		return metrics.FPMProcesses(), nil
	}))

	// ---- files
	type pathParam struct {
		Path string `json:"path"`
	}
	r.Add("file.read", 0, h(func(ctx context.Context, p pathParam) (any, error) {
		return files.Read(a.Policy, p.Path)
	}))
	type statParams struct {
		Paths []string `json:"paths"`
	}
	r.Add("file.stat", 0, h(func(ctx context.Context, p statParams) (any, error) {
		return files.Stat(a.Policy, p.Paths)
	}))
	type listParams struct {
		Dir  string `json:"dir"`
		Kind string `json:"kind"`
	}
	r.Add("file.list", 0, h(func(ctx context.Context, p listParams) (any, error) {
		kind := policy.Read
		if p.Kind == "log" {
			kind = policy.Log
		}
		return files.List(a.Policy, kind, p.Dir)
	}))
	type treeParams struct {
		Dir        string `json:"dir"`
		MaxDepth   int    `json:"max_depth"`
		MaxEntries int    `json:"max_entries"`
	}
	r.Add("file.tree", 0, h(func(ctx context.Context, p treeParams) (any, error) {
		entries, truncated, err := files.Tree(a.Policy, p.Dir, p.MaxDepth, p.MaxEntries)
		if err != nil {
			return nil, err
		}
		return map[string]any{"entries": entries, "truncated": truncated}, nil
	}))
	r.Add("config.deploy", 180*time.Second, h(func(ctx context.Context, p files.DeployParams) (any, error) {
		if err := guardDeploy(p, a.PHP.Last().FPM); err != nil {
			return nil, err
		}
		return a.Deployer.Deploy(ctx, p)
	}))

	// ---- logs
	r.Add("log.list", 0, h(func(ctx context.Context, _ none) (any, error) {
		list, rot := logs.List(a.Policy)
		return map[string]any{"files": list, "logrotate": rot, "roots": a.Policy.Roots(policy.Log)}, nil
	}))
	r.Add("log.read", 0, h(func(ctx context.Context, p logs.ReadParams) (any, error) {
		return logs.Read(a.Policy, p)
	}))
	type chunkParams struct {
		Path   string `json:"path"`
		Offset int64  `json:"offset"`
		Length int64  `json:"length"`
	}
	r.Add("log.chunk", 0, h(func(ctx context.Context, p chunkParams) (any, error) {
		return logs.Chunk(a.Policy, p.Path, p.Offset, p.Length)
	}))

	// ---- updates (signed packages only, see internal/update)
	type pkgParams struct {
		Name           string `json:"name"`
		AllowDowngrade bool   `json:"allow_downgrade"`
	}
	r.Add("update.status", 0, h(func(ctx context.Context, _ none) (any, error) {
		st, err := a.Updates.Status()
		if err != nil {
			return nil, err
		}
		_, keyErr := os.Stat(a.Cfg.UpdatePublicKey)
		return map[string]any{
			"current": a.Updates.CurrentVersion(), "agent_version": Version, "state": st,
			"packages": a.Updates.Packages(), "incoming_dir": a.Updates.Incoming(),
			"release_key": keyErr == nil,
		}, nil
	}))
	r.Add("update.inspect", 120*time.Second, h(func(ctx context.Context, p pkgParams) (any, error) {
		return a.Updates.Inspect(p.Name)
	}))
	r.Add("update.apply", 300*time.Second, h(func(ctx context.Context, p pkgParams) (any, error) {
		return a.Updates.Start(p.Name, p.AllowDowngrade)
	}))
	r.Add("update.rollback", 0, h(func(ctx context.Context, _ none) (any, error) {
		return a.Updates.Rollback()
	}))
	r.Add("update.history", 0, h(func(ctx context.Context, _ none) (any, error) {
		return a.Updates.History(), nil
	}))

	// ---- certificates
	r.Add("cert.scan", 0, h(func(ctx context.Context, _ none) (any, error) {
		return certs.Scan(a.Policy, a.Cfg.DataDir), nil
	}))
	type inspectParams struct {
		Path    string `json:"path"`
		KeyPath string `json:"key_path"`
	}
	r.Add("cert.inspect", 0, h(func(ctx context.Context, p inspectParams) (any, error) {
		return certs.Inspect(a.Policy, p.Path, p.KeyPath)
	}))
	type importParams struct {
		Name  string `json:"name"`
		Cert  string `json:"certificate"`
		Key   string `json:"private_key"`
		Chain string `json:"chain"`
	}
	r.Add("cert.import", 0, h(func(ctx context.Context, p importParams) (any, error) {
		return certs.Store(a.Cfg.DataDir, p.Name, []byte(p.Cert), []byte(p.Key), []byte(p.Chain))
	}))
	type nameParam struct {
		Name string `json:"name"`
	}
	r.Add("cert.delete", 0, h(func(ctx context.Context, p nameParam) (any, error) {
		if err := certs.Delete(a.Cfg.DataDir, p.Name); err != nil {
			return nil, err
		}
		return map[string]any{"deleted": p.Name}, nil
	}))
	r.Add("cert.rollback", 0, h(func(ctx context.Context, p nameParam) (any, error) {
		return certs.Rollback(a.Cfg.DataDir, p.Name)
	}))
	type selfSignedParams struct {
		Name    string   `json:"name"`
		Domains []string `json:"domains"`
		Days    int      `json:"days"`
	}
	r.Add("cert.self_signed", 0, h(func(ctx context.Context, p selfSignedParams) (any, error) {
		return certs.SelfSigned(a.Cfg.DataDir, p.Name, p.Domains, p.Days)
	}))
	type domainsParam struct {
		Domains []string `json:"domains"`
	}
	r.Add("acme.precheck", 90*time.Second, h(func(ctx context.Context, p domainsParam) (any, error) {
		return a.Acme.Precheck(ctx, p.Domains)
	}))
	type dnsVerifyParams struct {
		DNS     acme.DNSParams `json:"dns"`
		Domains []string       `json:"domains"`
	}
	r.Add("dns.verify", 60*time.Second, h(func(ctx context.Context, p dnsVerifyParams) (any, error) {
		provider, err := acme.NewProvider(p.DNS)
		if err != nil {
			return nil, err
		}
		if err := provider.Verify(ctx, p.Domains); err != nil {
			return nil, ops.Errf("dns_failed", "%v", err)
		}
		return map[string]any{"ok": true}, nil
	}))
	r.Add("acme.issue", 10*time.Minute, h(func(ctx context.Context, p acme.IssueParams) (any, error) {
		return a.Acme.Issue(ctx, p)
	}))

	// ---- backups
	type backupCreate struct {
		Components []string `json:"components"`
		Note       string   `json:"note"`
		// file name of the sqlite snapshot the panel made with VACUUM INTO inside the
		// panel export dir. A bare name: the panel and the agent may see that dir
		// under different paths (the dev sandbox does)
		PanelSnapshot string `json:"panel_snapshot"`
	}
	r.Add("backup.create", 10*time.Minute, h(func(ctx context.Context, p backupCreate) (any, error) {
		srcs, err := a.backupSources(p.Components, p.PanelSnapshot)
		if err != nil {
			return nil, err
		}
		info, err := a.Backups.Create(ctx, srcs, p.Note)
		if p.PanelSnapshot != "" {
			if snap, perr := a.panelSnapshotPath(p.PanelSnapshot); perr == nil {
				os.Remove(snap)
			}
		}
		return info, err
	}))
	r.Add("backup.list", 0, h(func(ctx context.Context, _ none) (any, error) {
		return a.Backups.List()
	}))
	type idParam struct {
		ID string `json:"id"`
	}
	r.Add("backup.inspect", 120*time.Second, h(func(ctx context.Context, p idParam) (any, error) {
		man, _, err := a.Backups.Read(p.ID, map[string]bool{})
		return man, err
	}))
	r.Add("backup.delete", 0, h(func(ctx context.Context, p idParam) (any, error) {
		return map[string]any{"deleted": p.ID}, a.Backups.Delete(p.ID)
	}))
	type backupChunk struct {
		ID     string `json:"id"`
		Offset int64  `json:"offset"`
		Length int64  `json:"length"`
	}
	r.Add("backup.chunk", 0, h(func(ctx context.Context, p backupChunk) (any, error) {
		path, err := a.Backups.Path(p.ID)
		if err != nil {
			return nil, err
		}
		return logs.ReadChunk(path, p.Offset, p.Length)
	}))
	r.Add("backup.restore", 15*time.Minute, h(func(ctx context.Context, p restoreParams) (any, error) {
		return a.restore(ctx, p)
	}))
}

func (a *App) backupSources(components []string, panelSnapshot string) ([]backup.Source, error) {
	if len(components) == 0 {
		components = []string{"nginx_managed", "php", "certs"}
	}
	var out []backup.Source
	for _, c := range components {
		switch c {
		case "nginx":
			inst := a.Nginx.Current()
			if !inst.Found {
				continue
			}
			out = append(out, backup.Source{Name: "nginx", Paths: []string{inst.ConfDir}})
		case "nginx_managed":
			// only what Better Nginx writes; the rest of the nginx config is opt in ("nginx")
			inst := a.Nginx.Current()
			if !inst.Found {
				continue
			}
			out = append(out, backup.Source{Name: "nginx_managed", Paths: []string{filepath.Join(inst.ConfDir, a.Cfg.ManagedDirName)}})
		case "php":
			seen := map[string]bool{}
			var paths []string
			for _, f := range a.PHP.Last().FPM {
				if f.ConfigFile == "" {
					continue
				}
				// /etc/php/8.3/fpm -> back up /etc/php/8.3 (fpm + cli + mods-available)
				d := filepath.Dir(filepath.Dir(f.ConfigFile))
				if d == "/" || d == "/etc" {
					d = filepath.Dir(f.ConfigFile)
				}
				if !seen[d] {
					seen[d] = true
					paths = append(paths, d)
				}
			}
			if len(paths) > 0 {
				out = append(out, backup.Source{Name: "php", Paths: paths})
			}
		case "certs":
			paths := []string{filepath.Join(a.Cfg.DataDir, "certs")}
			if _, err := os.Stat("/etc/letsencrypt"); err == nil {
				paths = append(paths, "/etc/letsencrypt")
			}
			out = append(out, backup.Source{Name: "certs", Paths: paths})
		case "panel":
			if panelSnapshot == "" {
				continue
			}
			snap, err := a.panelSnapshotPath(panelSnapshot)
			if err != nil {
				return nil, err
			}
			out = append(out, backup.Source{Name: "panel", Paths: []string{snap}})
		default:
			return nil, ops.Errf("invalid_params", "unknown backup component %q", c)
		}
	}
	if len(out) == 0 {
		return nil, ops.Errf("nothing_to_backup", "none of the selected components exist on this server")
	}
	return out, nil
}

// panelSnapshotPath checks the panel's snapshot: a plain file directly in the
// export dir that really is a sqlite database. The panel user can write into that
// dir, so a symlink to some root-only file must not end up in an archive.
func (a *App) panelSnapshotPath(name string) (string, error) {
	if !panelSnapRe.MatchString(name) {
		return "", ops.Errf("invalid_params", "panel_snapshot must be a file name like panel-x.sqlite")
	}
	path := filepath.Join(a.Cfg.PanelExport(), name)
	st, err := os.Lstat(path)
	if err != nil {
		return "", ops.Errf("invalid_params", "panel snapshot not found: %v", err)
	}
	if !st.Mode().IsRegular() {
		return "", ops.Errf("invalid_params", "panel snapshot is not a regular file")
	}
	f, err := os.Open(path)
	if err != nil {
		return "", ops.Errf("invalid_params", "%v", err)
	}
	defer f.Close()
	head := make([]byte, 16)
	if _, err := io.ReadFull(f, head); err != nil || string(head) != "SQLite format 3\x00" {
		return "", ops.Errf("invalid_params", "panel snapshot is not a sqlite database")
	}
	return path, nil
}

var panelSnapRe = regexp.MustCompile(`^panel-[A-Za-z0-9_-]{1,64}\.sqlite$`)

type restoreParams struct {
	ID        string `json:"id"`
	Component string `json:"component"` // nginx | nginx_managed | php
	DryRun    bool   `json:"dry_run"`
	PHPBinary string `json:"php_binary"`
	PHPUnit   string `json:"php_unit"`
}

// restore puts nginx or php config back from an archive. It goes through the normal
// deployer so it gets the same test -> reload -> verify -> auto-restore treatment.
// Files that exist now but not in the backup are left alone (we don't delete stuff).
func (a *App) restore(ctx context.Context, p restoreParams) (any, error) {
	if p.Component != "nginx" && p.Component != "nginx_managed" && p.Component != "php" {
		return nil, ops.Errf("invalid_params", "only nginx or php config can be restored")
	}
	_, entries, err := a.Backups.Read(p.ID, map[string]bool{p.Component: true})
	if err != nil {
		return nil, err
	}
	if len(entries) == 0 {
		return nil, ops.Errf("empty_component", "this backup has no %s files", p.Component)
	}
	dp := files.DeployParams{Target: "nginx", Reload: true, TestOnly: p.DryRun, AllowPrivateKeys: true, MaxChanges: 20000}
	if p.Component == "php" {
		dp.Target, dp.PHPBinary, dp.PHPUnit = "php-fpm", p.PHPBinary, p.PHPUnit
	}
	unchanged := 0
	for _, e := range entries {
		if e.Symlink != "" {
			if cur, err := os.Readlink(e.Path); err == nil && cur == e.Symlink {
				unchanged++
				continue
			}
			dp.Changes = append(dp.Changes, files.Change{Path: e.Path, Action: "symlink", LinkTarget: e.Symlink})
			continue
		}
		if cur, err := os.ReadFile(e.Path); err == nil && files.Sha256(cur) == files.Sha256(e.Content) {
			unchanged++
			continue
		}
		dp.Changes = append(dp.Changes, files.Change{Path: e.Path, Action: "write", Content: string(e.Content), Mode: modeString(e.Mode)})
	}
	if len(dp.Changes) == 0 {
		return map[string]any{"status": "nothing_to_do", "unchanged": unchanged}, nil
	}

	var safety *backup.Info
	if !p.DryRun {
		// snapshot what's there now, so a restore can itself be undone
		srcs, err := a.backupSources([]string{p.Component}, "")
		if err == nil {
			if info, err := a.Backups.Create(ctx, srcs, "automatic backup before restoring "+p.ID); err == nil {
				info.Manifest = nil
				safety = &info
			}
		}
	}
	res, err := a.Deployer.Deploy(ctx, dp)
	if err != nil {
		return nil, err
	}
	// file contents of a restore can include keys, so only paths go back
	return map[string]any{"deploy": res, "unchanged": unchanged, "changed": len(dp.Changes), "safety_backup": safety}, nil
}

func modeString(m os.FileMode) string {
	if m == 0 {
		return ""
	}
	// world-writable modes would be refused by the deployer, just drop the bit
	return octal(m &^ 0o002)
}

func octal(m os.FileMode) string {
	const digits = "01234567"
	v := uint32(m.Perm())
	return string([]byte{digits[(v>>6)&7], digits[(v>>3)&7], digits[v&7]})
}
