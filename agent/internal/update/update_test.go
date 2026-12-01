package update

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"sync"
	"testing"
	"time"
)

type entry struct {
	name string
	body string
	typ  byte
	link string
}

func tarball(t *testing.T, entries []entry) []byte {
	t.Helper()
	var buf bytes.Buffer
	gz := gzip.NewWriter(&buf)
	tw := tar.NewWriter(gz)
	for _, e := range entries {
		typ := e.typ
		if typ == 0 {
			typ = tar.TypeReg
		}
		hdr := &tar.Header{Name: e.name, Mode: 0o755, Size: int64(len(e.body)), Typeflag: typ, Linkname: e.link}
		if typ != tar.TypeReg {
			hdr.Size = 0
		}
		if err := tw.WriteHeader(hdr); err != nil {
			t.Fatal(err)
		}
		if typ == tar.TypeReg {
			tw.Write([]byte(e.body))
		}
	}
	tw.Close()
	gz.Close()
	return buf.Bytes()
}

func release(t *testing.T, version string, extra ...entry) []byte {
	mf, _ := json.Marshal(Manifest{Format: Format, Version: version, Arch: runtime.GOARCH, Changelog: "- things for " + version})
	p := "better-nginx-" + version + "/"
	return tarball(t, append([]entry{
		{name: p + "release.json", body: string(mf)},
		{name: p + "backend/", typ: tar.TypeDir},
		{name: p + "backend/artisan", body: "<?php // " + version},
		{name: p + "bin/better-nginx-agent", body: "agent " + version},
	}, extra...))
}

type keypair struct {
	pub  ed25519.PublicKey
	priv ed25519.PrivateKey
	path string
}

func newKey(t *testing.T, dir string) keypair {
	pub, priv, _ := ed25519.GenerateKey(rand.Reader)
	der, _ := x509.MarshalPKIXPublicKey(pub)
	path := filepath.Join(dir, "release.pub.pem")
	os.WriteFile(path, pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: der}), 0o644)
	return keypair{pub, priv, path}
}

func sign(k keypair, version string, pkg []byte) string {
	sum := sha256.Sum256(pkg)
	s := Sidecar{Version: version, Arch: runtime.GOARCH, SHA256: hex.EncodeToString(sum[:])}
	sig := ed25519.Sign(k.priv, s.Statement())
	return fmt.Sprintf("format=%s\nversion=%s\narch=%s\nsha256=%s\nsignature=%s\n", Format, s.Version, s.Arch, s.SHA256, base64.StdEncoding.EncodeToString(sig))
}

// fake host: records calls, the artisan "migrate" changes the db file
type fakeSys struct {
	mu        sync.Mutex
	calls     []string
	db        string
	healthErr error
	migErr    error
}

func (f *fakeSys) add(s string) {
	f.mu.Lock()
	f.calls = append(f.calls, s)
	f.mu.Unlock()
}
func (f *fakeSys) Stop(_ context.Context, u string) error  { f.add("stop " + u); return nil }
func (f *fakeSys) Start(_ context.Context, u string) error { f.add("start " + u); return nil }
func (f *fakeSys) Artisan(_ context.Context, args ...string) (string, error) {
	f.add("artisan " + strings.Join(args, " "))
	if args[0] == "migrate" {
		os.WriteFile(f.db, []byte("migrated"), 0o640)
		return "", f.migErr
	}
	return "", nil
}
func (f *fakeSys) Healthy(context.Context) error { f.add("health"); return f.healthErr }
func (f *fakeSys) ResetCaches() error            { f.add("reset caches"); return nil }

type env struct {
	m   *Manager
	sys *fakeSys
	key keypair
	dir string
}

