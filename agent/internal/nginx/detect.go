package nginx

import (
	"context"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"sync"

	"betternginx/agent/internal/config"
	"betternginx/agent/internal/execx"
	"betternginx/agent/internal/services"
)

// Install is what we know about the nginx on this box.
type Install struct {
	Found    bool   `json:"found"`
	Binary   string `json:"binary"`
	ConfPath string `json:"conf_path"`
	ConfDir  string `json:"conf_dir"`
	Prefix   string `json:"prefix"`
	// set when the running master (or the unit) was started with -p / -c overrides
	PrefixOverride string    `json:"prefix_override,omitempty"`
	Unit           string    `json:"unit,omitempty"`
	FoundVia       string    `json:"found_via"`
	Build          BuildInfo `json:"build"`
	MasterPID      int       `json:"master_pid"`
	Running        bool      `json:"running"`
	Tried          []string  `json:"tried"`
	// error_log from the main config (the compiled default is often just "stderr")
	ErrorLog string `json:"error_log,omitempty"`
	Error    string `json:"error,omitempty"`
}

type Manager struct {
	Cfg      config.NginxConfig
	Runner   *execx.Runner
	Services *services.Manager

	mu      sync.RWMutex
	current Install
}

var candidatePaths = []string{
	"/usr/sbin/nginx", "/usr/local/sbin/nginx", "/usr/local/nginx/sbin/nginx", "/opt/nginx/sbin/nginx",
	"/usr/bin/nginx", "/usr/local/bin/nginx", "/usr/local/openresty/nginx/sbin/nginx", "/usr/sbin/angie",
}

var unitNames = []string{"nginx.service", "openresty.service", "angie.service"}

func (m *Manager) Current() Install {
	m.mu.RLock()
	defer m.mu.RUnlock()
	return m.current
}

// Detect finds the nginx binary + main config. It never changes anything.
func (m *Manager) Detect(ctx context.Context) Install {
	inst := Install{}
	type cand struct{ bin, via string }
	var cands []cand

	if m.Cfg.Binary != "" {
		cands = append(cands, cand{m.Cfg.Binary, "policy"})
	}

	// what systemd starts
	var unitArgv []string
	if m.Services.Available() {
		names := unitNames
		if m.Cfg.Unit != "" {
			names = append([]string{m.Cfg.Unit}, names...)
		}
		if units, err := m.Services.Show(ctx, names...); err == nil {
			for _, u := range units {
				if u.FragmentPath == "" || u.ExecPath == "" {
					continue
				}
				if inst.Unit == "" {
					inst.Unit = u.Name
					unitArgv = services.ExecArgv(u.ExecStart)
				}
				cands = append(cands, cand{u.ExecPath, "systemd:" + u.Name})
			}
		}
	}

	// what's actually running
	master := findMaster()
	if master.pid > 0 {
		inst.MasterPID = master.pid
		inst.Running = true
		if master.exe != "" {
			cands = append(cands, cand{master.exe, "process"})
		}
	}

	for _, p := range candidatePaths {
		cands = append(cands, cand{p, "path"})
	}

	seen := map[string]bool{}
	for _, c := range cands {
		real, err := filepath.EvalSymlinks(c.bin)
		if err != nil || seen[real] {
			continue
		}
		seen[real] = true
		inst.Tried = append(inst.Tried, c.bin)
		if err := m.Runner.Allow(c.bin); err != nil {
			inst.Error = err.Error()
			continue
		}
		res, err := m.Runner.Run(ctx, c.bin, "-V")
		if err != nil || !strings.Contains(res.Combined(), "version:") {
			continue
		}
		inst.Found = true
		inst.Binary = c.bin
		inst.FoundVia = c.via
		inst.Build = ParseBuildInfo(res.Combined())
		inst.Error = ""
		break
	}

	if !inst.Found {
		m.store(inst)
		return inst
	}

	inst.Prefix = inst.Build.Prefix
	inst.ConfPath = inst.Build.ConfPath
	// overrides: policy > running master cmdline > unit argv > compiled default
	args := unitArgv
	if master.pid > 0 && len(master.args) > 0 {
		args = master.args
	}
	if c := flagValue(args, "-c"); c != "" {
		inst.ConfPath = c
	}
	if p := flagValue(args, "-p"); p != "" {
		inst.PrefixOverride = p
		inst.Prefix = p
		if !filepath.IsAbs(inst.ConfPath) {
			inst.ConfPath = filepath.Join(p, inst.ConfPath)
		}
	}
	if m.Cfg.Conf != "" {
		inst.ConfPath = m.Cfg.Conf
	}
	if m.Cfg.Prefix != "" {
		inst.Prefix = m.Cfg.Prefix
		inst.PrefixOverride = m.Cfg.Prefix
	}
	inst.ConfDir = filepath.Dir(inst.ConfPath)
	inst.ErrorLog = mainErrorLog(inst.ConfPath, inst.Prefix)
	if inst.ErrorLog == "" && filepath.IsAbs(inst.Build.ErrorLogPath) {
		inst.ErrorLog = inst.Build.ErrorLogPath
	}
	m.store(inst)
	return inst
}

