package app

import (
	"os"
	"path/filepath"
	"testing"

	"betternginx/agent/internal/config"
)

func TestPanelSnapshotOnlyTakesRealSqliteFilesFromTheExportDir(t *testing.T) {
	dir := t.TempDir()
	a := &App{Cfg: config.Config{PanelExportDir: dir}}
	db := append([]byte("SQLite format 3\x00"), make([]byte, 100)...)
	os.WriteFile(filepath.Join(dir, "panel-ok.sqlite"), db, 0o600)
	os.WriteFile(filepath.Join(dir, "panel-text.sqlite"), []byte("hello, not a database at all"), 0o600)
	secret := filepath.Join(t.TempDir(), "shadow")
	os.WriteFile(secret, db, 0o600)
	os.Symlink(secret, filepath.Join(dir, "panel-link.sqlite"))

	if p, err := a.panelSnapshotPath("panel-ok.sqlite"); err != nil || p != filepath.Join(dir, "panel-ok.sqlite") {
		t.Fatalf("good snapshot refused: %v", err)
	}
	for _, name := range []string{"panel-text.sqlite", "panel-link.sqlite", "../panel-ok.sqlite", "/etc/shadow", "panel-missing.sqlite", "other.sqlite"} {
		if _, err := a.panelSnapshotPath(name); err == nil {
			t.Errorf("%s should be refused", name)
		}
	}
}
