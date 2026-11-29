package policy

import (
	"os"
	"path/filepath"
	"testing"
)

func setup(t *testing.T) (*Policy, string, string) {
	t.Helper()
	base := t.TempDir()
	root := filepath.Join(base, "nginx")
	outside := filepath.Join(base, "secret")
	os.MkdirAll(filepath.Join(root, "conf.d"), 0o755)
	os.MkdirAll(outside, 0o755)
	os.WriteFile(filepath.Join(outside, "shadow"), []byte("x"), 0o600)
	p := New()
	p.AddRoots(Read, root)
	p.AddRoots(Write, root)
	return p, root, outside
}

func TestCheckAllowsInsideRoot(t *testing.T) {
	p, root, _ := setup(t)
	if _, err := p.Check(Read, filepath.Join(root, "conf.d", "a.conf")); err != nil {
		t.Fatal(err)
	}
	// not yet existing nested dirs are fine for writes
	if _, err := p.Check(Write, filepath.Join(root, "better-nginx", "sites", "x.conf")); err != nil {
		t.Fatal(err)
	}
}

func TestCheckRejectsTraversalAndRelative(t *testing.T) {
	p, root, _ := setup(t)
	for _, bad := range []string{
		root + "/../secret/shadow",
		"conf.d/a.conf",
		"",
		root + "/conf.d/\x00x",
		"/",
		root + "//conf.d",
	} {
		if _, err := p.Check(Read, bad); err == nil {
			t.Errorf("expected %q to be denied", bad)
		}
	}
}

func TestCheckRejectsSymlinkEscape(t *testing.T) {
	p, root, outside := setup(t)
	// symlinked file pointing out
	os.Symlink(filepath.Join(outside, "shadow"), filepath.Join(root, "evil.conf"))
	if _, err := p.Check(Read, filepath.Join(root, "evil.conf")); err == nil {
		t.Error("symlink to outside file was allowed")
	}
	// symlinked dir pointing out
	os.Symlink(outside, filepath.Join(root, "evildir"))
	if _, err := p.Check(Write, filepath.Join(root, "evildir", "new.conf")); err == nil {
		t.Error("write through symlinked dir was allowed")
	}
	// a symlink that stays inside is fine (sites-enabled -> sites-available)
	os.WriteFile(filepath.Join(root, "conf.d", "real.conf"), []byte("x"), 0o644)
	os.Symlink(filepath.Join(root, "conf.d", "real.conf"), filepath.Join(root, "link.conf"))
	if _, err := p.Check(Read, filepath.Join(root, "link.conf")); err != nil {
		t.Errorf("internal symlink denied: %v", err)
	}
}

func TestDenyList(t *testing.T) {
	p, root, _ := setup(t)
	key := filepath.Join(root, "agent.key")
	p.Deny(key)
	if _, err := p.Check(Read, key); err == nil {
		t.Error("denied path was readable")
	}
}

func TestKindsAreSeparate(t *testing.T) {
	p, root, _ := setup(t)
	if _, err := p.Check(Log, filepath.Join(root, "conf.d", "a.conf")); err == nil {
		t.Error("read root leaked into log kind")
	}
}

func TestSingleFileAllowance(t *testing.T) {
	p, _, outside := setup(t)
	f := filepath.Join(outside, "php-fpm.log")
	os.WriteFile(f, []byte("x"), 0o644)
	p.AddFile(Log, f)
	if _, err := p.Check(Log, f); err != nil {
		t.Fatal(err)
	}
	if _, err := p.Check(Log, filepath.Join(outside, "shadow")); err == nil {
		t.Fatal("sibling of an allowed file is readable")
	}
}
