// Package php discovers PHP CLI and PHP-FPM installs. CLI and FPM are found
// independently on purpose: `php -v` says nothing about what nginx talks to.
package php

import (
	"bufio"
	"context"
	"fmt"
	"os"
	"os/user"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"syscall"

	"betternginx/agent/internal/execx"
	"betternginx/agent/internal/services"
)

type PoolFile struct {
	Path     string   `json:"path"`
	Sections []string `json:"sections"`
	Content  string   `json:"content"`
	SHA256   string   `json:"sha256"`
}

type Listener struct {
	Address string `json:"address"`
	Type    string `json:"type"` // unix | tcp
	Exists  bool   `json:"exists"`
	Owner   string `json:"owner,omitempty"`
	Group   string `json:"group,omitempty"`
	Mode    string `json:"mode,omitempty"`
}

type Pool struct {
	Name     string            `json:"name"`
	Values   map[string]string `json:"values"`
	File     string            `json:"file,omitempty"`
	Listener Listener          `json:"listener"`
}

type FPM struct {
	Binary     string            `json:"binary"`
	Version    string            `json:"version"`
	Branch     string            `json:"branch"`
	ConfigFile string            `json:"config_file"`
	IniPath    string            `json:"ini_path"`
	ScanDir    string            `json:"scan_dir"`
	Extensions []string          `json:"extensions"`
	Global     map[string]string `json:"global"`
	Pools      []Pool            `json:"pools"`
	PoolFiles  []PoolFile        `json:"pool_files"`
	PoolDirs   []string          `json:"pool_dirs"`
	TestOK     bool              `json:"test_ok"`
	TestOutput string            `json:"test_output"`
	Unit       string            `json:"unit,omitempty"`
	UnitState  string            `json:"unit_state,omitempty"`
}

type CLI struct {
	Binary     string   `json:"binary"`
	Version    string   `json:"version"`
	Branch     string   `json:"branch"`
	IniPath    string   `json:"ini_path"`
	Extensions []string `json:"extensions"`
}

type Result struct {
	FPM []FPM `json:"fpm"`
	CLI []CLI `json:"cli"`
}

type Manager struct {
	Runner   *execx.Runner
	Services *services.Manager
	Extra    []string
	fpmBins  []string
	last     Result
}

func (m *Manager) Last() Result { return m.last }

var fpmGlobs = []string{
	"/usr/sbin/php-fpm*", "/usr/local/sbin/php-fpm*", "/opt/remi/php*/root/usr/sbin/php-fpm",
	"/opt/php*/sbin/php-fpm", "/usr/local/php*/sbin/php-fpm", "/opt/cpanel/ea-php*/root/usr/sbin/php-fpm",
}

var cliGlobs = []string{
	"/usr/bin/php", "/usr/bin/php[0-9]*", "/usr/local/bin/php", "/usr/local/bin/php[0-9]*",
	"/opt/remi/php*/root/usr/bin/php", "/opt/php*/bin/php", "/usr/local/php*/bin/php",
}

var versionRe = regexp.MustCompile(`^PHP (\d+)\.(\d+)\.(\d+)\S*`)

// FPMBinaries returns what the last Detect found (used to allowlist php-fpm -t during deploys)
func (m *Manager) FPMBinaries() []string { return m.fpmBins }

