package php

import "testing"

const tt = `[29-Nov-2026 10:00:00] NOTICE: [global]
[29-Nov-2026 10:00:00] NOTICE: 	pid = /run/php/php8.3-fpm.pid
[29-Nov-2026 10:00:00] NOTICE: 	error_log = /var/log/php8.3-fpm.log
[29-Nov-2026 10:00:00] NOTICE: 	syslog.ident = undefined
[29-Nov-2026 10:00:00] NOTICE:  
[29-Nov-2026 10:00:00] NOTICE: [www]
[29-Nov-2026 10:00:00] NOTICE: 	user = www-data
[29-Nov-2026 10:00:00] NOTICE: 	listen = /run/php/php8.3-fpm.sock
[29-Nov-2026 10:00:00] NOTICE: 	pm = dynamic
[29-Nov-2026 10:00:00] NOTICE: 	pm.max_children = 5
[29-Nov-2026 10:00:00] NOTICE: [shop]
[29-Nov-2026 10:00:00] NOTICE: 	listen = 127.0.0.1:9001
[29-Nov-2026 10:00:00] NOTICE: 	php_admin_value[memory_limit] = 256M
[29-Nov-2026 10:00:00] NOTICE: configuration file /etc/php/8.3/fpm/php-fpm.conf test is successful
`

func TestParseTT(t *testing.T) {
	conf, global, pools := ParseTT(tt)
	if conf != "/etc/php/8.3/fpm/php-fpm.conf" {
		t.Fatalf("conf %q", conf)
	}
	if global["pid"] != "/run/php/php8.3-fpm.pid" {
		t.Fatalf("global %v", global)
	}
	if _, ok := global["syslog.ident"]; ok {
		t.Fatal("undefined value kept")
	}
	if len(pools) != 2 || pools[0].Name != "www" || pools[0].Values["pm.max_children"] != "5" {
		t.Fatalf("pools %+v", pools)
	}
	if pools[1].Values["listen"] != "127.0.0.1:9001" || pools[1].Values["php_admin_value[memory_limit]"] != "256M" {
		t.Fatalf("shop %+v", pools[1])
	}
}
