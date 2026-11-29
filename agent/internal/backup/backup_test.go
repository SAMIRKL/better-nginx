package backup

import (
	"bytes"
	"context"
	"crypto/rand"
	"encoding/hex"
	"io"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestCryptRoundTripAndTamper(t *testing.T) {
	key := make([]byte, 32)
	rand.Read(key)
	for _, size := range []int{0, 10, plainSize, plainSize + 1, 3*plainSize + 17} {
		plain := make([]byte, size)
		rand.Read(plain)
		var buf bytes.Buffer
		w, _ := NewEncWriter(&buf, key)
		w.Write(plain)
		w.Close()
		enc := buf.Bytes()

		r, err := NewDecReader(bytes.NewReader(enc), key)
		if err != nil {
			t.Fatal(err)
		}
		got, err := io.ReadAll(r)
		if err != nil || !bytes.Equal(got, plain) {
			t.Fatalf("size %d: roundtrip failed: %v", size, err)
		}

		// flipped byte
		bad := append([]byte(nil), enc...)
		bad[len(bad)-3] ^= 1
		if r, err := NewDecReader(bytes.NewReader(bad), key); err == nil {
			if _, err := io.ReadAll(r); err == nil {
				t.Fatalf("size %d: tampering not detected", size)
			}
		}
		// truncated at a chunk boundary must also fail
		if size > plainSize {
			cut := enc[:len(magic)+8+4+plainSize+16]
			r, err := NewDecReader(bytes.NewReader(cut), key)
			if err == nil {
				if _, err := io.ReadAll(r); err == nil {
					t.Fatalf("size %d: truncation not detected", size)
				}
			}
		}
	}
	// wrong key
	var buf bytes.Buffer
	w, _ := NewEncWriter(&buf, key)
	w.Write([]byte("hello"))
	w.Close()
	other := make([]byte, 32)
	rand.Read(other)
	r, _ := NewDecReader(bytes.NewReader(buf.Bytes()), other)
	if _, err := io.ReadAll(r); err == nil {
		t.Fatal("wrong key decrypted")
	}
}

func TestCreateListRead(t *testing.T) {
	dir := t.TempDir()
	keyFile := filepath.Join(dir, "backup.key")
	k := make([]byte, 32)
	rand.Read(k)
	os.WriteFile(keyFile, []byte(hex.EncodeToString(k)+"\n"), 0o600)

	conf := filepath.Join(dir, "nginx")
	os.MkdirAll(filepath.Join(conf, "sites-available"), 0o755)
	os.MkdirAll(filepath.Join(conf, "sites-enabled"), 0o755)
	os.WriteFile(filepath.Join(conf, "nginx.conf"), []byte("events {}\n"), 0o644)
	os.WriteFile(filepath.Join(conf, "sites-available", "a"), []byte("server {}\n"), 0o644)
	os.Symlink(filepath.Join(conf, "sites-available", "a"), filepath.Join(conf, "sites-enabled", "a"))

	m := &Manager{Dir: filepath.Join(dir, "backups"), KeyFile: keyFile}
	info, err := m.Create(context.Background(), []Source{{Name: "nginx", Paths: []string{conf, filepath.Join(dir, "missing")}}}, "test")
	if err != nil {
		t.Fatal(err)
	}
	if len(info.Manifest.Files) != 2 {
		t.Fatalf("files: %+v", info.Manifest.Files)
	}
	raw, _ := os.ReadFile(info.Path)
	if bytes.Contains(raw, []byte("server {}")) {
		t.Fatal("archive is not encrypted")
	}
	list, _ := m.List()
	if len(list) != 1 || list[0].ID != info.ID {
		t.Fatalf("list: %+v", list)
	}
	man, entries, err := m.Read(info.ID, map[string]bool{"nginx": true})
	if err != nil || man.Note != "test" {
		t.Fatal(err)
	}
	links := 0
	for _, e := range entries {
		if e.Symlink != "" {
			links++
		}
	}
	if len(entries) != 3 || links != 1 {
		t.Fatalf("entries: %+v", entries)
	}
	if _, err := m.Path("../../etc/passwd"); err == nil || !strings.Contains(err.Error(), "invalid_params") {
		t.Fatal("bad id accepted")
	}
	if err := m.Delete(info.ID); err != nil {
		t.Fatal(err)
	}
}
