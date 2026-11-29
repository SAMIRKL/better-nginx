package logs

import (
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"betternginx/agent/internal/policy"
)

func setup(t *testing.T, n int) (*policy.Policy, string) {
	dir := t.TempDir()
	p := filepath.Join(dir, "access.log")
	var b strings.Builder
	for i := 0; i < n; i++ {
		status := 200
		if i%10 == 0 {
			status = 404
		}
		fmt.Fprintf(&b, "10.0.0.%d - - [29/Nov/2026:10:%02d:%02d +0000] \"GET /p%d HTTP/1.1\" %d 12 \"-\" \"curl\"\n", i%250, (i/60)%60, i%60, i, status)
	}
	os.WriteFile(p, []byte(b.String()), 0o644)
	pol := policy.New()
	pol.AddRoots(policy.Log, dir)
	return pol, p
}

func TestTailAndPaginate(t *testing.T) {
	// big enough to span several 64k chunks
	pol, p := setup(t, 5000)
	res, err := Read(pol, ReadParams{Path: p, Lines: 100})
	if err != nil {
		t.Fatal(err)
	}
	if len(res.Lines) != 100 || !strings.Contains(res.Lines[99].Text, "/p4999 ") || !strings.Contains(res.Lines[0].Text, "/p4900 ") {
		t.Fatalf("tail wrong: first=%q last=%q", res.Lines[0].Text, res.Lines[99].Text)
	}
	older, _ := Read(pol, ReadParams{Path: p, Lines: 100, Before: res.StartOffset})
	if !strings.Contains(older.Lines[99].Text, "/p4899 ") {
		t.Fatalf("pagination wrong: %q", older.Lines[99].Text)
	}
	// offsets point to the real line start
	b, _ := os.ReadFile(p)
	l := res.Lines[50]
	if !strings.HasPrefix(string(b[l.Offset:]), l.Text) {
		t.Fatal("offset does not match line")
	}
}

func TestFilters(t *testing.T) {
	pol, p := setup(t, 1000)
	res, _ := Read(pol, ReadParams{Path: p, Lines: 1000, Filter: Filter{Status: "404"}})
	if len(res.Lines) != 100 {
		t.Fatalf("404 filter: %d", len(res.Lines))
	}
	res, _ = Read(pol, ReadParams{Path: p, Lines: 1000, Filter: Filter{Status: "4xx", IP: "10.0.0.10"}})
	for _, l := range res.Lines {
		if !strings.HasPrefix(l.Text, "10.0.0.10 ") {
			t.Fatalf("ip filter leaked %q", l.Text)
		}
	}
	res, _ = Read(pol, ReadParams{Path: p, Lines: 1000, Filter: Filter{Text: "/P77 "}})
	if len(res.Lines) != 1 {
		t.Fatalf("text filter: %d", len(res.Lines))
	}
}

func TestFollowAndRotation(t *testing.T) {
	pol, p := setup(t, 10)
	st, _ := os.Stat(p)
	f, _ := os.OpenFile(p, os.O_APPEND|os.O_WRONLY, 0)
	f.WriteString("new line one\nnew line two\npartial")
	f.Close()
	res, _ := Read(pol, ReadParams{Path: p, Mode: "follow", After: st.Size()})
	if len(res.Lines) != 2 || res.Lines[1].Text != "new line two" {
		t.Fatalf("follow: %+v", res.Lines)
	}
	// partial line is not consumed
	if res.EndOffset != st.Size()+int64(len("new line one\nnew line two\n")) {
		t.Fatalf("end offset %d", res.EndOffset)
	}
	os.WriteFile(p, []byte("fresh\n"), 0o644)
	res, _ = Read(pol, ReadParams{Path: p, Mode: "follow", After: 999999})
	if !res.Rotated || len(res.Lines) != 1 {
		t.Fatalf("rotation: %+v", res)
	}
}

func TestOutsideLogRoot(t *testing.T) {
	pol, _ := setup(t, 1)
	if _, err := Read(pol, ReadParams{Path: "/etc/shadow"}); err == nil {
		t.Fatal("read outside log root")
	}
}
