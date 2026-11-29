package nginx

import "testing"

const ubuntuV = `nginx version: nginx/1.24.0 (Ubuntu)
built with OpenSSL 3.0.13 30 Jan 2024
TLS SNI support enabled
configure arguments: --with-cc-opt='-g -O2 -fno-omit-frame-pointer -ffile-prefix-map=/build/nginx=. -flto=auto' --prefix=/usr/share/nginx --conf-path=/etc/nginx/nginx.conf --http-log-path=/var/log/nginx/access.log --error-log-path=stderr --lock-path=/var/lock/nginx.lock --pid-path=/run/nginx.pid --modules-path=/usr/lib/nginx/modules --with-compat --with-debug --with-pcre-jit --with-http_ssl_module --with-http_stub_status_module --with-http_realip_module --with-http_v2_module --with-http_v3_module --add-dynamic-module=/build/nginx/debian/modules/http-geoip2 --with-stream=dynamic`

func TestParseBuildInfo(t *testing.T) {
	bi := ParseBuildInfo(ubuntuV)
	if bi.Version != "1.24.0" || bi.Edition != "oss" || !bi.TLSSNI {
		t.Fatalf("%+v", bi)
	}
	if bi.ConfPath != "/etc/nginx/nginx.conf" || bi.Prefix != "/usr/share/nginx" || bi.ModulesPath != "/usr/lib/nginx/modules" {
		t.Fatalf("paths: %+v", bi)
	}
	has := func(list []string, v string) bool {
		for _, x := range list {
			if x == v {
				return true
			}
		}
		return false
	}
	if !has(bi.With, "http_v2_module") || !has(bi.With, "http_stub_status_module") || has(bi.With, "stream") {
		t.Fatalf("with: %v", bi.With)
	}
	if len(bi.DynamicModules) != 1 || bi.ConfigureArgs[0] != "--with-cc-opt=-g -O2 -fno-omit-frame-pointer -ffile-prefix-map=/build/nginx=. -flto=auto" {
		t.Fatalf("args: %v", bi.ConfigureArgs[:2])
	}
}

func TestParseBuildInfoVariants(t *testing.T) {
	plus := ParseBuildInfo("nginx version: nginx/1.25.3 (nginx-plus-r31)\nconfigure arguments: --prefix=/etc/nginx\n")
	if plus.Edition != "plus" || plus.PlusRelease != "nginx-plus-r31" || plus.ConfPath != "/etc/nginx/conf/nginx.conf" {
		t.Fatalf("%+v", plus)
	}
	or := ParseBuildInfo("nginx version: openresty/1.25.3.1\nconfigure arguments: --prefix=/usr/local/openresty/nginx\n")
	if or.Edition != "openresty" || or.ConfPath != "/usr/local/openresty/nginx/conf/nginx.conf" {
		t.Fatalf("%+v", or)
	}
	src := ParseBuildInfo("nginx version: nginx/1.27.0\n")
	if src.ConfPath != "/usr/local/nginx/conf/nginx.conf" {
		t.Fatalf("%+v", src)
	}
}

func TestParseStubStatus(t *testing.T) {
	s := ParseStubStatus("Active connections: 3 \nserver accepts handled requests\n 16 16 31 \nReading: 0 Writing: 1 Waiting: 2 \n")
	if !s.Available || s.Active != 3 || s.Requests != 31 || s.Waiting != 2 || s.Writing != 1 {
		t.Fatalf("%+v", s)
	}
	if ParseStubStatus("<html>404</html>").Available {
		t.Fatal("garbage parsed as stub status")
	}
}

func TestFlagValue(t *testing.T) {
	if flagValue([]string{"-c", "/x/n.conf", "-g", "daemon on;"}, "-c") != "/x/n.conf" {
		t.Fatal()
	}
	if flagValue([]string{"-p/opt/nginx/"}, "-p") != "/opt/nginx/" {
		t.Fatal()
	}
}