func setup(t *testing.T) env {
	dir := t.TempDir()
	k := newKey(t, dir)
	install := filepath.Join(dir, "opt")
	data := filepath.Join(dir, "data")
	os.MkdirAll(filepath.Join(data, "updates", "incoming"), 0o755)
	// 1.0.0 is installed
	os.MkdirAll(filepath.Join(install, "releases"), 0o755)
	if err := Extract(bytes.NewReader(release(t, "1.0.0")), "1.0.0", filepath.Join(install, "releases", "1.0.0")); err != nil {
		t.Fatal(err)
	}
	os.Symlink("releases/1.0.0", filepath.Join(install, "current"))
	db := filepath.Join(data, "database.sqlite")
	os.WriteFile(db, []byte("original"), 0o640)
	envFile := filepath.Join(dir, "panel.env")
	os.WriteFile(envFile, []byte("APP_KEY=x"), 0o640)
	sys := &fakeSys{db: db}
	m := &Manager{InstallDir: install, DataDir: data, PublicKey: k.path, DBPath: db, EnvFile: envFile, Sys: sys}
	return env{m, sys, k, dir}
}

func (e env) offer(t *testing.T, version string, pkg []byte) string {
	name := fmt.Sprintf("better-nginx-%s-linux-%s.tar.gz", version, runtime.GOARCH)
	os.WriteFile(filepath.Join(e.m.Incoming(), name), pkg, 0o644)
	os.WriteFile(filepath.Join(e.m.Incoming(), name+".sig"), []byte(sign(e.key, version, pkg)), 0o644)
	return name
}

func wait(t *testing.T, m *Manager) *State {
	for i := 0; i < 200; i++ {
		m.mu.Lock()
		r := m.running
		m.mu.Unlock()
		if !r {
			st, _ := m.Status()
			return st
		}
		time.Sleep(10 * time.Millisecond)
	}
	t.Fatal("update did not finish")
	return nil
}

func TestSignatureBindsPackageVersionAndArch(t *testing.T) {
	e := setup(t)
	pkg := release(t, "1.0.1")
	name := e.offer(t, "1.0.1", pkg)
	info, err := e.m.Inspect(name)
	if err != nil || info.Version != "1.0.1" || !info.Newer || info.Current != "1.0.0" || info.Changelog != "- things for 1.0.1" {
		t.Fatalf("%+v %v", info, err)
	}

	// one byte changed
	bad := append([]byte{}, pkg...)
	bad[len(bad)-5] ^= 1
	os.WriteFile(filepath.Join(e.m.Incoming(), name), bad, 0o644)
	if _, err := e.m.Inspect(name); err == nil || !strings.Contains(err.Error(), "does not match the signed") {
		t.Fatalf("tampered package accepted: %v", err)
	}

	// signed by another key
	other := newKey(t, t.TempDir())
	os.WriteFile(filepath.Join(e.m.Incoming(), name), pkg, 0o644)
	os.WriteFile(filepath.Join(e.m.Incoming(), name+".sig"), []byte(sign(other, "1.0.1", pkg)), 0o644)
	if _, err := e.m.Inspect(name); err == nil || !strings.Contains(err.Error(), "release key") {
		t.Fatalf("foreign key accepted: %v", err)
	}

	// a valid 1.0.1 signature can't be renamed into 2.0.0
	os.WriteFile(filepath.Join(e.m.Incoming(), name+".sig"), []byte(sign(e.key, "1.0.1", pkg)), 0o644)
	renamed := strings.Replace(name, "1.0.1", "2.0.0", 1)
	os.Rename(filepath.Join(e.m.Incoming(), name), filepath.Join(e.m.Incoming(), renamed))
	os.Rename(filepath.Join(e.m.Incoming(), name+".sig"), filepath.Join(e.m.Incoming(), renamed+".sig"))
	if _, err := e.m.Inspect(renamed); err == nil {
		t.Fatal("relabelled package accepted")
	}
	sc := strings.Replace(sign(e.key, "1.0.1", pkg), "version=1.0.1", "version=2.0.0", 1)
	os.WriteFile(filepath.Join(e.m.Incoming(), renamed+".sig"), []byte(sc), 0o644)
	if _, err := e.m.Inspect(renamed); err == nil || !strings.Contains(err.Error(), "release key") {
		t.Fatalf("edited version accepted: %v", err)
	}
}

func TestSymlinkedPackageIsRefused(t *testing.T) {
	e := setup(t)
	name := e.offer(t, "1.0.1", release(t, "1.0.1"))
	real := filepath.Join(e.dir, "elsewhere.tar.gz")
	os.Rename(filepath.Join(e.m.Incoming(), name), real)
	os.Symlink(real, filepath.Join(e.m.Incoming(), name))
	if _, err := e.m.Start(name, false); err == nil {
		t.Fatal("symlink followed")
	}
}

