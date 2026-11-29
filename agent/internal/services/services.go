// Package services wraps systemctl. When the box has no systemd (containers,
// sysvinit) Init() reports "none" and callers fall back to signals.
package services

import (
	"bufio"
	"context"
	"fmt"
	"os"
	"path"
	"sort"
	"strconv"
	"strings"
	"time"

	"betternginx/agent/internal/execx"
	"betternginx/agent/internal/ops"
)

type Unit struct {
	Name          string `json:"unit"`
	Kind          string `json:"kind"`
	ActiveState   string `json:"active_state"`
	SubState      string `json:"sub_state"`
	UnitFileState string `json:"unit_file_state"`
	MainPID       int    `json:"main_pid"`
	ExecStart     string `json:"exec_start"`
	ExecPath      string `json:"exec_path"`
	FragmentPath  string `json:"fragment_path"`
}

type Manager struct {
	Runner    *execx.Runner
	Patterns  []string
	InitMode  string // auto | systemd | none
	systemctl string
}

func (m *Manager) Init() string {
	switch m.InitMode {
	case "systemd", "none":
		return m.InitMode
	}
	if st, err := os.Stat("/run/systemd/system"); err == nil && st.IsDir() {
		return "systemd"
	}
	return "none"
}

// Setup finds systemctl and allowlists it
func (m *Manager) Setup() {
	if m.Init() != "systemd" {
		return
	}
	for _, p := range []string{"/usr/bin/systemctl", "/bin/systemctl"} {
		if err := m.Runner.Allow(p); err == nil {
			m.systemctl = p
			return
		}
	}
}

func (m *Manager) Available() bool { return m.systemctl != "" }

func (m *Manager) Matches(unit string) bool {
	name := strings.TrimSuffix(unit, ".service")
	for _, p := range m.Patterns {
		if ok, _ := path.Match(p, name); ok {
			return true
		}
	}
	return false
}

func Kind(unit string) string {
	name := strings.TrimSuffix(unit, ".service")
	switch {
	case name == "nginx" || name == "openresty" || name == "angie":
		return "nginx"
	case strings.Contains(name, "php") && strings.Contains(name, "fpm"):
		return "php-fpm"
	case strings.HasPrefix(name, "better-nginx"):
		return "better-nginx"
	}
	return "other"
}

// List returns every service unit that matches the patterns, loaded or not.
func (m *Manager) List(ctx context.Context) ([]Unit, error) {
	if !m.Available() {
		return nil, nil
	}
	names := map[string]bool{}

	files, err := m.Runner.Run(ctx, m.systemctl, "list-unit-files", "--type=service", "--no-legend", "--no-pager", "--plain")
	if err != nil {
		return nil, err
	}
	units, err := m.Runner.Run(ctx, m.systemctl, "list-units", "--type=service", "--all", "--no-legend", "--no-pager", "--plain")
	if err != nil {
		return nil, err
	}
	for _, out := range []string{files.Stdout, units.Stdout} {
		for _, line := range strings.Split(out, "\n") {
			f := strings.Fields(line)
			if len(f) == 0 {
				continue
			}
			// list-units may prefix with a bullet for failed units
			n := f[0]
			if n == "●" && len(f) > 1 {
				n = f[1]
			}
			if strings.HasSuffix(n, ".service") && !strings.Contains(n, "@") && m.Matches(n) {
				names[n] = true
			}
		}
	}
	if len(names) == 0 {
		return []Unit{}, nil
	}
	list := make([]string, 0, len(names))
	for n := range names {
		list = append(list, n)
	}
	sort.Strings(list)
	return m.Show(ctx, list...)
}

func (m *Manager) Show(ctx context.Context, unitNames ...string) ([]Unit, error) {
	if !m.Available() || len(unitNames) == 0 {
		return nil, nil
	}
	args := []string{"show", "--no-pager", "-p", "Id,ActiveState,SubState,UnitFileState,MainPID,ExecStart,FragmentPath"}
	args = append(args, unitNames...)
	res, err := m.Runner.Run(ctx, m.systemctl, args...)
	if err != nil {
		return nil, err
	}
	var out []Unit
	cur := Unit{}
	flush := func() {
		if cur.Name != "" {
			cur.Kind = Kind(cur.Name)
			out = append(out, cur)
		}
		cur = Unit{}
	}
	sc := bufio.NewScanner(strings.NewReader(res.Stdout))
	sc.Buffer(make([]byte, 64*1024), 1<<20)
	for sc.Scan() {
		line := sc.Text()
		if line == "" {
			flush()
			continue
		}
		k, v, ok := strings.Cut(line, "=")
		if !ok {
			continue
		}
		switch k {
		case "Id":
			cur.Name = v
		case "ActiveState":
			cur.ActiveState = v
		case "SubState":
			cur.SubState = v
		case "UnitFileState":
			cur.UnitFileState = v
		case "MainPID":
			cur.MainPID, _ = strconv.Atoi(v)
		case "ExecStart":
			cur.ExecStart = v
			cur.ExecPath = ExecPath(v)
		case "FragmentPath":
			cur.FragmentPath = v
		}
	}
	flush()
	return out, nil
}

// ExecPath pulls the binary out of systemd's ExecStart format:
// { path=/usr/sbin/nginx ; argv[]=/usr/sbin/nginx -g daemon on; ... }
func ExecPath(execStart string) string {
	i := strings.Index(execStart, "path=")
	if i < 0 {
		return ""
	}
	rest := execStart[i+5:]
	if j := strings.IndexAny(rest, " ;"); j >= 0 {
		rest = rest[:j]
	}
	return rest
}

// ExecArgv returns argv[] from ExecStart (to find -c / -y overrides)
func ExecArgv(execStart string) []string {
	i := strings.Index(execStart, "argv[]=")
	if i < 0 {
		return nil
	}
	rest := execStart[i+7:]
	if j := strings.Index(rest, " ;"); j >= 0 {
		rest = rest[:j]
	}
	return strings.Fields(rest)
}

func (m *Manager) IsActive(ctx context.Context, unit string) (string, error) {
	res, err := m.Runner.Run(ctx, m.systemctl, "is-active", unit)
	if err != nil {
		return "", err
	}
	return strings.TrimSpace(res.Stdout), nil
}

var allowedActions = map[string]bool{"start": true, "stop": true, "restart": true, "reload": true}

// Control runs a systemctl action. Callers are responsible for config tests first.
func (m *Manager) Control(ctx context.Context, unit, action string) (execx.Result, error) {
	if !m.Available() {
		return execx.Result{}, ops.Errf("no_systemd", "systemd is not available on this host")
	}
	if !allowedActions[action] {
		return execx.Result{}, ops.Errf("invalid_params", "action %q not allowed", action)
	}
	if !strings.HasSuffix(unit, ".service") {
		unit += ".service"
	}
	if !m.Matches(unit) || strings.ContainsAny(unit, " /\\") {
		return execx.Result{}, ops.Errf("unit_denied", "unit %s is not in the allowed service patterns", unit)
	}
	res, err := m.Runner.RunOpts(ctx, execx.Opts{Timeout: 90 * time.Second}, m.systemctl, action, unit)
	if err != nil {
		return res, err
	}
	if !res.OK() {
		return res, ops.ErrWith("service_action_failed", fmt.Sprintf("systemctl %s %s failed", action, unit), map[string]any{"output": res.Combined()})
	}
	return res, nil
}
