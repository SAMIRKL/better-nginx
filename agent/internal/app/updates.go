package app

import (
	"bufio"
	"context"
	"fmt"
	"net/http"
	"net/url"
	"os"
	"os/user"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"time"

	"betternginx/agent/internal/execx"
	"betternginx/agent/internal/update"
)

// hostSystem is what the update manager runs on a real server.
type hostSystem struct{ a *App }

func (s hostSystem) Stop(ctx context.Context, unit string) error {
	_, err := s.a.Services.Control(ctx, unit, "stop")
	return err
}

func (s hostSystem) Start(ctx context.Context, unit string) error {
	_, err := s.a.Services.Control(ctx, unit, "start")
	return err
}

// Artisan runs the current release's artisan with its bundled php, as the panel
// user and with the units' environment.
func (s hostSystem) Artisan(ctx context.Context, args ...string) (string, error) {
	cfg := s.a.Cfg
	current := filepath.Join(cfg.InstallDir, "current")
	bin := filepath.Join(current, "bin", "frankenphp")
	if err := s.a.Runner.Allow(bin); err != nil {
		return "", err
	}
	u, err := user.Lookup(cfg.PanelUser)
	if err != nil {
		return "", err
	}
	uid, _ := strconv.Atoi(u.Uid)
	gid, _ := strconv.Atoi(u.Gid)
	env := append(readEnvFile(cfg.RuntimeEnv), "HOME="+cfg.DataDir)
	res, err := s.a.Runner.RunOpts(ctx, execx.Opts{
		Timeout:    10 * time.Minute,
		Env:        env,
		Dir:        filepath.Join(current, "backend"),
		Credential: &syscall.Credential{Uid: uint32(uid), Gid: uint32(gid)},
	}, bin, append([]string{"php-cli", "artisan"}, args...)...)
	if err != nil {
		return res.Combined(), err
	}
	if !res.OK() {
		return res.Combined(), fmt.Errorf("exit status %d", res.ExitCode)
	}
	return res.Combined(), nil
}

func (s hostSystem) Healthy(ctx context.Context) error {
	target := s.a.Cfg.PanelHealthURL
	if u, err := url.Parse(target); err != nil || (u.Hostname() != "127.0.0.1" && u.Hostname() != "::1" && u.Hostname() != "localhost") {
		return fmt.Errorf("panel_health_url must be a loopback url")
	}
	var last error
	for {
		last = s.check(ctx, target)
		if last == nil {
			return nil
		}
		select {
		case <-ctx.Done():
			return last
		case <-time.After(2 * time.Second):
		}
	}
}

func (s hostSystem) check(ctx context.Context, target string) error {
	for _, unit := range update.Units {
		if st, _ := s.a.Services.IsActive(ctx, unit); st != "active" {
			return fmt.Errorf("%s is %s", unit, st)
		}
	}
	rctx, cancel := context.WithTimeout(ctx, 5*time.Second)
	defer cancel()
	req, _ := http.NewRequestWithContext(rctx, http.MethodGet, target, nil)
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		return err
	}
	resp.Body.Close()
	if resp.StatusCode != 200 {
		return fmt.Errorf("%s returned HTTP %d", target, resp.StatusCode)
	}
	return nil
}

func (s hostSystem) ResetCaches() error {
	env := readEnvFile(s.a.Cfg.RuntimeEnv)
	for _, key := range []string{"APP_CONFIG_CACHE", "APP_ROUTES_CACHE", "APP_SERVICES_CACHE", "APP_PACKAGES_CACHE", "APP_EVENTS_CACHE"} {
		p := envValue(env, key)
		// only plain php files, never something the env file points elsewhere
		if p == "" || !filepath.IsAbs(p) || filepath.Ext(p) != ".php" {
			continue
		}
		if err := os.Remove(p); err != nil && !os.IsNotExist(err) {
			return err
		}
	}
	return nil
}

// readEnvFile reads simple KEY=VALUE lines (no quotes, no expansion), which is
// all runtime.env has. Anything else is skipped.
func readEnvFile(path string) []string {
	out := []string{}
	f, err := os.Open(path)
	if err != nil {
		return out
	}
	defer f.Close()
	sc := bufio.NewScanner(f)
	for sc.Scan() {
		line := strings.TrimSpace(sc.Text())
		k, v, ok := strings.Cut(line, "=")
		if !ok || strings.HasPrefix(line, "#") || k == "" || strings.ContainsAny(k, " \t") {
			continue
		}
		out = append(out, k+"="+v)
	}
	return out
}

func envValue(env []string, key string) string {
	for _, kv := range env {
		if k, v, _ := strings.Cut(kv, "="); k == key {
			return v
		}
	}
	return ""
}
