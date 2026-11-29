package files

import (
	"io/fs"
	"os"
	"path/filepath"
	"strings"

	"betternginx/agent/internal/ops"
	"betternginx/agent/internal/policy"
)

type TreeEntry struct {
	Path       string `json:"path"`
	IsSymlink  bool   `json:"is_symlink,omitempty"`
	LinkTarget string `json:"link_target,omitempty"`
	Size       int64  `json:"size"`
	Mtime      int64  `json:"mtime"`
	SHA256     string `json:"sha256,omitempty"`
}

// Tree lists regular files (and symlinks to them) under dir, depth limited.
// Discovery uses it to find configs nginx doesn't load (disabled sites).
func Tree(pol *policy.Policy, dir string, maxDepth, maxEntries int) ([]TreeEntry, bool, error) {
	real, err := pol.Check(policy.Read, dir)
	if err != nil {
		return nil, false, ops.Errf("path_denied", "%v", err)
	}
	if maxDepth <= 0 || maxDepth > 8 {
		maxDepth = 4
	}
	if maxEntries <= 0 || maxEntries > 5000 {
		maxEntries = 2000
	}
	out := []TreeEntry{}
	truncated := false
	base := strings.Count(real, "/")
	err = filepath.WalkDir(real, func(path string, d fs.DirEntry, err error) error {
		if err != nil {
			return nil // unreadable subdir, skip it
		}
		if d.IsDir() {
			if strings.Count(path, "/")-base >= maxDepth {
				return filepath.SkipDir
			}
			return nil
		}
		if len(out) >= maxEntries {
			truncated = true
			return filepath.SkipAll
		}
		// report the path the way the caller asked for it, not the resolved one
		shown := filepath.Join(dir, strings.TrimPrefix(path, real))
		e := TreeEntry{Path: shown}
		if d.Type()&os.ModeSymlink != 0 {
			e.IsSymlink = true
			e.LinkTarget, _ = os.Readlink(path)
			if _, err := pol.Check(policy.Read, shown); err != nil {
				return nil // points outside, don't even stat it
			}
		}
		st, err := os.Stat(path)
		if err != nil || !st.Mode().IsRegular() {
			return nil
		}
		e.Size, e.Mtime = st.Size(), st.ModTime().Unix()
		if st.Size() <= maxReadSize {
			if b, err := os.ReadFile(path); err == nil {
				e.SHA256 = Sha256(b)
			}
		}
		out = append(out, e)
		return nil
	})
	return out, truncated, err
}