func (m *Manager) store(inst Install) {
	m.mu.Lock()
	m.current = inst
	m.mu.Unlock()
}

// BaseArgs = the -p/-c every invocation needs so we test the config nginx really uses
func (m *Manager) BaseArgs(inst Install) []string {
	var args []string
	if inst.PrefixOverride != "" {
		args = append(args, "-p", inst.PrefixOverride)
	}
	return append(args, "-c", inst.ConfPath)
}

func flagValue(args []string, flag string) string {
	for i, a := range args {
		if a == flag && i+1 < len(args) {
			return args[i+1]
		}
		if strings.HasPrefix(a, flag) && len(a) > len(flag) {
			return a[len(flag):]
		}
	}
	return ""
}

type masterProc struct {
	pid  int
	exe  string
	args []string
}

// findMaster scans /proc for "nginx: master process ..."
func findMaster() masterProc {
	entries, err := os.ReadDir("/proc")
	if err != nil {
		return masterProc{}
	}
	for _, e := range entries {
		pid, err := strconv.Atoi(e.Name())
		if err != nil {
			continue
		}
		raw, err := os.ReadFile(filepath.Join("/proc", e.Name(), "cmdline"))
		if err != nil {
			continue
		}
		cmd := strings.TrimRight(strings.ReplaceAll(string(raw), "\x00", " "), " ")
		const marker = "master process "
		i := strings.Index(cmd, marker)
		if i < 0 || !(strings.HasPrefix(cmd, "nginx:") || strings.HasPrefix(cmd, "angie:") || strings.HasPrefix(cmd, "openresty:")) {
			continue
		}
		mp := masterProc{pid: pid}
		fields := strings.Fields(cmd[i+len(marker):])
		if len(fields) > 1 {
			mp.args = fields[1:]
		}
		if exe, err := os.Readlink(filepath.Join("/proc", e.Name(), "exe")); err == nil && !strings.HasSuffix(exe, " (deleted)") {
			mp.exe = exe
		} else if len(fields) > 0 && filepath.IsAbs(fields[0]) {
			mp.exe = fields[0]
		}
		return mp
	}
	return masterProc{}
}

// MasterRunning re-checks just the process (cheap, used after reloads)
func MasterRunning() (int, bool) {
	m := findMaster()
	return m.pid, m.pid > 0
}

var errorLogRe = regexp.MustCompile(`(?m)^\s*error_log\s+([^\s;]+)`)

// mainErrorLog finds the first top-level error_log in nginx.conf. It's only used
// to spot [emerg] lines after a reload, so a rough look is enough here.
func mainErrorLog(conf, prefix string) string {
	b, err := os.ReadFile(conf)
	if err != nil {
		return ""
	}
	m := errorLogRe.FindSubmatch(b)
	if m == nil {
		return ""
	}
	p := string(m[1])
	if strings.HasPrefix(p, "stderr") || strings.HasPrefix(p, "syslog:") || strings.HasPrefix(p, "memory:") || p == "/dev/null" {
		return ""
	}
	if !filepath.IsAbs(p) {
		p = filepath.Join(prefix, p)
	}
	return p
}
