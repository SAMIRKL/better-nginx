// Package logs reads nginx logs in pieces. Nothing here loads a whole file:
// tail reads backwards in 64k chunks, follow/chunk read forward from an offset.
package logs

import (
	"bufio"
	"bytes"
	"compress/gzip"
	"encoding/base64"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"

	"betternginx/agent/internal/ops"
	"betternginx/agent/internal/policy"
)

const (
	chunkSize   = 64 << 10
	maxScan     = 64 << 20 // stop scanning backwards after this much when filtering
	maxLines    = 5000
	maxFollow   = 512 << 10
	maxDownload = 4 << 20
)

type Filter struct {
	Text   string `json:"text"`
	IP     string `json:"ip"`
	Status string `json:"status"` // 404, 5xx, 4xx
	Since  int64  `json:"since"`  // unix seconds
	Until  int64  `json:"until"`
	Host   string `json:"host"`
}

type ReadParams struct {
	Path   string `json:"path"`
	Mode   string `json:"mode"` // tail | follow
	Lines  int    `json:"lines"`
	Before int64  `json:"before"` // tail: lines ending before this offset (0 = EOF)
	After  int64  `json:"after"`  // follow: bytes after this offset
	Filter Filter `json:"filter"`
}

type Line struct {
	Offset int64  `json:"offset"`
	Text   string `json:"text"`
}

type ReadResult struct {
	Path        string `json:"path"`
	Size        int64  `json:"size"`
	Lines       []Line `json:"lines"`
	StartOffset int64  `json:"start_offset"` // pass as `before` to get older lines
	EndOffset   int64  `json:"end_offset"`   // pass as `after` to follow
	Exhausted   bool   `json:"exhausted"`    // reached start of file / scan limit
	Rotated     bool   `json:"rotated"`      // file got smaller than `after` -> logrotate
	Compressed  bool   `json:"compressed"`
}

func Read(pol *policy.Policy, p ReadParams) (ReadResult, error) {
	real, err := pol.Check(policy.Log, p.Path)
	if err != nil {
		return ReadResult{}, ops.Errf("path_denied", "%v", err)
	}
	if p.Lines <= 0 || p.Lines > maxLines {
		p.Lines = 200
	}
	f, err := os.Open(real)
	if err != nil {
		return ReadResult{}, ops.Errf("not_found", "%v", err)
	}
	defer f.Close()
	st, err := f.Stat()
	if err != nil || !st.Mode().IsRegular() {
		return ReadResult{}, ops.Errf("read_failed", "%s is not a regular file", p.Path)
	}
	res := ReadResult{Path: p.Path, Size: st.Size(), Lines: []Line{}}
	match := compile(p.Filter)

	if strings.HasSuffix(real, ".gz") {
		res.Compressed = true
		return readGzip(f, res, p.Lines, match)
	}

	switch p.Mode {
	case "follow":
		if p.After > st.Size() {
			res.Rotated = true
			p.After = 0
		}
		return follow(f, res, p.After, p.Lines, match)
	default:
		end := p.Before
		if end <= 0 || end > st.Size() {
			end = st.Size()
		}
		return tail(f, res, end, p.Lines, match)
	}
}

func tail(f *os.File, res ReadResult, end int64, want int, match func(string) bool) (ReadResult, error) {
	var collected []Line
	pos := end
	var carry []byte // partial line at the start of the previous chunk
	scanned := int64(0)

	for pos > 0 && len(collected) < want && scanned < maxScan {
		size := int64(chunkSize)
		if pos < size {
			size = pos
		}
		pos -= size
		buf := make([]byte, size)
		if _, err := f.ReadAt(buf, pos); err != nil && err != io.EOF {
			return res, ops.Errf("read_failed", "%v", err)
		}
		scanned += size
		buf = append(buf, carry...)
		// split into lines; the first piece may be partial unless we're at the file start
		parts := bytes.Split(buf, []byte("\n"))
		start := 0
		if pos > 0 {
			carry = append([]byte(nil), parts[0]...)
			start = 1
		} else {
			carry = nil
		}
		// offsets: walk back from the end of this buffer
		off := pos + int64(len(buf))
		for i := len(parts) - 1; i >= start; i-- {
			line := parts[i]
			off -= int64(len(line))
			lineOff := off
			off-- // the newline
			if len(line) == 0 {
				continue
			}
			if match(string(line)) {
				collected = append(collected, Line{Offset: lineOff, Text: string(line)})
				if len(collected) >= want {
					break
				}
			}
		}
		if len(collected) >= want {
			res.StartOffset = collected[len(collected)-1].Offset
			break
		}
		res.StartOffset = pos
	}
	if pos == 0 && carry == nil && len(collected) < want {
		res.Exhausted = true
	}
	if scanned >= maxScan {
		res.Exhausted = true
	}
	// we collected newest first, the ui wants oldest first
	for i, j := 0, len(collected)-1; i < j; i, j = i+1, j-1 {
		collected[i], collected[j] = collected[j], collected[i]
	}
	res.Lines = collected
	if res.Lines == nil {
		res.Lines = []Line{} // json [] not null
	}
	res.EndOffset = end
	return res, nil
}

