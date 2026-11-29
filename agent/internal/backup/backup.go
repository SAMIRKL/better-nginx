// Package backup makes encrypted tar.gz archives of the config we manage and
// restores nginx/php configuration from them through the normal deploy pipeline.
package backup

import (
	"archive/tar"
	"compress/gzip"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"time"

	"betternginx/agent/internal/files"
	"betternginx/agent/internal/ops"
)

var IDRe = regexp.MustCompile(`^bn-\d{8}-\d{6}-[a-z0-9]{6}$`)

const maxEntryBytes = 64 << 20

// Source = one component in the archive, stored under <name>/<absolute path>
type Source struct {
	Name  string   `json:"name"` // nginx | php | certs | panel
	Paths []string `json:"paths"`
}

type Manifest struct {
	ID         string    `json:"id"`
	CreatedAt  time.Time `json:"created_at"`
	Hostname   string    `json:"hostname"`
	Components []string  `json:"components"`
	Files      []Item    `json:"files"`
	Note       string    `json:"note,omitempty"`
}

type Item struct {
	Component string `json:"component"`
	Path      string `json:"path"`
	Size      int64  `json:"size"`
	Mode      string `json:"mode"`
	SHA256    string `json:"sha256"`
}

type Info struct {
	ID        string    `json:"id"`
	Path      string    `json:"path"`
	Size      int64     `json:"size"`
	SHA256    string    `json:"sha256"`
	CreatedAt time.Time `json:"created_at"`
	Manifest  *Manifest `json:"manifest,omitempty"`
}

type Manager struct {
	Dir     string // <data_dir>/backups
	KeyFile string
}

func (m *Manager) key() ([]byte, error) {
	k, err := LoadKey(m.KeyFile)
	if err != nil {
		return nil, ops.Errf("backup_key", "backup key not usable: %v", err)
	}
	return k, nil
}

func (m *Manager) pathFor(id string) (string, error) {
	if !IDRe.MatchString(id) {
		return "", ops.Errf("invalid_params", "bad backup id")
	}
	return filepath.Join(m.Dir, id+".bnbk"), nil
}

func newID() string {
	b := make([]byte, 3)
	f, _ := os.Open("/dev/urandom")
	if f != nil {
		f.Read(b)
		f.Close()
	}
	return "bn-" + time.Now().UTC().Format("20060102-150405") + "-" + hex.EncodeToString(b)
}

// Create writes the archive. Paths that don't exist are skipped (a box without php
// is fine), anything unreadable fails the whole backup - a silent partial backup is worse.
func (m *Manager) Create(ctx context.Context, sources []Source, note string) (Info, error) {
	key, err := m.key()
	if err != nil {
		return Info{}, err
	}
	if err := os.MkdirAll(m.Dir, 0o700); err != nil {
		return Info{}, err
	}
	id := newID()
	final, _ := m.pathFor(id)
	tmp := final + ".partial"
	out, err := os.OpenFile(tmp, os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0o600)
	if err != nil {
		return Info{}, err
	}
	ok := false
	defer func() {
		out.Close()
		if !ok {
			os.Remove(tmp)
		}
	}()

	hasher := sha256.New()
	enc, err := NewEncWriter(io.MultiWriter(out, hasher), key)
	if err != nil {
		return Info{}, err
	}
	gz := gzip.NewWriter(enc)
	tw := tar.NewWriter(gz)

	host, _ := os.Hostname()
	man := Manifest{ID: id, CreatedAt: time.Now().UTC(), Hostname: host, Note: note, Files: []Item{}}

	for _, src := range sources {
		man.Components = append(man.Components, src.Name)
		for _, root := range src.Paths {
			if err := ctx.Err(); err != nil {
				return Info{}, err
			}
			err := filepath.WalkDir(root, func(path string, d fs.DirEntry, err error) error {
				if err != nil {
					if os.IsNotExist(err) && path == root {
						return filepath.SkipDir
					}
					return err
				}
				info, err := d.Info()
				if err != nil {
					return err
				}
				name := src.Name + path
				switch {
				case d.IsDir():
					return tw.WriteHeader(&tar.Header{Typeflag: tar.TypeDir, Name: name + "/", Mode: int64(info.Mode().Perm()), ModTime: info.ModTime()})
				case info.Mode()&os.ModeSymlink != 0:
					// sites-enabled is mostly symlinks, keep them as symlinks
					target, err := os.Readlink(path)
					if err != nil {
						return err
					}
					return tw.WriteHeader(&tar.Header{Typeflag: tar.TypeSymlink, Name: name, Linkname: target, ModTime: info.ModTime()})
				case info.Mode().IsRegular():
					if info.Size() > maxEntryBytes {
						return fmt.Errorf("%s is larger than %d MB, not backing it up", path, maxEntryBytes>>20)
					}
					f, err := os.Open(path)
					if err != nil {
						return err
					}
					defer f.Close()
					h := sha256.New()
					if err := tw.WriteHeader(&tar.Header{Typeflag: tar.TypeReg, Name: name, Size: info.Size(), Mode: int64(info.Mode().Perm()), ModTime: info.ModTime()}); err != nil {
						return err
					}
					if _, err := io.Copy(io.MultiWriter(tw, h), f); err != nil {
						return err
					}
					man.Files = append(man.Files, Item{Component: src.Name, Path: path, Size: info.Size(), Mode: fmt.Sprintf("%04o", info.Mode().Perm()), SHA256: hex.EncodeToString(h.Sum(nil))})
				}
				// sockets, fifos etc are skipped
				return nil
			})
			if err != nil {
				return Info{}, ops.Errf("backup_failed", "%v", err)
			}
		}
	}

	mb, _ := json.MarshalIndent(man, "", "  ")
	if err := tw.WriteHeader(&tar.Header{Typeflag: tar.TypeReg, Name: "manifest.json", Size: int64(len(mb)), Mode: 0o600, ModTime: man.CreatedAt}); err != nil {
		return Info{}, err
	}
	tw.Write(mb)
	for _, c := range []io.Closer{tw, gz, enc} {
		if err := c.Close(); err != nil {
			return Info{}, ops.Errf("backup_failed", "%v", err)
		}
	}
	if err := out.Sync(); err != nil {
		return Info{}, err
	}
	out.Close()
	if err := os.Rename(tmp, final); err != nil {
		return Info{}, err
	}
	ok = true
	st, _ := os.Stat(final)
	return Info{ID: id, Path: final, Size: st.Size(), SHA256: hex.EncodeToString(hasher.Sum(nil)), CreatedAt: man.CreatedAt, Manifest: &man}, nil
}

