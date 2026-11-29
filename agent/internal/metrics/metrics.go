// Package metrics reads /proc and statfs. Everything returned is a real
// counter or gauge from the kernel; rates are computed by the panel.
package metrics

import (
	"bufio"
	"os"
	"path/filepath"
	"runtime"
	"sort"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"
)

type CPU struct {
	UsagePercent *float64 `json:"usage_percent"` // nil on the very first sample
	Cores        int      `json:"cores"`
	Load1        float64  `json:"load1"`
	Load5        float64  `json:"load5"`
	Load15       float64  `json:"load15"`
}

type Memory struct {
	Total     uint64 `json:"total"`
	Available uint64 `json:"available"`
	Used      uint64 `json:"used"`
	SwapTotal uint64 `json:"swap_total"`
	SwapUsed  uint64 `json:"swap_used"`
}

type Disk struct {
	Mount  string `json:"mount"`
	Device string `json:"device"`
	FSType string `json:"fs_type"`
	Total  uint64 `json:"total"`
	Used   uint64 `json:"used"`
	Free   uint64 `json:"free"`
}

type NetIf struct {
	Name    string `json:"name"`
	RxBytes uint64 `json:"rx_bytes"`
	TxBytes uint64 `json:"tx_bytes"`
}

type Sample struct {
	Time    int64   `json:"time"`
	Uptime  float64 `json:"uptime_seconds"`
	CPU     CPU     `json:"cpu"`
	Memory  Memory  `json:"memory"`
	Disks   []Disk  `json:"disks"`
	Network []NetIf `json:"network"`
}

type Collector struct {
	mu        sync.Mutex
	lastIdle  uint64
	lastTotal uint64
}

func (c *Collector) Sample() Sample {
	s := Sample{Time: time.Now().Unix()}
	s.Uptime = readUptime()
	s.CPU = c.cpu()
	s.Memory = readMem()
	s.Disks = readDisks()
	s.Network = readNet()
	return s
}

func (c *Collector) cpu() CPU {
	out := CPU{Cores: runtime.NumCPU()}
	if b, err := os.ReadFile("/proc/loadavg"); err == nil {
		f := strings.Fields(string(b))
		if len(f) >= 3 {
			out.Load1, _ = strconv.ParseFloat(f[0], 64)
			out.Load5, _ = strconv.ParseFloat(f[1], 64)
			out.Load15, _ = strconv.ParseFloat(f[2], 64)
		}
	}
	idle, total, ok := readCPUTimes()
	if !ok {
		return out
	}
	c.mu.Lock()
	defer c.mu.Unlock()
	if c.lastTotal == 0 {
		// first call: take a short second sample so we can answer right away
		c.lastIdle, c.lastTotal = idle, total
		c.mu.Unlock()
		time.Sleep(250 * time.Millisecond)
		c.mu.Lock()
		idle, total, _ = readCPUTimes()
	}
	dTotal := float64(total - c.lastTotal)
	dIdle := float64(idle - c.lastIdle)
	c.lastIdle, c.lastTotal = idle, total
	if dTotal > 0 {
		v := (1 - dIdle/dTotal) * 100
		v = float64(int(v*10)) / 10
		out.UsagePercent = &v
	}
	return out
}

func readCPUTimes() (idle, total uint64, ok bool) {
	f, err := os.Open("/proc/stat")
	if err != nil {
		return 0, 0, false
	}
	defer f.Close()
	sc := bufio.NewScanner(f)
	if !sc.Scan() {
		return 0, 0, false
	}
	fields := strings.Fields(sc.Text())
	if len(fields) < 5 || fields[0] != "cpu" {
		return 0, 0, false
	}
	for i, v := range fields[1:] {
		n, _ := strconv.ParseUint(v, 10, 64)
		// guest/guest_nice are already counted in user/nice
		if i >= 8 {
			break
		}
		total += n
		if i == 3 || i == 4 { // idle + iowait
			idle += n
		}
	}
	return idle, total, true
}

