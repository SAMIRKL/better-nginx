package app

import (
	"testing"

	"betternginx/agent/internal/files"
	"betternginx/agent/internal/php"
)

func TestGuardDeployKeepsTargetsApart(t *testing.T) {
	fpms := []php.FPM{
		{Binary: "/usr/sbin/php-fpm8.3", Unit: "php8.3-fpm.service", PoolDirs: []string{"/etc/php/8.3/fpm/pool.d"}},
		{Binary: "/usr/sbin/php-fpm8.1", Unit: "php8.1-fpm.service", PoolDirs: []string{"/etc/php/8.1/fpm/pool.d"}},
	}
	write := func(path string) []files.Change { return []files.Change{{Path: path, Action: "write"}} }
	cases := []struct {
		name string
		p    files.DeployParams
		ok   bool
	}{
		{"own pool", files.DeployParams{Target: "php-fpm", PHPBinary: "/usr/sbin/php-fpm8.3", PHPUnit: "php8.3-fpm.service", Changes: write("/etc/php/8.3/fpm/pool.d/shop.conf")}, true},
		{"disable by rename", files.DeployParams{Target: "php-fpm", PHPBinary: "/usr/sbin/php-fpm8.3", Changes: []files.Change{{Path: "/etc/php/8.3/fpm/pool.d/shop.conf", Action: "rename", RenameTo: "/etc/php/8.3/fpm/pool.d/shop.conf.disabled"}}}, true},
		{"other version's pool", files.DeployParams{Target: "php-fpm", PHPBinary: "/usr/sbin/php-fpm8.3", Changes: write("/etc/php/8.1/fpm/pool.d/shop.conf")}, false},
		{"php.ini", files.DeployParams{Target: "php-fpm", PHPBinary: "/usr/sbin/php-fpm8.3", Changes: write("/etc/php/8.3/fpm/php.ini")}, false},
		{"not a conf", files.DeployParams{Target: "php-fpm", PHPBinary: "/usr/sbin/php-fpm8.3", Changes: write("/etc/php/8.3/fpm/pool.d/x.sh")}, false},
		{"unknown binary", files.DeployParams{Target: "php-fpm", PHPBinary: "/tmp/php-fpm", Changes: write("/etc/php/8.3/fpm/pool.d/a.conf")}, false},
		{"foreign unit", files.DeployParams{Target: "php-fpm", PHPBinary: "/usr/sbin/php-fpm8.3", PHPUnit: "ssh.service", Changes: write("/etc/php/8.3/fpm/pool.d/a.conf")}, false},
		{"nginx into pool dir", files.DeployParams{Target: "nginx", Changes: write("/etc/php/8.3/fpm/pool.d/a.conf")}, false},
		{"nginx rename into pool dir", files.DeployParams{Target: "nginx", Changes: []files.Change{{Path: "/etc/nginx/a.conf", Action: "rename", RenameTo: "/etc/php/8.3/fpm/pool.d/a.conf"}}}, false},
		{"nginx normal", files.DeployParams{Target: "nginx", Changes: write("/etc/nginx/conf.d/a.conf")}, true},
	}
	for _, c := range cases {
		err := guardDeploy(c.p, fpms)
		if (err == nil) != c.ok {
			t.Errorf("%s: err=%v, want ok=%v", c.name, err, c.ok)
		}
	}
}
