// Package config loads the agent policy file (/etc/better-nginx/agent.json).
//
// The policy is the security boundary of the whole product: it decides which
// paths the panel can read/write and which services it can touch. It must be
// owned by root and not writable by anyone else, otherwise we refuse to start.
package config

import (
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"syscall"
)

type NginxConfig struct {
	// all optional, empty = autodetect
	Binary string `json:"binary"`
	Conf   string `json:"conf"`
	Prefix string `json:"prefix"`
	Unit   string `json:"unit"`
}

type Config struct {
	Socket      string   `json:"socket"`
	SocketGroup string   `json:"socket_group"`
	KeyFile     string   `json:"key_file"`
	BackupKey   string   `json:"backup_key_file"`
	AllowedUIDs []int    `json:"allowed_uids"`
	AllowedUser []string `json:"allowed_users"`
	AuditLog    string   `json:"audit_log"`
	DataDir     string   `json:"data_dir"`
	// where the panel drops its sqlite snapshot for a backup (group writable by the
	// panel user). Empty = <data_dir>/panel-export
	PanelExportDir string `json:"panel_export_dir"`
	AcmeWebroot    string `json:"acme_webroot"`
	// extra CA bundle for the acme client, only used by the test suite (pebble)
	AcmeCABundle string `json:"acme_ca_bundle"`

	Nginx NginxConfig `json:"nginx"`

	ReadRoots  []string `json:"read_roots"`
	WriteRoots []string `json:"write_roots"`
	LogRoots   []string `json:"log_roots"`
	CertRoots  []string `json:"cert_roots"`
	// add nginx conf dir, nginx log dirs and php conf dirs found at startup
	AutoRoots bool `json:"auto_roots"`

	ManagedDirName  string   `json:"managed_dir_name"`
	ServicePatterns []string `json:"service_patterns"`
	StubStatusURL   string   `json:"stub_status_url"`

	PHPExtraBinaries []string `json:"php_extra_binaries"`
	// reserved for the PHP install workflow, which is not built: no operation reads it
	AllowPackageInstall bool `json:"allow_package_install"`

	// auto | systemd | none
	Init string `json:"init"`

	UpdatePublicKey string `json:"update_public_key"`
	InstallDir      string `json:"install_dir"`
	PanelUser       string `json:"panel_user"`
	// KEY=VALUE lines the panel units load (storage, cache and db paths); updates
	// run artisan with the same environment
	RuntimeEnv string `json:"runtime_env"`
	// linked as backend/.env into every release
	PanelEnv       string `json:"panel_env"`
	PanelHealthURL string `json:"panel_health_url"`

	// skip the root-owner check on the policy file; only for the dev sandbox
	Insecure bool `json:"insecure_dev_mode"`
}

func (c Config) PanelExport() string {
	if c.PanelExportDir != "" {
		return c.PanelExportDir
	}
	return filepath.Join(c.DataDir, "panel-export")
}

func Defaults() Config {
	return Config{
		Socket:          "/run/better-nginx/agent.sock",
		SocketGroup:     "betternginx",
		KeyFile:         "/etc/better-nginx/agent.key",
		BackupKey:       "/etc/better-nginx/backup.key",
		AllowedUser:     []string{"betternginx"},
		AuditLog:        "/var/log/better-nginx/agent-audit.log",
		DataDir:         "/var/lib/better-nginx",
		AcmeWebroot:     "/var/lib/better-nginx-acme",
		ReadRoots:       []string{"/etc/nginx", "/etc/php"},
		WriteRoots:      []string{"/etc/nginx"},
		LogRoots:        []string{"/var/log/nginx"},
		CertRoots:       []string{"/etc/letsencrypt", "/etc/ssl", "/etc/pki/tls", "/etc/nginx"},
		AutoRoots:       true,
		ManagedDirName:  "better-nginx",
		ServicePatterns: []string{"nginx", "openresty", "angie", "php*-fpm", "php-fpm*", "php*-php-fpm", "better-nginx-*"},
		StubStatusURL:   "http://127.0.0.1:8089/better-nginx-status",
		Init:            "auto",
		InstallDir:      "/opt/better-nginx",
		PanelUser:       "betternginx",
		UpdatePublicKey: "/etc/better-nginx/release.pub.pem",
		RuntimeEnv:      "/etc/better-nginx/runtime.env",
		PanelEnv:        "/etc/better-nginx/panel.env",
		PanelHealthURL:  "http://127.0.0.1:2089/up",
	}
}

func Load(path string) (Config, error) {
	cfg := Defaults()
	f, err := os.Open(path)
	if err != nil {
		return cfg, err
	}
	defer f.Close()

	dec := json.NewDecoder(f)
	dec.DisallowUnknownFields()
	if err := dec.Decode(&cfg); err != nil {
		return cfg, fmt.Errorf("parse %s: %w", path, err)
	}

	if !cfg.Insecure {
		if err := checkOwnership(path); err != nil {
			return cfg, err
		}
	}

	for _, list := range [][]string{cfg.ReadRoots, cfg.WriteRoots, cfg.LogRoots, cfg.CertRoots} {
		for _, p := range list {
			if !filepath.IsAbs(p) || filepath.Clean(p) == "/" {
				return cfg, fmt.Errorf("policy root %q must be absolute and not /", p)
			}
		}
	}
	return cfg, nil
}

// policy file and key must be root owned and not group/world writable
func checkOwnership(path string) error {
	st, err := os.Stat(path)
	if err != nil {
		return err
	}
	sys, ok := st.Sys().(*syscall.Stat_t)
	if !ok {
		return nil
	}
	if sys.Uid != 0 {
		return fmt.Errorf("%s must be owned by root (uid %d)", path, sys.Uid)
	}
	if st.Mode().Perm()&0o022 != 0 {
		return fmt.Errorf("%s must not be writable by group/others (mode %o)", path, st.Mode().Perm())
	}
	return nil
}
