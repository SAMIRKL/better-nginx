package php

import (
	"context"
	"fmt"
	"strings"
	"syscall"
	"time"

	"betternginx/agent/internal/metrics"
	"betternginx/agent/internal/ops"
)

// Reload gracefully reloads one php-fpm master. Prefers systemd; without it we
// send SIGUSR2 to the master whose config file matches the binary's config.
func (m *Manager) Reload(ctx context.Context, bin, unit string) (bool, string, error) {
	if unit != "" && m.Services.Available() {
		res, err := m.Services.Control(ctx, unit, "reload")
		if err != nil {
			return false, res.Combined(), err
		}
		time.Sleep(500 * time.Millisecond)
		state, _ := m.Services.IsActive(ctx, unit)
		return state == "active", "systemctl reload " + unit + ": " + state, nil
	}
	var conf string
	for _, f := range m.last.FPM {
		if f.Binary == bin {
			conf = f.ConfigFile
		}
	}
	if conf == "" {
		return false, "", ops.Errf("php_not_found", "%s is not a detected php-fpm binary", bin)
	}
	for _, master := range metrics.FPMProcesses() {
		if master.Config == conf {
			if err := syscall.Kill(master.PID, syscall.SIGUSR2); err != nil {
				return false, "", err
			}
			// USR2 re-execs the master, give it a moment then check it's back
			time.Sleep(800 * time.Millisecond)
			for _, again := range metrics.FPMProcesses() {
				if again.Config == conf {
					return true, fmt.Sprintf("sent USR2 to php-fpm master %d (%s)", master.PID, conf), nil
				}
			}
			return false, "php-fpm master did not come back after reload", nil
		}
	}
	return false, "no running php-fpm master uses " + conf + ", nothing to reload", nil
}

// MasterRunning reports if some master runs with the binary's config
func (m *Manager) MasterRunning(bin string) bool {
	for _, f := range m.last.FPM {
		if f.Binary != bin {
			continue
		}
		for _, master := range metrics.FPMProcesses() {
			if strings.TrimSpace(master.Config) == f.ConfigFile {
				return true
			}
		}
	}
	return false
}
