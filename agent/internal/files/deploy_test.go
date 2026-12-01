package files

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"betternginx/agent/internal/policy"
)

type fakeNginx struct {
	testOK    func() bool
	reloadOK  bool
	reloads   int
	lastFiles map[string]string
}

func newDeployer(t *testing.T, fn *fakeNginx) (*Deployer, string) {
	t.Helper()
	root := t.TempDir()
	pol := policy.New()
	pol.AddRoots(policy.Write, root)
	pol.AddRoots(policy.Read, root)
	d := &Deployer{Policy: pol, LockPath: filepath.Join(t.TempDir(), "deploy.lock"), Hooks: Hooks{
		TestNginx: func(ctx context.Context) (bool, string, error) {
			ok := fn.testOK()
			if ok {
				return true, "syntax is ok", nil
			}
			return false, "nginx: [emerg] unexpected \"}\"", nil
		},
		ReloadNginx: func(ctx context.Context) (bool, string, []string, error) {
			fn.reloads++
			return fn.reloadOK, "reloaded", nil, nil
		},
	}}
	return d, root
}

func ptr(s string) *string { return &s }

func read(t *testing.T, p string) string {
	b, err := os.ReadFile(p)
	if err != nil {
		return "<missing>"
	}
	return string(b)
}

func TestDeploySuccess(t *testing.T) {
	fn := &fakeNginx{testOK: func() bool { return true }, reloadOK: true}
	d, root := newDeployer(t, fn)
	target := filepath.Join(root, "better-nginx", "sites", "a.conf")
	res, err := d.Deploy(context.Background(), DeployParams{Target: "nginx", Reload: true, Changes: []Change{
		{Path: target, Action: "write", Content: "server {}\n", ExpectedSHA256: ptr("")},
	}})
	if err != nil || res.Status != "succeeded" || fn.reloads != 1 {
		t.Fatalf("%v %+v", err, res)
	}
	if read(t, target) != "server {}\n" || res.Files[0].AfterSHA256 != Sha256([]byte("server {}\n")) {
		t.Fatal("content not written")
	}
}

func TestDeployConflictTouchesNothing(t *testing.T) {
	fn := &fakeNginx{testOK: func() bool { return true }, reloadOK: true}
	d, root := newDeployer(t, fn)
	a := filepath.Join(root, "a.conf")
	b := filepath.Join(root, "b.conf")
	os.WriteFile(a, []byte("edited by hand"), 0o644)
	res, err := d.Deploy(context.Background(), DeployParams{Target: "nginx", Reload: true, Changes: []Change{
		{Path: b, Action: "write", Content: "new", ExpectedSHA256: ptr("")},
		{Path: a, Action: "write", Content: "ours", ExpectedSHA256: ptr(Sha256([]byte("what we wrote last time")))},
	}})
	if err != nil || res.Status != "conflict" || len(res.Conflicts) != 1 {
		t.Fatalf("%v %+v", err, res)
	}
	if read(t, a) != "edited by hand" || read(t, b) != "<missing>" || fn.reloads != 0 {
		t.Fatal("conflicting deploy modified files")
	}
}

func TestDeployFailedTestRestores(t *testing.T) {
	fn := &fakeNginx{reloadOK: true}
	d, root := newDeployer(t, fn)
	a := filepath.Join(root, "a.conf")
	os.WriteFile(a, []byte("good"), 0o640)
	newFile := filepath.Join(root, "new.conf")
	// fail while the new content is on disk, pass once restored
	fn.testOK = func() bool { return read(t, a) == "good" }
	res, err := d.Deploy(context.Background(), DeployParams{Target: "nginx", Reload: true, Changes: []Change{
		{Path: a, Action: "write", Content: "broken {"},
		{Path: newFile, Action: "write", Content: "x"},
	}})
	if err != nil || res.Status != "failed_test" || res.RestoreStatus != "restored" || !res.RestoreTest.OK {
		t.Fatalf("%v %+v", err, res)
	}
	if read(t, a) != "good" || read(t, newFile) != "<missing>" || fn.reloads != 0 {
		t.Fatal("not restored")
	}
	st, _ := os.Stat(a)
	if st.Mode().Perm() != 0o640 {
		t.Fatalf("mode not kept: %o", st.Mode().Perm())
	}
}