func (m *Manager) Detect(ctx context.Context) Result {
	res := Result{FPM: []FPM{}, CLI: []CLI{}}

	units := map[string]services.Unit{}
	if m.Services.Available() {
		if list, err := m.Services.List(ctx); err == nil {
			for _, u := range list {
				if u.Kind == "php-fpm" {
					units[u.Name] = u
				}
			}
		}
	}

	fpmCands := globAll(fpmGlobs)
	for _, u := range units {
		if u.ExecPath != "" {
			fpmCands = append(fpmCands, u.ExecPath)
		}
	}
	fpmCands = append(fpmCands, m.Extra...)

	seen := map[string]bool{}
	m.fpmBins = nil
	for _, bin := range fpmCands {
		real, err := filepath.EvalSymlinks(bin)
		if err != nil || seen[real] || !strings.Contains(filepath.Base(real), "fpm") {
			continue
		}
		seen[real] = true
		if m.Runner.Allow(bin) != nil {
			continue
		}
		f, ok := m.detectFPM(ctx, bin)
		if !ok {
			continue
		}
		for name, u := range units {
			if u.ExecPath != "" {
				if r, _ := filepath.EvalSymlinks(u.ExecPath); r == real {
					f.Unit, f.UnitState = name, u.ActiveState
				}
			}
		}
		if f.Unit == "" {
			// debian: php8.3-fpm.service runs /usr/sbin/php-fpm8.3
			guess := "php" + f.Branch + "-fpm.service"
			if u, ok := units[guess]; ok {
				f.Unit, f.UnitState = guess, u.ActiveState
			}
		}
		m.fpmBins = append(m.fpmBins, bin)
		res.FPM = append(res.FPM, f)
	}

	seen = map[string]bool{}
	for _, bin := range globAll(cliGlobs) {
		base := filepath.Base(bin)
		// skip php-config, phpize, php-cgi, phpdbg etc
		if strings.ContainsAny(strings.TrimPrefix(base, "php"), "-_abcdefghijklmnopqrstuvwxyz") {
			continue
		}
		real, err := filepath.EvalSymlinks(bin)
		if err != nil || seen[real] {
			continue
		}
		seen[real] = true
		if m.Runner.Allow(bin) != nil {
			continue
		}
		if c, ok := m.detectCLI(ctx, bin); ok {
			res.CLI = append(res.CLI, c)
		}
	}

	sort.Slice(res.FPM, func(i, j int) bool { return res.FPM[i].Version > res.FPM[j].Version })
	sort.Slice(res.CLI, func(i, j int) bool { return res.CLI[i].Version > res.CLI[j].Version })
	m.last = res
	return res
}

func (m *Manager) detectFPM(ctx context.Context, bin string) (FPM, bool) {
	f := FPM{Binary: bin, Global: map[string]string{}, Pools: []Pool{}, PoolFiles: []PoolFile{}}

	v, err := m.Runner.Run(ctx, bin, "-v")
	if err != nil {
		return f, false
	}
	mm := versionRe.FindStringSubmatch(strings.TrimSpace(v.Stdout))
	if mm == nil {
		return f, false
	}
	f.Version = mm[1] + "." + mm[2] + "." + mm[3]
	f.Branch = mm[1] + "." + mm[2]

	if info, err := m.Runner.Run(ctx, bin, "-i"); err == nil {
		f.IniPath = infoValue(info.Stdout, "Loaded Configuration File")
		f.ScanDir = infoValue(info.Stdout, "Scan this dir for additional .ini files")
		if f.IniPath == "(none)" {
			f.IniPath = ""
		}
	}
	if mods, err := m.Runner.Run(ctx, bin, "-m"); err == nil {
		f.Extensions = parseModules(mods.Stdout)
	}

	// -tt prints the whole effective config (needs root, which we are)
	tt, err := m.Runner.Run(ctx, bin, "-tt")
	if err == nil {
		out := tt.Combined()
		f.TestOK = tt.OK()
		f.TestOutput = lastLines(out, 5)
		f.ConfigFile, f.Global, f.Pools = ParseTT(out)
	}

	if f.ConfigFile != "" {
		f.PoolFiles, f.PoolDirs = readPoolFiles(f.ConfigFile)
		for i := range f.Pools {
			for _, pf := range f.PoolFiles {
				for _, s := range pf.Sections {
					if s == f.Pools[i].Name {
						f.Pools[i].File = pf.Path
					}
				}
			}
		}
	}
	for i := range f.Pools {
		f.Pools[i].Listener = inspectListener(f.Pools[i].Values["listen"])
	}
	return f, true
}

