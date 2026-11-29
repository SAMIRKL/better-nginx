// Package files: read/stat/list inside policy roots, and the transactional deploy.
package files

import (
	"bytes"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"io"
	"os"
	"os/user"
	"path/filepath"
	"sort"
	"strconv"
	"syscall"

	"betternginx/agent/internal/ops"
	"betternginx/agent/internal/policy"
)

const maxReadSize = 4 << 20

var privateKeyMarker = []byte("PRIVATE KEY-----")

type FileInfo struct {
	Path       string `json:"path"`
	Exists     bool   `json:"exists"`
	IsDir      bool   `json:"is_dir,omitempty"`
	Size       int64  `json:"size"`
	Mtime      int64  `json:"mtime"`
	Mode       string `json:"mode,omitempty"`
	Owner      string `json:"owner,omitempty"`
	Group      string `json:"group,omitempty"`
	SHA256     string `json:"sha256,omitempty"`
	IsSymlink  bool   `json:"is_symlink,omitempty"`
	LinkTarget string `json:"link_target,omitempty"`
	Content    string `json:"content,omitempty"`
	Error      string `json:"error,omitempty"`
}

func Sha256(b []byte) string {
	s := sha256.Sum256(b)
	return hex.EncodeToString(s[:])
}

func HasPrivateKey(b []byte) bool { return bytes.Contains(b, privateKeyMarker) }

func describe(path string, withContent bool) FileInfo {
	fi := FileInfo{Path: path}
	lst, err := os.Lstat(path)
	if err != nil {
		if !os.IsNotExist(err) {
			fi.Error = err.Error()
		}
		return fi
	}
	if lst.Mode()&os.ModeSymlink != 0 {
		fi.IsSymlink = true
		fi.LinkTarget, _ = os.Readlink(path)
	}
	st, err := os.Stat(path)
	if err != nil {
		fi.Error = err.Error()
		return fi
	}
	fi.Exists = true
	fi.IsDir = st.IsDir()
	fi.Size = st.Size()
	fi.Mtime = st.ModTime().Unix()
	fi.Mode = fmt.Sprintf("%04o", st.Mode().Perm())
	if sys, ok := st.Sys().(*syscall.Stat_t); ok {
		fi.Owner = lookupUser(sys.Uid)
		fi.Group = lookupGroup(sys.Gid)
	}
	if fi.IsDir || !st.Mode().IsRegular() {
		return fi
	}
	if st.Size() > maxReadSize {
		fi.Error = "file too large to hash/read"
		return fi
	}
	b, err := os.ReadFile(path)
	if err != nil {
		fi.Error = err.Error()
		return fi
	}
	fi.SHA256 = Sha256(b)
	if withContent {
		fi.Content = string(b)
	}
	return fi
}

func Read(pol *policy.Policy, path string) (FileInfo, error) {
	real, err := pol.Check(policy.Read, path)
	if err != nil {
		return FileInfo{}, ops.Errf("path_denied", "%v", err)
	}
	fi := describe(real, true)
	fi.Path = path
	if !fi.Exists {
		return fi, ops.Errf("not_found", "%s does not exist", path)
	}
	if fi.IsDir {
		return fi, ops.Errf("is_directory", "%s is a directory", path)
	}
	if fi.Error != "" {
		return fi, ops.Errf("read_failed", "%s", fi.Error)
	}
	if HasPrivateKey([]byte(fi.Content)) {
		// never ever send key material to the panel
		return FileInfo{}, ops.Errf("private_key", "%s contains a private key and can't be read through the panel", path)
	}
	return fi, nil
}

func Stat(pol *policy.Policy, paths []string) ([]FileInfo, error) {
	if len(paths) > 2000 {
		return nil, ops.Errf("invalid_params", "too many paths")
	}
	out := make([]FileInfo, 0, len(paths))
	for _, p := range paths {
		real, err := pol.Check(policy.Read, p)
		if err != nil {
			out = append(out, FileInfo{Path: p, Error: "denied"})
			continue
		}
		fi := describe(real, false)
		fi.Path = p
		out = append(out, fi)
	}
	return out, nil
}

type Entry struct {
	Name      string `json:"name"`
	Path      string `json:"path"`
	IsDir     bool   `json:"is_dir"`
	IsSymlink bool   `json:"is_symlink"`
	Size      int64  `json:"size"`
	Mtime     int64  `json:"mtime"`
}

func List(pol *policy.Policy, kind policy.Kind, dir string) ([]Entry, error) {
	real, err := pol.Check(kind, dir)
	if err != nil {
		return nil, ops.Errf("path_denied", "%v", err)
	}
	ents, err := os.ReadDir(real)
	if err != nil {
		return nil, ops.Errf("read_failed", "%v", err)
	}
	out := []Entry{}
	for _, e := range ents {
		p := filepath.Join(dir, e.Name())
		info, err := os.Stat(filepath.Join(real, e.Name()))
		if err != nil {
			continue
		}
		out = append(out, Entry{
			Name: e.Name(), Path: p, IsDir: info.IsDir(), IsSymlink: e.Type()&os.ModeSymlink != 0,
			Size: info.Size(), Mtime: info.ModTime().Unix(),
		})
	}
	sort.Slice(out, func(i, j int) bool {
		if out[i].IsDir != out[j].IsDir {
			return out[i].IsDir
		}
		return out[i].Name < out[j].Name
	})
	return out, nil
}

// WriteAtomic writes to a temp file in the same dir, fsyncs, then renames over the target.
// Readers (nginx) see either the old or the new file, never half of one.
func WriteAtomic(path string, content []byte, mode os.FileMode, uid, gid int) error {
	dir := filepath.Dir(path)
	if err := os.MkdirAll(dir, 0o755); err != nil {
		return err
	}
	tmp, err := os.CreateTemp(dir, ".bn-tmp-*")
	if err != nil {
		return err
	}
	tmpName := tmp.Name()
	cleanup := func() { os.Remove(tmpName) }
	if _, err := io.Copy(tmp, bytes.NewReader(content)); err != nil {
		tmp.Close()
		cleanup()
		return err
	}
	if err := tmp.Sync(); err != nil {
		tmp.Close()
		cleanup()
		return err
	}
	tmp.Close()
	if err := os.Chmod(tmpName, mode); err != nil {
		cleanup()
		return err
	}
	if uid >= 0 && os.Geteuid() == 0 {
		os.Chown(tmpName, uid, gid)
	}
	if err := os.Rename(tmpName, path); err != nil {
		cleanup()
		return err
	}
	if d, err := os.Open(dir); err == nil {
		d.Sync()
		d.Close()
	}
	return nil
}

func lookupUser(uid uint32) string {
	if u, err := user.LookupId(strconv.Itoa(int(uid))); err == nil {
		return u.Username
	}
	return strconv.Itoa(int(uid))
}

func lookupGroup(gid uint32) string {
	if g, err := user.LookupGroupId(strconv.Itoa(int(gid))); err == nil {
		return g.Name
	}
	return strconv.Itoa(int(gid))
}