func TestExtractRefusesUnsafeEntries(t *testing.T) {
	p := "better-nginx-1.0.1/"
	cases := map[string][]entry{
		"climb":    {{name: p + "../../etc/cron.d/x", body: "x"}},
		"outside":  {{name: "other/file", body: "x"}},
		"symlink":  {{name: p + "bin/link", typ: tar.TypeSymlink, link: "/etc/shadow"}},
		"hardlink": {{name: p + "bin/link", typ: tar.TypeLink, link: p + "release.json"}},
		"device":   {{name: p + "dev", typ: tar.TypeChar}},
		"dup":      {{name: p + "a", body: "1"}, {name: p + "a", body: "2"}},
	}
	for name, entries := range cases {
		dest := filepath.Join(t.TempDir(), "rel")
		if err := Extract(bytes.NewReader(tarball(t, entries)), "1.0.1", dest); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
	// setuid and world-write bits are dropped
	var buf bytes.Buffer
	gz := gzip.NewWriter(&buf)
	tw := tar.NewWriter(gz)
	tw.WriteHeader(&tar.Header{Name: p + "bin/x", Mode: 0o4777, Size: 1, Typeflag: tar.TypeReg})
	tw.Write([]byte("x"))
	tw.Close()
	gz.Close()
	dest := filepath.Join(t.TempDir(), "rel")
	if err := Extract(&buf, "1.0.1", dest); err != nil {
		t.Fatal(err)
	}
	st, _ := os.Stat(filepath.Join(dest, "bin", "x"))
	if st.Mode()&os.ModeSetuid != 0 || st.Mode().Perm()&0o022 != 0 {
		t.Fatalf("mode %v", st.Mode())
	}
}

func TestUpdateSucceeds(t *testing.T) {
	e := setup(t)
	restarted := make(chan bool, 1)
	e.m.Restart = func() { restarted <- true }
	name := e.offer(t, "1.0.1", release(t, "1.0.1"))
	if _, err := e.m.Start(name, false); err != nil {
		t.Fatal(err)
	}
	// a second one while it runs
	if _, err := e.m.Start(name, false); err == nil {
		t.Error("concurrent update accepted")
	}
	st := wait(t, e.m)
	if st.Status != "succeeded" || e.m.CurrentVersion() != "1.0.1" {
		t.Fatalf("%+v", st)
	}
	want := "stop better-nginx-worker,stop better-nginx-scheduler,stop better-nginx-panel,reset caches,artisan migrate --force --no-interaction,artisan optimize,start better-nginx-panel,start better-nginx-scheduler,start better-nginx-worker,health"
	if got := strings.Join(e.sys.calls, ","); got != want {
		t.Fatalf("calls\n%s\nwant\n%s", got, want)
	}
	if link, _ := os.Readlink(filepath.Join(e.m.release("1.0.1"), "backend", ".env")); link != e.m.EnvFile {
		t.Errorf(".env -> %q", link)
	}
	if b, _ := os.ReadFile(filepath.Join(st.Snapshot, "database.sqlite")); string(b) != "original" {
		t.Errorf("snapshot has %q", b)
	}
	if _, err := os.Stat(filepath.Join(e.m.Incoming(), name)); err == nil {
		t.Error("package left in incoming")
	}
	if h := e.m.History(); len(h) != 1 || h[0].To != "1.0.1" {
		t.Errorf("history %+v", h)
	}
	// until the agent has restarted nothing new may start, the restart would cut it off
	if _, err := e.m.Rollback(); err == nil || !strings.Contains(err.Error(), "restarting") {
		t.Errorf("rollback during the restart window: %v", err)
	}
	select {
	case <-restarted:
	case <-time.After(5 * time.Second):
		t.Error("agent not restarted")
	}
	time.Sleep(50 * time.Millisecond)

	// the same version again, and an older one
	name2 := e.offer(t, "1.0.1", release(t, "1.0.1"))
	if _, err := e.m.Start(name2, false); err == nil || !strings.Contains(err.Error(), "already installed") {
		t.Errorf("reinstall: %v", err)
	}
	old := e.offer(t, "0.9.0", release(t, "0.9.0"))
	if _, err := e.m.Start(old, false); err == nil || !strings.Contains(err.Error(), "older") {
		t.Errorf("downgrade: %v", err)
	}

	// manual rollback: old release and the database from before the update
	e.sys.calls = nil
	if _, err := e.m.Rollback(); err != nil {
		t.Fatal(err)
	}
	st = wait(t, e.m)
	b, _ := os.ReadFile(e.m.DBPath)
	if st.Status != "succeeded" || e.m.CurrentVersion() != "1.0.0" || string(b) != "original" {
		t.Fatalf("%+v db=%q", st, b)
	}
	if _, err := e.m.Rollback(); err == nil {
		t.Error("rolled back twice")
	}
}

func TestFailedUpdateRollsBack(t *testing.T) {
	e := setup(t)
	e.sys.healthErr = errors.New("connection refused")
	name := e.offer(t, "1.1.0", release(t, "1.1.0"))
	if _, err := e.m.Start(name, false); err != nil {
		t.Fatal(err)
	}
	st := wait(t, e.m)
	b, _ := os.ReadFile(e.m.DBPath)
	if st.Status != "failed" || e.m.CurrentVersion() != "1.0.0" || string(b) != "original" {
		t.Fatalf("%+v db=%q", st, b)
	}
	// health fails on the way back too in this fake, so it says so
	if st.RolledBack {
		t.Error("claims the old release is healthy")
	}
	if _, err := os.Stat(e.m.release("1.1.0")); err == nil {
		t.Error("failed release left on disk")
	}

	// migrations fail, health is fine: back on 1.0.0 and healthy
	e.sys.healthErr = nil
	e.sys.migErr = errors.New("exit status 1")
	name = e.offer(t, "1.1.0", release(t, "1.1.0"))
	e.m.Start(name, false)
	st = wait(t, e.m)
	b, _ = os.ReadFile(e.m.DBPath)
	if st.Status != "failed" || !st.RolledBack || string(b) != "original" || e.m.CurrentVersion() != "1.0.0" {
		t.Fatalf("%+v db=%q", st, b)
	}
}

func TestCompare(t *testing.T) {
	for _, c := range []struct {
		a, b string
		want int
	}{
		{"1.0.0", "1.0.1", -1}, {"1.10.0", "1.9.9", 1}, {"1.0.0-rc.1", "1.0.0", -1}, {"1.0.0", "1.0.0-dev", 1}, {"2.0.0", "2.0.0", 0},
	} {
		if got := Compare(c.a, c.b); got != c.want {
			t.Errorf("%s vs %s = %d", c.a, c.b, got)
		}
	}
}

// BN_RELEASE_PKG=dist/better-nginx-x-linux-amd64.tar.gz BN_RELEASE_KEY=<pub pem> go test -run RealPackage
// checks a package from scripts/build-release.sh with this code.
func TestRealPackage(t *testing.T) {
	pkg, key := os.Getenv("BN_RELEASE_PKG"), os.Getenv("BN_RELEASE_KEY")
	if pkg == "" {
		t.Skip("BN_RELEASE_PKG not set")
	}
	m := &Manager{InstallDir: t.TempDir(), DataDir: t.TempDir(), PublicKey: key, Fallback: "0.0.0"}
	info, _, err := m.inspectIn(filepath.Dir(pkg), filepath.Base(pkg))
	if err != nil {
		t.Fatal(err)
	}
	t.Logf("%+v", info)
	f, _ := os.Open(pkg)
	defer f.Close()
	dest := filepath.Join(t.TempDir(), "rel")
	if err := Extract(f, info.Version, dest); err != nil {
		t.Fatal(err)
	}
	for _, p := range []string{"release.json", "bin/better-nginx-agent", "bin/frankenphp", "backend/artisan", "backend/public/app/index.html", "backend/VERSION"} {
		if _, err := os.Stat(filepath.Join(dest, p)); err != nil {
			t.Error(err)
		}
	}
}