func TestDeployRestoredButInvalid(t *testing.T) {
	// tree was already broken before us: report it, don't pretend it's fine
	fn := &fakeNginx{testOK: func() bool { return false }, reloadOK: true}
	d, root := newDeployer(t, fn)
	res, _ := d.Deploy(context.Background(), DeployParams{Target: "nginx", Reload: true, Changes: []Change{
		{Path: filepath.Join(root, "x.conf"), Action: "write", Content: "x"},
	}})
	if res.RestoreStatus != "restored_but_invalid" {
		t.Fatalf("%+v", res)
	}
}

func TestDeployFailedReloadRestores(t *testing.T) {
	fn := &fakeNginx{testOK: func() bool { return true }, reloadOK: false}
	d, root := newDeployer(t, fn)
	a := filepath.Join(root, "a.conf")
	os.WriteFile(a, []byte("old"), 0o644)
	res, _ := d.Deploy(context.Background(), DeployParams{Target: "nginx", Reload: true, Changes: []Change{
		{Path: a, Action: "write", Content: "new"},
	}})
	if res.Status != "failed_reload" || res.RestoreStatus != "restored" || read(t, a) != "old" {
		t.Fatalf("%+v %s", res, read(t, a))
	}
	// one failed reload + one reload to get back on the restored config
	if fn.reloads != 2 {
		t.Fatalf("reloads %d", fn.reloads)
	}
}

func TestDeployTestOnlyLeavesDiskAlone(t *testing.T) {
	fn := &fakeNginx{testOK: func() bool { return true }, reloadOK: true}
	d, root := newDeployer(t, fn)
	a := filepath.Join(root, "a.conf")
	os.WriteFile(a, []byte("old"), 0o644)
	res, _ := d.Deploy(context.Background(), DeployParams{Target: "nginx", TestOnly: true, Changes: []Change{
		{Path: a, Action: "write", Content: "new"},
	}})
	if res.Status != "tested" || read(t, a) != "old" || fn.reloads != 0 {
		t.Fatalf("%+v", res)
	}
}

func TestDeployRefusesOutsideRootsAndKeys(t *testing.T) {
	fn := &fakeNginx{testOK: func() bool { return true }, reloadOK: true}
	d, root := newDeployer(t, fn)
	_, err := d.Deploy(context.Background(), DeployParams{Target: "nginx", Changes: []Change{
		{Path: "/etc/passwd", Action: "write", Content: "x"},
	}})
	if err == nil || !strings.Contains(err.Error(), "path_denied") {
		t.Fatalf("outside root: %v", err)
	}
	_, err = d.Deploy(context.Background(), DeployParams{Target: "nginx", Changes: []Change{
		{Path: filepath.Join(root, "k.pem"), Action: "write", Content: "-----BEGIN PRIVATE KEY-----\nabc\n"},
	}})
	if err == nil || !strings.Contains(err.Error(), "private_key") {
		t.Fatalf("private key: %v", err)
	}
	_, err = d.Deploy(context.Background(), DeployParams{Target: "nginx", Changes: []Change{
		{Path: filepath.Join(root, "a.conf"), Action: "write", Content: "x", Mode: "0666"},
	}})
	if err == nil {
		t.Fatal("world writable mode accepted")
	}
	_, err = d.Deploy(context.Background(), DeployParams{Target: "nginx", Changes: []Change{
		{Path: filepath.Join(root, "l.conf"), Action: "symlink", LinkTarget: "/etc/shadow"},
	}})
	if err == nil {
		t.Fatal("symlink to outside accepted")
	}
}

