// Package app wires the managers together and registers every op the agent
// supports. If an op isn't registered here, the panel can't do it. That's the allowlist.
package app

import (
	"context"
	"os/user"
	"path/filepath"
	"strconv"
	"time"

	"betternginx/agent/internal/acme"
	"betternginx/agent/internal/backup"
	"betternginx/agent/internal/config"
	"betternginx/agent/internal/execx"
	"betternginx/agent/internal/files"
	"betternginx/agent/internal/metrics"
	"betternginx/agent/internal/nginx"
	"betternginx/agent/internal/php"
	"betternginx/agent/internal/policy"
	"betternginx/agent/internal/services"
	"betternginx/agent/internal/update"
)

var Version = "1.0.0-dev"

type App struct {
	Cfg      config.Config
	Policy   *policy.Policy
	Runner   *execx.Runner
	Services *services.Manager
	Nginx    *nginx.Manager
	PHP      *php.Manager
	Deployer *files.Deployer
	Metrics  *metrics.Collector
	Backups  *backup.Manager
	Acme     *acme.Issuer
	Updates  *update.Manager
	Started  time.Time
}

func New(cfg config.Config) *App {
	a := &App{Cfg: cfg, Policy: policy.New(), Runner: execx.NewRunner(), Metrics: &metrics.Collector{}, Started: time.Now()}
	a.Services = &services.Manager{Runner: a.Runner, Patterns: cfg.ServicePatterns, InitMode: cfg.Init}
	a.Nginx = &nginx.Manager{Cfg: cfg.Nginx, Runner: a.Runner, Services: a.Services}
	a.PHP = &php.Manager{Runner: a.Runner, Services: a.Services, Extra: cfg.PHPExtraBinaries}
	a.Backups = &backup.Manager{Dir: filepath.Join(cfg.DataDir, "backups"), KeyFile: cfg.BackupKey}
	a.Acme = &acme.Issuer{DataDir: cfg.DataDir, Webroot: cfg.AcmeWebroot, CABundle: cfg.AcmeCABundle}
	db := envValue(readEnvFile(cfg.RuntimeEnv), "DB_DATABASE")
	if db == "" {
		db = filepath.Join(cfg.DataDir, "database.sqlite")
	}
	a.Updates = &update.Manager{
		InstallDir: cfg.InstallDir, DataDir: cfg.DataDir, PublicKey: cfg.UpdatePublicKey, DBPath: db,
		EnvFile: cfg.PanelEnv, Fallback: Version, Sys: hostSystem{a},
	}
	a.Deployer = &files.Deployer{Policy: a.Policy, LockPath: filepath.Join(cfg.DataDir, "deploy.lock"), Hooks: files.Hooks{
		TestNginx: func(ctx context.Context) (bool, string, error) {
			t, err := a.Nginx.Test(ctx)
			return t.OK, t.Output, err
		},
		ReloadNginx: func(ctx context.Context) (bool, string, []string, error) {
			if _, running := nginx.MasterRunning(); !running {
				return true, "nginx is not running: the config was written and tested but not loaded", []string{"nginx is not running"}, nil
			}
			r, err := a.Nginx.Control(ctx, "reload")
			return r.OK, r.Output, r.Warnings, err
		},
		TestPHP: func(ctx context.Context, bin string) (bool, string, error) {
			return a.PHP.Test(ctx, bin)
		},
		ReloadPHP: func(ctx context.Context, bin, unit string) (bool, string, error) {
			return a.PHP.Reload(ctx, bin, unit)
		},
	}}
	return a
}

// Init runs detection and builds the path policy. Called at startup and by nginx.detect.
func (a *App) Init(ctx context.Context) {
	a.Services.Setup()
	inst := a.Nginx.Detect(ctx)
	phpRes := a.PHP.Detect(ctx)

	cfg := a.Cfg
	a.Policy.AddRoots(policy.Read, cfg.ReadRoots...)
	a.Policy.AddRoots(policy.Write, cfg.WriteRoots...)
	a.Policy.AddRoots(policy.Log, cfg.LogRoots...)
	a.Policy.AddRoots(policy.Cert, cfg.CertRoots...)
	a.Policy.AddRoots(policy.Cert, filepath.Join(cfg.DataDir, "certs"))

	if cfg.AutoRoots {
		if inst.Found {
			// the conf dir nginx really uses, even if it's /usr/local/nginx/conf
			a.Policy.AddRoots(policy.Read, inst.ConfDir)
			a.Policy.AddRoots(policy.Write, inst.ConfDir)
			a.Policy.AddRoots(policy.Cert, inst.ConfDir)
			for _, l := range []string{inst.Build.ErrorLogPath, inst.Build.HTTPLogPath} {
				addLog(a.Policy, l)
			}
		}
		for _, f := range phpRes.FPM {
			if f.ConfigFile != "" {
				a.Policy.AddRoots(policy.Read, filepath.Dir(f.ConfigFile))
			}
			if f.IniPath != "" {
				a.Policy.AddRoots(policy.Read, filepath.Dir(f.IniPath))
			}
			a.Policy.AddRoots(policy.Write, f.PoolDirs...)
			addLog(a.Policy, f.Global["error_log"])
		}
	}
	// our own secrets are never readable through file.read, whatever the roots say
	a.Policy.Deny(cfg.KeyFile, cfg.BackupKey, filepath.Join(cfg.DataDir, "acme"))
}

// addLog opens the log's directory, unless that's a shared dir like /var/log
// where we only allow the one file
func addLog(p *policy.Policy, path string) {
	if !filepath.IsAbs(path) {
		return // "stderr", "syslog:server=..."
	}
	dir := filepath.Dir(path)
	switch dir {
	case "/", "/var", "/var/log", "/tmp", "/var/tmp", "/opt", "/usr", "/usr/local":
		p.AddFile(policy.Log, path)
	default:
		p.AddRoots(policy.Log, dir)
	}
}

// AllowedUIDs resolves allowed_users + allowed_uids. Root is always allowed so
// the CLI (`better-nginx-agent call`) works for admins on the box.
func (a *App) AllowedUIDs() []int {
	uids := append([]int{0}, a.Cfg.AllowedUIDs...)
	for _, name := range a.Cfg.AllowedUser {
		if u, err := user.Lookup(name); err == nil {
			if id, err := strconv.Atoi(u.Uid); err == nil {
				uids = append(uids, id)
			}
		}
	}
	return uids
}