func (m *Manager) detectCLI(ctx context.Context, bin string) (CLI, bool) {
	c := CLI{Binary: bin}
	v, err := m.Runner.Run(ctx, bin, "-v")
	if err != nil {
		return c, false
	}
	mm := versionRe.FindStringSubmatch(strings.TrimSpace(v.Stdout))
	if mm == nil {
		return c, false
	}
	c.Version = mm[1] + "." + mm[2] + "." + mm[3]
	c.Branch = mm[1] + "." + mm[2]
	if ini, err := m.Runner.Run(ctx, bin, "--ini"); err == nil {
		for _, l := range strings.Split(ini.Stdout, "\n") {
			if k, val, ok := strings.Cut(l, ":"); ok && strings.TrimSpace(k) == "Loaded Configuration File" {
				c.IniPath = strings.TrimSpace(val)
			}
		}
		if c.IniPath == "(none)" {
			c.IniPath = ""
		}
	}
	if mods, err := m.Runner.Run(ctx, bin, "-m"); err == nil {
		c.Extensions = parseModules(mods.Stdout)
	}
	return c, true
}

// Test runs php-fpm -t for a binary we detected before.
func (m *Manager) Test(ctx context.Context, bin string) (bool, string, error) {
	ok := false
	for _, b := range m.fpmBins {
		if b == bin {
			ok = true
		}
	}
	if !ok {
		return false, "", fmt.Errorf("%s is not a detected php-fpm binary", bin)
	}
	res, err := m.Runner.Run(ctx, bin, "-t")
	if err != nil {
		return false, "", err
	}
	return res.OK(), strings.TrimSpace(res.Combined()), nil
}

// ParseTT parses `php-fpm -tt` output:
//
//	[29-Nov-2026 10:00:00] NOTICE: [global]
//	[29-Nov-2026 10:00:00] NOTICE: 	pid = /run/php/php8.3-fpm.pid
//	[29-Nov-2026 10:00:00] NOTICE: [www]
//	[29-Nov-2026 10:00:00] NOTICE: 	listen = /run/php/php8.3-fpm.sock
//	[29-Nov-2026 10:00:00] NOTICE: configuration file /etc/php/8.3/fpm/php-fpm.conf test is successful
func ParseTT(out string) (string, map[string]string, []Pool) {
	global := map[string]string{}
	var pools []Pool
	confFile := ""
	section := ""
	var cur *Pool

	sc := bufio.NewScanner(strings.NewReader(out))
	sc.Buffer(make([]byte, 64*1024), 4<<20)
	for sc.Scan() {
		line := sc.Text()
		i := strings.Index(line, "NOTICE: ")
		if i < 0 {
			continue
		}
		body := line[i+8:]
		if strings.HasPrefix(body, "configuration file ") {
			rest := strings.TrimPrefix(body, "configuration file ")
			if j := strings.Index(rest, " test is"); j > 0 {
				confFile = rest[:j]
			}
			continue
		}
		trimmed := strings.TrimSpace(body)
		if strings.HasPrefix(trimmed, "[") && strings.HasSuffix(trimmed, "]") && !strings.Contains(trimmed, "=") {
			section = strings.Trim(trimmed, "[]")
			if section != "global" {
				pools = append(pools, Pool{Name: section, Values: map[string]string{}})
				cur = &pools[len(pools)-1]
			} else {
				cur = nil
			}
			continue
		}
		k, v, ok := strings.Cut(trimmed, "=")
		if !ok || section == "" {
			continue
		}
		k, v = strings.TrimSpace(k), strings.TrimSpace(v)
		// -tt prints undefined values as "undefined" or empty, keep them out
		if v == "undefined" {
			continue
		}
		if cur != nil {
			cur.Values[k] = v
		} else {
			global[k] = v
		}
	}
	return confFile, global, pools
}