func follow(f *os.File, res ReadResult, after int64, want int, match func(string) bool) (ReadResult, error) {
	if _, err := f.Seek(after, io.SeekStart); err != nil {
		return res, ops.Errf("read_failed", "%v", err)
	}
	r := bufio.NewReaderSize(io.LimitReader(f, maxFollow), 64<<10)
	off := after
	for len(res.Lines) < want {
		line, err := r.ReadString('\n')
		if err != nil {
			// incomplete last line: don't consume it, next poll gets it whole
			break
		}
		lineOff := off
		off += int64(len(line))
		text := strings.TrimRight(line, "\r\n")
		if text != "" && match(text) {
			res.Lines = append(res.Lines, Line{Offset: lineOff, Text: text})
		}
	}
	res.StartOffset = after
	res.EndOffset = off
	return res, nil
}

// rotated .gz logs: stream through and keep the last N matches
func readGzip(f *os.File, res ReadResult, want int, match func(string) bool) (ReadResult, error) {
	gz, err := gzip.NewReader(f)
	if err != nil {
		return res, ops.Errf("read_failed", "not a gzip file: %v", err)
	}
	defer gz.Close()
	sc := bufio.NewScanner(io.LimitReader(gz, maxScan))
	sc.Buffer(make([]byte, 64<<10), 1<<20)
	ring := make([]Line, 0, want)
	n := int64(0)
	for sc.Scan() {
		t := sc.Text()
		n++
		if !match(t) {
			continue
		}
		if len(ring) == want {
			ring = ring[1:]
		}
		ring = append(ring, Line{Offset: n, Text: t})
	}
	res.Lines = ring
	if res.Lines == nil {
		res.Lines = []Line{}
	}
	res.Exhausted = true
	return res, nil
}

// ---- filters

var (
	// combined: 1.2.3.4 - - [29/Nov/2026:10:00:00 +0000] "GET / HTTP/1.1" 200 ...
	accessTime = regexp.MustCompile(`\[(\d{2}/\w{3}/\d{4}:\d{2}:\d{2}:\d{2} [+-]\d{4})\]`)
	accessStat = regexp.MustCompile(`" (\d{3}) `)
	// error log: 2026/11/29 10:00:00 [error] ...
	errorTime = regexp.MustCompile(`^(\d{4}/\d{2}/\d{2} \d{2}:\d{2}:\d{2})`)
)

func compile(fl Filter) func(string) bool {
	if fl == (Filter{}) {
		return func(string) bool { return true }
	}
	text := strings.ToLower(fl.Text)
	host := strings.ToLower(fl.Host)
	return func(line string) bool {
		if text != "" && !strings.Contains(strings.ToLower(line), text) {
			return false
		}
		if host != "" && !strings.Contains(strings.ToLower(line), host) {
			return false
		}
		if fl.IP != "" {
			first, _, _ := strings.Cut(line, " ")
			if first != fl.IP && !strings.Contains(line, "client: "+fl.IP) {
				return false
			}
		}
		if fl.Status != "" {
			m := accessStat.FindStringSubmatch(line)
			if m == nil {
				return false
			}
			if strings.HasSuffix(fl.Status, "xx") {
				if m[1][0] != fl.Status[0] {
					return false
				}
			} else if m[1] != fl.Status {
				return false
			}
		}
		if fl.Since > 0 || fl.Until > 0 {
			ts := lineTime(line)
			if ts.IsZero() {
				return false
			}
			if fl.Since > 0 && ts.Unix() < fl.Since {
				return false
			}
			if fl.Until > 0 && ts.Unix() > fl.Until {
				return false
			}
		}
		return true
	}
}

