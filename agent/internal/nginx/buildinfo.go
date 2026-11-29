package nginx

import (
	"regexp"
	"strings"
)

type BuildInfo struct {
	Version       string   `json:"version"`
	Edition       string   `json:"edition"` // oss | plus | openresty | angie | tengine
	PlusRelease   string   `json:"plus_release,omitempty"`
	BuiltWith     string   `json:"built_with,omitempty"`
	TLSSNI        bool     `json:"tls_sni"`
	ConfigureArgs []string `json:"configure_args"`
	Prefix        string   `json:"prefix"`
	ConfPath      string   `json:"conf_path"`
	PidPath       string   `json:"pid_path"`
	ErrorLogPath  string   `json:"error_log_path"`
	HTTPLogPath   string   `json:"http_log_path"`
	ModulesPath   string   `json:"modules_path"`
	// --with-xxx flags (static modules / features), --add-module and --add-dynamic-module paths
	With           []string `json:"with"`
	Without        []string `json:"without"`
	AddModules     []string `json:"add_modules"`
	DynamicModules []string `json:"add_dynamic_modules"`
	Raw            string   `json:"raw"`
}

var versionRe = regexp.MustCompile(`(?m)^(?:nginx|openresty|Tengine|Angie) version: (\S+?)/(\S+)(?: \(([^)]*)\))?`)

// ParseBuildInfo parses `nginx -V` output (which nginx prints to stderr).
func ParseBuildInfo(raw string) BuildInfo {
	bi := BuildInfo{Raw: raw, Edition: "oss"}
	if m := versionRe.FindStringSubmatch(raw); m != nil {
		name := strings.ToLower(m[1])
		bi.Version = m[2]
		switch {
		case strings.Contains(name, "openresty"):
			bi.Edition = "openresty"
		case strings.Contains(name, "tengine"):
			bi.Edition = "tengine"
		case strings.Contains(name, "angie"):
			bi.Edition = "angie"
		}
		// "nginx version: nginx/1.25.3 (nginx-plus-r31)"
		if strings.HasPrefix(m[3], "nginx-plus") {
			bi.Edition = "plus"
			bi.PlusRelease = m[3]
		}
	}
	for _, line := range strings.Split(raw, "\n") {
		line = strings.TrimSpace(line)
		switch {
		case strings.HasPrefix(line, "built with "):
			bi.BuiltWith = strings.TrimPrefix(line, "built with ")
		case strings.HasPrefix(line, "TLS SNI support enabled"):
			bi.TLSSNI = true
		case strings.HasPrefix(line, "configure arguments:"):
			bi.ConfigureArgs = splitArgs(strings.TrimSpace(strings.TrimPrefix(line, "configure arguments:")))
		}
	}
	for _, a := range bi.ConfigureArgs {
		k, v, hasValue := strings.Cut(a, "=")
		switch {
		case k == "--prefix":
			bi.Prefix = v
		case k == "--conf-path":
			bi.ConfPath = v
		case k == "--pid-path":
			bi.PidPath = v
		case k == "--error-log-path":
			bi.ErrorLogPath = v
		case k == "--http-log-path":
			bi.HTTPLogPath = v
		case k == "--modules-path":
			bi.ModulesPath = v
		case k == "--add-module":
			bi.AddModules = append(bi.AddModules, v)
		case k == "--add-dynamic-module":
			bi.DynamicModules = append(bi.DynamicModules, v)
		case strings.HasPrefix(k, "--with-") && !hasValue:
			bi.With = append(bi.With, strings.TrimPrefix(k, "--with-"))
		case strings.HasPrefix(k, "--without-") && !hasValue:
			bi.Without = append(bi.Without, strings.TrimPrefix(k, "--without-"))
		}
	}
	// compiled defaults when configure didn't say
	if bi.Prefix == "" {
		bi.Prefix = "/usr/local/nginx"
	}
	if bi.ConfPath == "" {
		bi.ConfPath = "conf/nginx.conf"
	}
	if !strings.HasPrefix(bi.ConfPath, "/") {
		bi.ConfPath = strings.TrimSuffix(bi.Prefix, "/") + "/" + bi.ConfPath
	}
	return bi
}

// splitArgs splits configure arguments, respecting single quotes like
// --with-cc-opt='-g -O2 -fstack-protector'
func splitArgs(s string) []string {
	var out []string
	var cur strings.Builder
	quote := byte(0)
	for i := 0; i < len(s); i++ {
		c := s[i]
		switch {
		case quote != 0:
			if c == quote {
				quote = 0
			} else {
				cur.WriteByte(c)
			}
		case c == '\'' || c == '"':
			quote = c
		case c == ' ' || c == '\t':
			if cur.Len() > 0 {
				out = append(out, cur.String())
				cur.Reset()
			}
		default:
			cur.WriteByte(c)
		}
	}
	if cur.Len() > 0 {
		out = append(out, cur.String())
	}
	return out
}
