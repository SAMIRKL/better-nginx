package update

import (
	"archive/tar"
	"compress/gzip"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path"
	"path/filepath"
	"strings"
)

const (
	maxEntries = 200_000
	maxBytes   = 2 << 30
)

// Manifest is release.json, the first entry of every package.
type Manifest struct {
	Format    string `json:"format"`
	Version   string `json:"version"`
	Arch      string `json:"arch"`
	BuiltAt   string `json:"built_at"`
	Commit    string `json:"commit"`
	Changelog string `json:"changelog"`
}

func prefix(version string) string { return "better-nginx-" + version + "/" }

// ReadManifest reads release.json without unpacking anything else.
func ReadManifest(r io.Reader, version string) (Manifest, error) {
	gz, err := gzip.NewReader(r)
	if err != nil {
		return Manifest{}, fmt.Errorf("package is not gzip: %w", err)
	}
	tr := tar.NewReader(gz)
	for i := 0; i < 5; i++ {
		hdr, err := tr.Next()
		if err != nil {
			break
		}
		if hdr.Name == prefix(version)+"release.json" && hdr.Typeflag == tar.TypeReg && hdr.Size < 1<<20 {
			var m Manifest
			if err := json.NewDecoder(tr).Decode(&m); err != nil {
				return m, fmt.Errorf("release.json: %w", err)
			}
			if m.Format != Format || m.Version != version {
				return m, fmt.Errorf("release.json says %s %s, the signature says %s", m.Format, m.Version, version)
			}
			return m, nil
		}
	}
	return Manifest{}, fmt.Errorf("release.json not found at the start of the package")
}

// Extract unpacks into dest (which must not exist). Only regular files and
// directories under better-nginx-<version>/ are accepted: no links, devices or
// paths that climb out. Modes lose setuid/setgid/sticky and group/other write.
func Extract(r io.Reader, version, dest string) error {
	if _, err := os.Lstat(dest); err == nil {
		return fmt.Errorf("%s already exists", dest)
	}
	if err := os.Mkdir(dest, 0o755); err != nil {
		return err
	}
	gz, err := gzip.NewReader(r)
	if err != nil {
		return err
	}
	tr := tar.NewReader(gz)
	pre := prefix(version)
	var entries int
	var total int64
	for {
		hdr, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return fmt.Errorf("reading package: %w", err)
		}
		if entries++; entries > maxEntries {
			return fmt.Errorf("package has more than %d entries", maxEntries)
		}
		name := hdr.Name
		if name == strings.TrimSuffix(pre, "/") || name == pre {
			continue
		}
		if !strings.HasPrefix(name, pre) {
			return fmt.Errorf("entry %q is outside %s", name, pre)
		}
		rel := strings.TrimPrefix(name, pre)
		clean := path.Clean(rel)
		if clean == "." || strings.HasPrefix(clean, "../") || clean == ".." || path.IsAbs(clean) || strings.ContainsRune(clean, 0) {
			return fmt.Errorf("entry %q has an unsafe path", name)
		}
		target := filepath.Join(dest, filepath.FromSlash(clean))
		mode := os.FileMode(hdr.Mode).Perm() &^ 0o022
		switch hdr.Typeflag {
		case tar.TypeDir:
			if err := os.MkdirAll(target, mode|0o700); err != nil {
				return err
			}
		case tar.TypeReg:
			if total += hdr.Size; total > maxBytes {
				return fmt.Errorf("package unpacks to more than %d bytes", int64(maxBytes))
			}
			if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil {
				return err
			}
			// O_EXCL: a duplicate entry can't overwrite a file we already wrote
			f, err := os.OpenFile(target, os.O_WRONLY|os.O_CREATE|os.O_EXCL, mode)
			if err != nil {
				return err
			}
			_, err = io.Copy(f, io.LimitReader(tr, hdr.Size))
			if cerr := f.Close(); err == nil {
				err = cerr
			}
			if err != nil {
				return err
			}
		default:
			return fmt.Errorf("entry %q: only files and directories are allowed (type %c)", name, hdr.Typeflag)
		}
	}
	return nil
}