func lineTime(line string) time.Time {
	if m := accessTime.FindStringSubmatch(line); m != nil {
		t, _ := time.Parse("02/Jan/2006:15:04:05 -0700", m[1])
		return t
	}
	if m := errorTime.FindStringSubmatch(line); m != nil {
		t, _ := time.ParseInLocation("2006/01/02 15:04:05", m[1], time.Local)
		return t
	}
	return time.Time{}
}

// ---- listing / download

type LogFile struct {
	Path       string `json:"path"`
	Name       string `json:"name"`
	Size       int64  `json:"size"`
	Mtime      int64  `json:"mtime"`
	Compressed bool   `json:"compressed"`
	Rotated    bool   `json:"rotated"`
}

var rotatedRe = regexp.MustCompile(`\.(\d+)(\.gz)?$|-\d{8}(\.gz)?$`)

func List(pol *policy.Policy) ([]LogFile, string) {
	out := []LogFile{}
	for _, root := range pol.Roots(policy.Log) {
		ents, err := os.ReadDir(root)
		if err != nil {
			continue
		}
		for _, e := range ents {
			if e.IsDir() {
				continue
			}
			info, err := e.Info()
			if err != nil || !info.Mode().IsRegular() {
				continue
			}
			p := root + "/" + e.Name()
			out = append(out, LogFile{
				Path: p, Name: e.Name(), Size: info.Size(), Mtime: info.ModTime().Unix(),
				Compressed: strings.HasSuffix(e.Name(), ".gz"), Rotated: rotatedRe.MatchString(e.Name()),
			})
		}
	}
	for _, p := range pol.Files(policy.Log) {
		info, err := os.Stat(p)
		if err != nil || !info.Mode().IsRegular() {
			continue
		}
		out = append(out, LogFile{Path: p, Name: filepath.Base(p), Size: info.Size(), Mtime: info.ModTime().Unix(), Compressed: strings.HasSuffix(p, ".gz"), Rotated: rotatedRe.MatchString(p)})
	}
	// logrotate config, if any, so the ui can explain rotation
	rot := ""
	for _, p := range []string{"/etc/logrotate.d/nginx", "/etc/logrotate.d/openresty", "/etc/logrotate.d/angie"} {
		if b, err := os.ReadFile(p); err == nil && len(b) < 64<<10 {
			rot = string(b)
			break
		}
	}
	return out, rot
}

type ChunkResult struct {
	Data   string `json:"data"` // base64
	Offset int64  `json:"offset"`
	Next   int64  `json:"next"`
	Size   int64  `json:"size"`
	EOF    bool   `json:"eof"`
}

func Chunk(pol *policy.Policy, path string, offset, length int64) (ChunkResult, error) {
	real, err := pol.Check(policy.Log, path)
	if err != nil {
		return ChunkResult{}, ops.Errf("path_denied", "%v", err)
	}
	return ReadChunk(real, offset, length)
}

// ReadChunk is shared with backup downloads
func ReadChunk(real string, offset, length int64) (ChunkResult, error) {
	if length <= 0 || length > maxDownload {
		length = maxDownload
	}
	f, err := os.Open(real)
	if err != nil {
		return ChunkResult{}, ops.Errf("not_found", "%v", err)
	}
	defer f.Close()
	st, _ := f.Stat()
	buf := make([]byte, length)
	n, err := f.ReadAt(buf, offset)
	if err != nil && err != io.EOF {
		return ChunkResult{}, ops.Errf("read_failed", "%v", err)
	}
	next := offset + int64(n)
	return ChunkResult{
		Data: base64.StdEncoding.EncodeToString(buf[:n]), Offset: offset, Next: next,
		Size: st.Size(), EOF: next >= st.Size(),
	}, nil
}