func readMem() Memory {
	m := Memory{}
	f, err := os.Open("/proc/meminfo")
	if err != nil {
		return m
	}
	defer f.Close()
	vals := map[string]uint64{}
	sc := bufio.NewScanner(f)
	for sc.Scan() {
		k, v, ok := strings.Cut(sc.Text(), ":")
		if !ok {
			continue
		}
		n, _ := strconv.ParseUint(strings.Fields(v)[0], 10, 64)
		vals[k] = n * 1024
	}
	m.Total = vals["MemTotal"]
	m.Available = vals["MemAvailable"]
	if m.Total > m.Available {
		m.Used = m.Total - m.Available
	}
	m.SwapTotal = vals["SwapTotal"]
	if vals["SwapTotal"] > vals["SwapFree"] {
		m.SwapUsed = vals["SwapTotal"] - vals["SwapFree"]
	}
	return m
}

var realFS = map[string]bool{"ext2": true, "ext3": true, "ext4": true, "xfs": true, "btrfs": true, "zfs": true, "f2fs": true, "vfat": true, "jfs": true, "reiserfs": true, "overlay": true}

func readDisks() []Disk {
	out := []Disk{}
	b, err := os.ReadFile("/proc/mounts")
	if err != nil {
		return out
	}
	seen := map[string]bool{}
	for _, line := range strings.Split(string(b), "\n") {
		f := strings.Fields(line)
		if len(f) < 3 || !realFS[f[2]] || seen[f[0]] {
			continue
		}
		// overlay only for "/" (containers), otherwise it's docker layers noise
		if f[2] == "overlay" && f[1] != "/" {
			continue
		}
		var st syscall.Statfs_t
		if syscall.Statfs(f[1], &st) != nil || st.Blocks == 0 {
			continue
		}
		seen[f[0]] = true
		bs := uint64(st.Bsize)
		total := st.Blocks * bs
		free := st.Bavail * bs
		out = append(out, Disk{Mount: f[1], Device: f[0], FSType: f[2], Total: total, Free: free, Used: total - st.Bfree*bs})
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Mount < out[j].Mount })
	return out
}

func readNet() []NetIf {
	out := []NetIf{}
	b, err := os.ReadFile("/proc/net/dev")
	if err != nil {
		return out
	}
	for _, line := range strings.Split(string(b), "\n")[2:] {
		name, rest, ok := strings.Cut(line, ":")
		if !ok {
			continue
		}
		name = strings.TrimSpace(name)
		if name == "lo" || strings.HasPrefix(name, "veth") || strings.HasPrefix(name, "docker") || strings.HasPrefix(name, "br-") {
			continue
		}
		f := strings.Fields(rest)
		if len(f) < 9 {
			continue
		}
		rx, _ := strconv.ParseUint(f[0], 10, 64)
		tx, _ := strconv.ParseUint(f[8], 10, 64)
		out = append(out, NetIf{Name: name, RxBytes: rx, TxBytes: tx})
	}
	return out
}

func readUptime() float64 {
	b, err := os.ReadFile("/proc/uptime")
	if err != nil {
		return 0
	}
	v, _ := strconv.ParseFloat(strings.Fields(string(b))[0], 64)
	return v
}

// ---- system info

type Info struct {
	Hostname    string  `json:"hostname"`
	OSID        string  `json:"os_id"`
	OSVersion   string  `json:"os_version"`
	OSPretty    string  `json:"os_pretty"`
	Kernel      string  `json:"kernel"`
	Arch        string  `json:"arch"`
	CPUModel    string  `json:"cpu_model"`
	Cores       int     `json:"cores"`
	MemoryTotal uint64  `json:"memory_total"`
	Uptime      float64 `json:"uptime_seconds"`
	Init        string  `json:"init"`
	Container   bool    `json:"container"`
}

