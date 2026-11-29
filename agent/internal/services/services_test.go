package services

import "testing"

func TestExecStartParsing(t *testing.T) {
	v := "{ path=/usr/sbin/nginx ; argv[]=/usr/sbin/nginx -g daemon on; master_process on; ; ignore_errors=no ; start_time=[n/a] }"
	if ExecPath(v) != "/usr/sbin/nginx" {
		t.Fatal(ExecPath(v))
	}
	argv := ExecArgv("{ path=/opt/nginx/sbin/nginx ; argv[]=/opt/nginx/sbin/nginx -c /opt/nginx/conf/main.conf ; ignore_errors=no }")
	if len(argv) != 3 || argv[2] != "/opt/nginx/conf/main.conf" {
		t.Fatal(argv)
	}
}

func TestPatternsAndKinds(t *testing.T) {
	m := &Manager{Patterns: []string{"nginx", "php*-fpm", "php-fpm*", "better-nginx-*"}}
	for _, ok := range []string{"nginx.service", "php8.3-fpm.service", "php-fpm.service", "better-nginx-worker.service"} {
		if !m.Matches(ok) {
			t.Errorf("%s should match", ok)
		}
	}
	for _, bad := range []string{"sshd.service", "mysql.service", "nginx-debug.service"} {
		if m.Matches(bad) {
			t.Errorf("%s should not match", bad)
		}
	}
	if Kind("php8.1-fpm.service") != "php-fpm" || Kind("nginx.service") != "nginx" {
		t.Fatal("kind")
	}
}

func TestControlRefusesUnknownUnits(t *testing.T) {
	m := &Manager{Patterns: []string{"nginx"}, systemctl: "/bin/true"}
	if _, err := m.Control(nil, "sshd", "stop"); err == nil {
		t.Fatal("sshd allowed")
	}
	if _, err := m.Control(nil, "nginx", "mask"); err == nil {
		t.Fatal("mask allowed")
	}
}