func (m *Manager) List() ([]Info, error) {
	ents, err := os.ReadDir(m.Dir)
	if os.IsNotExist(err) {
		return []Info{}, nil
	}
	if err != nil {
		return nil, err
	}
	out := []Info{}
	for _, e := range ents {
		id := strings.TrimSuffix(e.Name(), ".bnbk")
		if !strings.HasSuffix(e.Name(), ".bnbk") || !IDRe.MatchString(id) {
			continue
		}
		info, err := e.Info()
		if err != nil {
			continue
		}
		out = append(out, Info{ID: id, Path: filepath.Join(m.Dir, e.Name()), Size: info.Size(), CreatedAt: info.ModTime().UTC()})
	}
	sort.Slice(out, func(i, j int) bool { return out[i].ID > out[j].ID })
	return out, nil
}

func (m *Manager) Delete(id string) error {
	p, err := m.pathFor(id)
	if err != nil {
		return err
	}
	if err := os.Remove(p); err != nil && !os.IsNotExist(err) {
		return err
	}
	return nil
}

func (m *Manager) Path(id string) (string, error) {
	p, err := m.pathFor(id)
	if err != nil {
		return "", err
	}
	if _, err := os.Stat(p); err != nil {
		return "", ops.Errf("not_found", "backup %s not found", id)
	}
	return p, nil
}

// Entry is one regular file / symlink inside an archive
type Entry struct {
	Component string
	Path      string
	Mode      os.FileMode
	Content   []byte
	Symlink   string
}

// Read decrypts and walks the archive, verifying the manifest hashes.
func (m *Manager) Read(id string, components map[string]bool) (*Manifest, []Entry, error) {
	key, err := m.key()
	if err != nil {
		return nil, nil, err
	}
	p, err := m.Path(id)
	if err != nil {
		return nil, nil, err
	}
	f, err := os.Open(p)
	if err != nil {
		return nil, nil, err
	}
	defer f.Close()
	return ReadArchive(f, key, components)
}

func ReadArchive(r io.Reader, key []byte, components map[string]bool) (*Manifest, []Entry, error) {
	dec, err := NewDecReader(r, key)
	if err != nil {
		return nil, nil, ops.Errf("backup_corrupt", "%v", err)
	}
	gz, err := gzip.NewReader(dec)
	if err != nil {
		return nil, nil, ops.Errf("backup_corrupt", "%v", err)
	}
	tr := tar.NewReader(gz)
	var man *Manifest
	var entries []Entry
	for {
		h, err := tr.Next()
		if err == io.EOF {
			break
		}
		if err != nil {
			return nil, nil, ops.Errf("backup_corrupt", "%v", err)
		}
		if h.Name == "manifest.json" {
			b, _ := io.ReadAll(io.LimitReader(tr, 16<<20))
			man = &Manifest{}
			if err := json.Unmarshal(b, man); err != nil {
				return nil, nil, ops.Errf("backup_corrupt", "bad manifest: %v", err)
			}
			continue
		}
		comp, path, ok := strings.Cut(h.Name, "/")
		if !ok || path == "" {
			continue
		}
		path = "/" + path
		if filepath.Clean(path) != strings.TrimSuffix(path, "/") && filepath.Clean(path) != path {
			return nil, nil, ops.Errf("backup_corrupt", "unsafe path %q in archive", h.Name)
		}
		if components != nil && !components[comp] {
			continue
		}
		switch h.Typeflag {
		case tar.TypeReg:
			b, err := io.ReadAll(io.LimitReader(tr, maxEntryBytes+1))
			if err != nil || len(b) > maxEntryBytes {
				return nil, nil, ops.Errf("backup_corrupt", "could not read %s", path)
			}
			entries = append(entries, Entry{Component: comp, Path: path, Mode: os.FileMode(h.Mode).Perm(), Content: b})
		case tar.TypeSymlink:
			entries = append(entries, Entry{Component: comp, Path: path, Symlink: h.Linkname})
		}
	}
	if man == nil {
		return nil, nil, ops.Errf("backup_corrupt", "archive has no manifest")
	}
	want := map[string]string{}
	for _, it := range man.Files {
		want[it.Component+it.Path] = it.SHA256
	}
	for _, e := range entries {
		if e.Symlink != "" {
			continue
		}
		if files.Sha256(e.Content) != want[e.Component+e.Path] {
			return nil, nil, ops.Errf("backup_corrupt", "%s does not match the manifest checksum", e.Path)
		}
	}
	return man, entries, nil
}
