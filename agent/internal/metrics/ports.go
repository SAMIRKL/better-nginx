package metrics

import (
	"fmt"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
)

type Listen struct {
	Proto   string `json:"proto"` // tcp | tcp6
	Address string `json:"address"`
	Port    int    `json:"port"`
	PID     int    `json:"pid,omitempty"`
	Process string `json:"process,omitempty"`
}

// ListeningPorts reads /proc/net/tcp{,6} and maps socket inodes to processes,
// used for "port 80 is already taken by apache2" style conflicts.
func ListeningPorts() []Listen {
	inodes := map[string]Listen{}
	for _, proto := range []string{"tcp", "tcp6"} {
		b, err := os.ReadFile("/proc/net/" + proto)
		if err != nil {
			continue
		}
		lines := strings.Split(string(b), "\n")
		for _, line := range lines[1:] {
			f := strings.Fields(line)
			if len(f) < 10 || f[3] != "0A" {
				continue
			}
			addr, port := decodeAddr(f[1])
			inodes[f[9]] = Listen{Proto: proto, Address: addr, Port: port}
		}
	}
	if len(inodes) > 0 {
		procs, _ := os.ReadDir("/proc")
		for _, p := range procs {
			pid, err := strconv.Atoi(p.Name())
			if err != nil {
				continue
			}
			fdDir := filepath.Join("/proc", p.Name(), "fd")
			fds, err := os.ReadDir(fdDir)
			if err != nil {
				continue
			}
			var comm string
			for _, fd := range fds {
				link, err := os.Readlink(filepath.Join(fdDir, fd.Name()))
				if err != nil || !strings.HasPrefix(link, "socket:[") {
					continue
				}
				ino := strings.TrimSuffix(strings.TrimPrefix(link, "socket:["), "]")
				l, ok := inodes[ino]
				if !ok || l.PID != 0 {
					continue
				}
				if comm == "" {
					c, _ := os.ReadFile(filepath.Join("/proc", p.Name(), "comm"))
					comm = strings.TrimSpace(string(c))
				}
				l.PID, l.Process = pid, comm
				inodes[ino] = l
			}
		}
	}
	out := make([]Listen, 0, len(inodes))
	for _, l := range inodes {
		out = append(out, l)
	}
	sort.Slice(out, func(i, j int) bool {
		if out[i].Port != out[j].Port {
			return out[i].Port < out[j].Port
		}
		return out[i].Proto < out[j].Proto
	})
	return out
}

func decodeAddr(s string) (string, int) {
	h, p, ok := strings.Cut(s, ":")
	if !ok {
		return "", 0
	}
	port, _ := strconv.ParseInt(p, 16, 32)
	switch len(h) {
	case 8:
		b := make([]byte, 4)
		for i := 0; i < 4; i++ {
			v, _ := strconv.ParseUint(h[i*2:i*2+2], 16, 8)
			b[3-i] = byte(v)
		}
		return fmt.Sprintf("%d.%d.%d.%d", b[0], b[1], b[2], b[3]), int(port)
	case 32:
		if h == strings.Repeat("0", 32) {
			return "::", int(port)
		}
		if h == "0000000000000000FFFF000000000000" || strings.HasPrefix(h, "0000000000000000FFFF0000") {
			// v4 mapped
			v4 := h[24:]
			b := make([]byte, 4)
			for i := 0; i < 4; i++ {
				v, _ := strconv.ParseUint(v4[i*2:i*2+2], 16, 8)
				b[3-i] = byte(v)
			}
			return fmt.Sprintf("::ffff:%d.%d.%d.%d", b[0], b[1], b[2], b[3]), int(port)
		}
		if h == "00000000000000000000000001000000" {
			return "::1", int(port)
		}
		return "[" + strings.ToLower(h) + "]", int(port)
	}
	return h, int(port)
}
