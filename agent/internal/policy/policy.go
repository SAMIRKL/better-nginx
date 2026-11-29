// Package policy does all path checks. Every op that touches the filesystem
// goes through one of the Check* functions here, nothing opens paths directly.
package policy

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"sync"
)

var ErrDenied = errors.New("path not allowed by policy")

type Kind string

const (
	Read  Kind = "read"
	Write Kind = "write"
	Log   Kind = "log"
	Cert  Kind = "cert"
)

type Policy struct {
	mu    sync.RWMutex
	roots map[Kind][]string
	// single files allowed without opening their whole directory (php-fpm log in /var/log)
	files map[Kind]map[string]bool
	// paths nobody gets through file.read, ever (our own key material)
	denied []string
}

func New() *Policy {
	return &Policy{roots: map[Kind][]string{}, files: map[Kind]map[string]bool{}}
}

// AddFile allows exactly one file (not its siblings)
func (p *Policy) AddFile(kind Kind, path string) {
	if path == "" || !filepath.IsAbs(path) || filepath.Clean(path) != path {
		return
	}
	p.mu.Lock()
	defer p.mu.Unlock()
	if p.files[kind] == nil {
		p.files[kind] = map[string]bool{}
	}
	if real, err := filepath.EvalSymlinks(path); err == nil {
		p.files[kind][real] = true
	}
	p.files[kind][path] = true
}

func (p *Policy) Files(kind Kind) []string {
	p.mu.RLock()
	defer p.mu.RUnlock()
	var out []string
	for f := range p.files[kind] {
		out = append(out, f)
	}
	return out
}

func (p *Policy) AddRoots(kind Kind, roots ...string) {
	p.mu.Lock()
	defer p.mu.Unlock()
	for _, r := range roots {
		if r == "" || !filepath.IsAbs(r) {
			continue
		}
		r = filepath.Clean(r)
		if r == "/" {
			continue
		}
		// resolve symlinked roots once so the prefix check below compares real paths
		if real, err := filepath.EvalSymlinks(r); err == nil {
			r = real
		}
		dup := false
		for _, existing := range p.roots[kind] {
			if existing == r {
				dup = true
				break
			}
		}
		if !dup {
			p.roots[kind] = append(p.roots[kind], r)
		}
	}
}

func (p *Policy) Deny(paths ...string) {
	p.mu.Lock()
	defer p.mu.Unlock()
	for _, d := range paths {
		if d != "" {
			p.denied = append(p.denied, filepath.Clean(d))
		}
	}
}

func (p *Policy) Roots(kind Kind) []string {
	p.mu.RLock()
	defer p.mu.RUnlock()
	return append([]string(nil), p.roots[kind]...)
}

// Check validates path for the given kind and returns the cleaned path.
// The parent dir is resolved through symlinks and must stay under a root.
// The final element itself may be a symlink only if it also resolves inside a root.
func (p *Policy) Check(kind Kind, path string) (string, error) {
	if path == "" || strings.ContainsRune(path, 0) || !filepath.IsAbs(path) {
		return "", fmt.Errorf("%w: %q is not an absolute path", ErrDenied, path)
	}
	clean := filepath.Clean(path)
	if clean != path && clean+"/" != path {
		// don't silently "fix" weird paths, a caller sending ../ is a bug or an attack
		return "", fmt.Errorf("%w: %q is not a clean path", ErrDenied, path)
	}

	parent, err := resolveExisting(filepath.Dir(clean))
	if err != nil {
		return "", fmt.Errorf("%w: %v", ErrDenied, err)
	}
	real := filepath.Join(parent, filepath.Base(clean))

	if !p.under(kind, real) {
		return "", fmt.Errorf("%w: %s is outside the %s roots", ErrDenied, clean, kind)
	}

	// if the target is a symlink, its destination must be allowed too
	if fi, err := os.Lstat(real); err == nil && fi.Mode()&os.ModeSymlink != 0 {
		dest, err := filepath.EvalSymlinks(real)
		if err != nil {
			return "", fmt.Errorf("%w: broken symlink %s", ErrDenied, clean)
		}
		if !p.under(kind, dest) {
			return "", fmt.Errorf("%w: %s points outside the %s roots", ErrDenied, clean, kind)
		}
	}

	p.mu.RLock()
	defer p.mu.RUnlock()
	for _, d := range p.denied {
		if real == d || strings.HasPrefix(real, d+"/") {
			return "", fmt.Errorf("%w: %s is protected", ErrDenied, clean)
		}
	}
	return real, nil
}

func (p *Policy) under(kind Kind, real string) bool {
	p.mu.RLock()
	defer p.mu.RUnlock()
	for _, root := range p.roots[kind] {
		if real == root || strings.HasPrefix(real, root+"/") {
			return true
		}
	}
	return p.files[kind][real]
}

// resolveExisting walks up until it finds an existing dir, resolves it, and
// appends the missing tail back. Lets us check paths of files we are about to create
// in dirs we are about to create.
func resolveExisting(dir string) (string, error) {
	var tail []string
	cur := dir
	for {
		real, err := filepath.EvalSymlinks(cur)
		if err == nil {
			for i := len(tail) - 1; i >= 0; i-- {
				real = filepath.Join(real, tail[i])
			}
			return real, nil
		}
		if !os.IsNotExist(err) {
			return "", err
		}
		parent := filepath.Dir(cur)
		if parent == cur {
			return "", err
		}
		tail = append(tail, filepath.Base(cur))
		cur = parent
	}
}