// readPoolFiles follows include= lines of php-fpm.conf. Pool files are php ini
// syntax, we only need their [section] names here; the panel parses the rest.
func readPoolFiles(conf string) ([]PoolFile, []string) {
	var files []PoolFile
	var dirs []string
	seenDir := map[string]bool{}
	visit := func(path string) {
		b, err := os.ReadFile(path)
		if err != nil || len(b) > 1<<20 {
			return
		}
		pf := PoolFile{Path: path, Content: string(b), SHA256: sha256Hex(b)}
		for _, l := range strings.Split(string(b), "\n") {
			l = strings.TrimSpace(l)
			if strings.HasPrefix(l, "[") && strings.HasSuffix(l, "]") {
				pf.Sections = append(pf.Sections, strings.Trim(l, "[]"))
			}
		}
		files = append(files, pf)
	}

	visit(conf)
	b, err := os.ReadFile(conf)
	if err != nil {
		return files, dirs
	}
	confDir := filepath.Dir(conf)
	for _, l := range strings.Split(string(b), "\n") {
		l = strings.TrimSpace(l)
		if !strings.HasPrefix(l, "include") {
			continue
		}
		_, pattern, ok := strings.Cut(l, "=")
		if !ok {
			continue
		}
		pattern = strings.Trim(strings.TrimSpace(pattern), `"'`)
		// php-fpm expands ${prefix}/etc etc, we only handle the common relative case
		if !filepath.IsAbs(pattern) {
			pattern = filepath.Join(confDir, pattern)
		}
		d := filepath.Dir(pattern)
		if !seenDir[d] {
			seenDir[d] = true
			dirs = append(dirs, d)
		}
		matches, _ := filepath.Glob(pattern)
		sort.Strings(matches)
		for _, mt := range matches {
			visit(mt)
		}
	}
	return files, dirs
}

func inspectListener(listen string) Listener {
	l := Listener{Address: listen}
	if listen == "" {
		return l
	}
	if strings.HasPrefix(listen, "/") {
		l.Type = "unix"
		st, err := os.Stat(listen)
		if err != nil {
			return l
		}
		l.Exists = st.Mode()&os.ModeSocket != 0
		l.Mode = fmt.Sprintf("%04o", st.Mode().Perm())
		if sys, ok := st.Sys().(*syscall.Stat_t); ok {
			l.Owner = lookupUser(sys.Uid)
			l.Group = lookupGroup(sys.Gid)
		}
		return l
	}
	l.Type = "tcp"
	port := listen
	if i := strings.LastIndex(listen, ":"); i >= 0 {
		port = listen[i+1:]
	}
	if p, err := strconv.Atoi(port); err == nil {
		l.Exists = TCPListening(p)
	}
	return l
}

// TCPListening checks /proc/net/tcp{,6} for a LISTEN socket on port
func TCPListening(port int) bool {
	hexPort := fmt.Sprintf(":%04X", port)
	for _, f := range []string{"/proc/net/tcp", "/proc/net/tcp6"} {
		b, err := os.ReadFile(f)
		if err != nil {
			continue
		}
		for _, line := range strings.Split(string(b), "\n")[1:] {
			fields := strings.Fields(line)
			if len(fields) > 3 && strings.HasSuffix(fields[1], hexPort) && fields[3] == "0A" {
				return true
			}
		}
	}
	return false
}

func infoValue(info, key string) string {
	for _, l := range strings.Split(info, "\n") {
		if k, v, ok := strings.Cut(l, "=>"); ok && strings.TrimSpace(k) == key {
			return strings.TrimSpace(v)
		}
	}
	return ""
}

func parseModules(out string) []string {
	var mods []string
	for _, l := range strings.Split(out, "\n") {
		l = strings.TrimSpace(l)
		if l == "" || strings.HasPrefix(l, "[") {
			continue
		}
		mods = append(mods, l)
	}
	sort.Strings(mods)
	return mods
}

func globAll(globs []string) []string {
	var out []string
	for _, g := range globs {
		m, _ := filepath.Glob(g)
		out = append(out, m...)
	}
	return out
}

func lastLines(s string, n int) string {
	lines := strings.Split(strings.TrimSpace(s), "\n")
	if len(lines) > n {
		lines = lines[len(lines)-n:]
	}
	return strings.Join(lines, "\n")
}

func lookupUser(uid uint32) string {
	if u, err := user.LookupId(strconv.Itoa(int(uid))); err == nil {
		return u.Username
	}
	return strconv.Itoa(int(uid))
}

func lookupGroup(gid uint32) string {
	if g, err := user.LookupGroupId(strconv.Itoa(int(gid))); err == nil {
		return g.Name
	}
	return strconv.Itoa(int(gid))
}