func TestDeployRenameAndSymlink(t *testing.T) {
	fn := &fakeNginx{testOK: func() bool { return true }, reloadOK: true}
	d, root := newDeployer(t, fn)
	avail := filepath.Join(root, "sites-available", "a")
	enabled := filepath.Join(root, "sites-enabled", "a")
	os.MkdirAll(filepath.Dir(avail), 0o755)
	os.WriteFile(avail, []byte("server{}"), 0o644)
	res, err := d.Deploy(context.Background(), DeployParams{Target: "nginx", Reload: true, Changes: []Change{
		{Path: enabled, Action: "symlink", LinkTarget: avail},
	}})
	if err != nil || res.Status != "succeeded" {
		t.Fatalf("%v %+v", err, res)
	}
	if l, _ := os.Readlink(enabled); l != avail {
		t.Fatal("symlink not created")
	}
	res, err = d.Deploy(context.Background(), DeployParams{Target: "nginx", Reload: true, Changes: []Change{
		{Path: enabled, Action: "rename", RenameTo: enabled + ".disabled"},
	}})
	if err != nil || res.Status != "succeeded" {
		t.Fatalf("%v %+v", err, res)
	}
	if _, err := os.Lstat(enabled); err == nil {
		t.Fatal("rename left the old path")
	}
}

func TestDeployWritesThroughSymlink(t *testing.T) {
	fn := &fakeNginx{testOK: func() bool { return true }, reloadOK: true}
	d, root := newDeployer(t, fn)
	avail := filepath.Join(root, "sites-available")
	enabled := filepath.Join(root, "sites-enabled")
	os.MkdirAll(avail, 0o755)
	os.MkdirAll(enabled, 0o755)
	os.WriteFile(filepath.Join(avail, "blog"), []byte("old"), 0o644)
	link := filepath.Join(enabled, "blog")
	os.Symlink("../sites-available/blog", link)

	res, err := d.Deploy(context.Background(), DeployParams{Target: "nginx", Reload: true, Changes: []Change{
		{Path: link, Action: "write", Content: "new", ExpectedSHA256: ptr(Sha256([]byte("old")))},
	}})
	if err != nil || res.Status != "succeeded" {
		t.Fatalf("%v %+v", err, res)
	}
	if fi, _ := os.Lstat(link); fi.Mode()&os.ModeSymlink == 0 {
		t.Fatal("symlink was replaced by a regular file")
	}
	if read(t, filepath.Join(avail, "blog")) != "new" {
		t.Fatal("link destination not updated")
	}

	// a failed test puts the destination back and keeps the link
	fn.testOK = func() bool { return read(t, filepath.Join(avail, "blog")) != "broken" }
	res, _ = d.Deploy(context.Background(), DeployParams{Target: "nginx", Reload: true, Changes: []Change{
		{Path: link, Action: "write", Content: "broken"},
	}})
	if res.Status != "failed_test" || read(t, filepath.Join(avail, "blog")) != "new" {
		t.Fatalf("not restored: %+v", res)
	}
	if fi, _ := os.Lstat(link); fi.Mode()&os.ModeSymlink == 0 {
		t.Fatal("symlink lost on restore")
	}
}

func TestDeployRefusesSymlinkOutOfRoots(t *testing.T) {
	fn := &fakeNginx{testOK: func() bool { return true }, reloadOK: true}
	d, root := newDeployer(t, fn)
	outside := filepath.Join(t.TempDir(), "secret.conf")
	os.WriteFile(outside, []byte("x"), 0o644)
	link := filepath.Join(root, "evil.conf")
	os.Symlink(outside, link)
	_, err := d.Deploy(context.Background(), DeployParams{Target: "nginx", Changes: []Change{
		{Path: link, Action: "write", Content: "pwned"},
	}})
	if err == nil || read(t, outside) != "x" {
		t.Fatalf("wrote through a symlink leaving the roots: %v", err)
	}
}
