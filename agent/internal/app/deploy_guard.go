package app

import (
	"path/filepath"
	"strings"

	"betternginx/agent/internal/files"
	"betternginx/agent/internal/ops"
	"betternginx/agent/internal/php"
)

// guardDeploy keeps the two deploy targets apart. Pool dirs are write roots
// (so pools can be managed), but a php-fpm deploy may only touch .conf files
// in the pool dir of the binary it tests, and nginx deploys can't touch pool
// dirs at all. Otherwise "test with php 8.3" could write into 8.1's pools,
// or an nginx change could slip a pool file past php-fpm -t.
func guardDeploy(p files.DeployParams, fpms []php.FPM) error {
	inDirs := func(path string, dirs []string) bool {
		dir := filepath.Dir(filepath.Clean(path))
		for _, d := range dirs {
			if dir == filepath.Clean(d) {
				return true
			}
			if real, err := filepath.EvalSymlinks(d); err == nil && dir == real {
				return true
			}
		}
		return false
	}
	paths := func(c files.Change) []string {
		if c.RenameTo != "" {
			return []string{c.Path, c.RenameTo}
		}
		return []string{c.Path}
	}

	if p.Target != "php-fpm" {
		var all []string
		for _, f := range fpms {
			all = append(all, f.PoolDirs...)
		}
		for _, c := range p.Changes {
			for _, path := range paths(c) {
				if inDirs(path, all) {
					return ops.Errf("path_denied", "%s is a php-fpm pool file, deploy it with target php-fpm", path)
				}
			}
		}
		return nil
	}

	var fpm *php.FPM
	for i := range fpms {
		if fpms[i].Binary == p.PHPBinary {
			fpm = &fpms[i]
		}
	}
	if fpm == nil {
		return ops.Errf("php_not_found", "%s is not a detected php-fpm binary", p.PHPBinary)
	}
	if p.PHPUnit != "" && p.PHPUnit != fpm.Unit {
		return ops.Errf("invalid_params", "unit %s does not belong to %s", p.PHPUnit, p.PHPBinary)
	}
	for _, c := range p.Changes {
		if c.Action == "symlink" {
			return ops.Errf("invalid_params", "pool changes can't create symlinks")
		}
		for _, path := range paths(c) {
			base := filepath.Base(path)
			// disabled pools keep a suffix so php-fpm's *.conf include skips them
			if !strings.HasSuffix(base, ".conf") && !strings.HasSuffix(base, ".conf.disabled") {
				return ops.Errf("path_denied", "%s: pool files end in .conf", path)
			}
			if !inDirs(path, fpm.PoolDirs) {
				return ops.Errf("path_denied", "%s is not in a pool directory of %s", path, p.PHPBinary)
			}
		}
	}
	return nil
}