func SystemInfo(init string) Info {
	in := Info{Arch: runtime.GOARCH, Cores: runtime.NumCPU(), Init: init}
	in.Hostname, _ = os.Hostname()
	if b, err := os.ReadFile("/etc/os-release"); err == nil {
		for _, l := range strings.Split(string(b), "\n") {
			k, v, ok := strings.Cut(l, "=")
			if !ok {
				continue
			}
			v = strings.Trim(v, `"`)
			switch k {
			case "ID":
				in.OSID = v
			case "VERSION_ID":
				in.OSVersion = v
			case "PRETTY_NAME":
				in.OSPretty = v
			}
		}
	}
	if b, err := os.ReadFile("/proc/sys/kernel/osrelease"); err == nil {
		in.Kernel = strings.TrimSpace(string(b))
	}
	if b, err := os.ReadFile("/proc/cpuinfo"); err == nil {
		for _, l := range strings.Split(string(b), "\n") {
			if strings.HasPrefix(l, "model name") {
				_, v, _ := strings.Cut(l, ":")
				in.CPUModel = strings.TrimSpace(v)
				break
			}
		}
	}
	in.MemoryTotal = readMem().Total
	in.Uptime = readUptime()
	if _, err := os.Stat("/.dockerenv"); err == nil {
		in.Container = true
	}
	return in
}

// ---- php-fpm processes

type FPMMaster struct {
	PID      int            `json:"pid"`
	Config   string         `json:"config"`
	Pools    map[string]int `json:"pools"`
	RSSBytes uint64         `json:"rss_bytes"`
}

// FPMProcesses groups "php-fpm: pool www" workers under their master.
// Counts are real process counts; active/idle split would need pm.status_path.
func FPMProcesses() []FPMMaster {
	entries, err := os.ReadDir("/proc")
	if err != nil {
		return nil
	}
	type proc struct {
		pid, ppid int
		cmd       string
		rss       uint64
	}
	var procs []proc
	page := uint64(os.Getpagesize())
	for _, e := range entries {
		pid, err := strconv.Atoi(e.Name())
		if err != nil {
			continue
		}
		raw, err := os.ReadFile(filepath.Join("/proc", e.Name(), "cmdline"))
		if err != nil || !strings.HasPrefix(string(raw), "php-fpm") {
			continue
		}
		cmd := strings.TrimRight(strings.ReplaceAll(string(raw), "\x00", " "), " ")
		p := proc{pid: pid, cmd: cmd}
		if st, err := os.ReadFile(filepath.Join("/proc", e.Name(), "stat")); err == nil {
			// ppid is the 4th field, after "pid (comm) state"
			s := string(st)
			if i := strings.LastIndex(s, ")"); i > 0 {
				f := strings.Fields(s[i+1:])
				if len(f) > 1 {
					p.ppid, _ = strconv.Atoi(f[1])
				}
			}
		}
		if sm, err := os.ReadFile(filepath.Join("/proc", e.Name(), "statm")); err == nil {
			f := strings.Fields(string(sm))
			if len(f) > 1 {
				n, _ := strconv.ParseUint(f[1], 10, 64)
				p.rss = n * page
			}
		}
		procs = append(procs, p)
	}
	masters := map[int]*FPMMaster{}
	for _, p := range procs {
		if i := strings.Index(p.cmd, "master process"); i >= 0 {
			cfg := strings.Trim(strings.TrimSpace(p.cmd[i+len("master process"):]), "()")
			masters[p.pid] = &FPMMaster{PID: p.pid, Config: cfg, Pools: map[string]int{}, RSSBytes: p.rss}
		}
	}
	for _, p := range procs {
		if i := strings.Index(p.cmd, "pool "); i >= 0 {
			if m, ok := masters[p.ppid]; ok {
				m.Pools[strings.TrimSpace(p.cmd[i+5:])]++
				m.RSSBytes += p.rss
			}
		}
	}
	out := []FPMMaster{}
	for _, m := range masters {
		out = append(out, *m)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Config < out[j].Config })
	return out
}
