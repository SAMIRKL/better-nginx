// Package execx is the only place the agent starts processes.
//
// Rules: absolute binary path, binary must be in the allowlist (filled at startup
// from detection), no shell, fixed small environment, timeout, capped output.
package execx

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"sync"
	"syscall"
	"time"
)

var ErrNotAllowed = errors.New("binary not in allowlist")

type Result struct {
	Stdout    string        `json:"stdout"`
	Stderr    string        `json:"stderr"`
	ExitCode  int           `json:"exit_code"`
	Duration  time.Duration `json:"-"`
	DurMS     int64         `json:"duration_ms"`
	Truncated bool          `json:"truncated,omitempty"`
}

func (r Result) OK() bool { return r.ExitCode == 0 }

// Combined is what we show to humans, nginx -t writes everything to stderr anyway
func (r Result) Combined() string {
	if r.Stdout == "" {
		return r.Stderr
	}
	if r.Stderr == "" {
		return r.Stdout
	}
	return r.Stdout + "\n" + r.Stderr
}

type Runner struct {
	mu      sync.RWMutex
	allowed map[string]bool
	// default cap per stream
	MaxOutput int
}

func NewRunner() *Runner {
	return &Runner{allowed: map[string]bool{}, MaxOutput: 1 << 20}
}

// Allow adds a binary. It must be a regular file owned by root and not writable
// by group/others - we will run it as root, so we really don't want to run something
// any user can replace.
func (r *Runner) Allow(bin string) error {
	if !filepath.IsAbs(bin) {
		return fmt.Errorf("%s: not absolute", bin)
	}
	real, err := filepath.EvalSymlinks(bin)
	if err != nil {
		return err
	}
	st, err := os.Stat(real)
	if err != nil {
		return err
	}
	if !st.Mode().IsRegular() || st.Mode().Perm()&0o111 == 0 {
		return fmt.Errorf("%s: not an executable file", bin)
	}
	if st.Mode().Perm()&0o022 != 0 {
		return fmt.Errorf("%s: writable by group/others, refusing", bin)
	}
	if sys, ok := st.Sys().(*syscall.Stat_t); ok && sys.Uid != 0 && os.Geteuid() == 0 {
		return fmt.Errorf("%s: not owned by root, refusing", bin)
	}
	r.mu.Lock()
	r.allowed[bin] = true
	r.allowed[real] = true
	r.mu.Unlock()
	return nil
}

func (r *Runner) IsAllowed(bin string) bool {
	r.mu.RLock()
	defer r.mu.RUnlock()
	return r.allowed[bin]
}

type Opts struct {
	Timeout   time.Duration
	MaxOutput int
	Env       []string
	// run as another user (used for artisan migrate during updates)
	Credential *syscall.Credential
	Dir        string
}

func (r *Runner) Run(ctx context.Context, bin string, args ...string) (Result, error) {
	return r.RunOpts(ctx, Opts{}, bin, args...)
}

func (r *Runner) RunOpts(ctx context.Context, o Opts, bin string, args ...string) (Result, error) {
	if !r.IsAllowed(bin) {
		return Result{}, fmt.Errorf("%w: %s", ErrNotAllowed, bin)
	}
	if o.Timeout == 0 {
		o.Timeout = 30 * time.Second
	}
	max := o.MaxOutput
	if max == 0 {
		max = r.MaxOutput
	}
	ctx, cancel := context.WithTimeout(ctx, o.Timeout)
	defer cancel()

	cmd := exec.CommandContext(ctx, bin, args...)
	cmd.Env = append([]string{
		"PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin",
		"LANG=C",
		"LC_ALL=C",
		// systemctl would try to page / colorize otherwise
		"SYSTEMD_PAGER=",
		"SYSTEMD_COLORS=0",
	}, o.Env...)
	cmd.Dir = o.Dir
	if cmd.Dir == "" {
		cmd.Dir = "/"
	}
	if o.Credential != nil {
		cmd.SysProcAttr = &syscall.SysProcAttr{Credential: o.Credential}
	}
	stdout := &capped{max: max}
	stderr := &capped{max: max}
	cmd.Stdout = stdout
	cmd.Stderr = stderr

	start := time.Now()
	err := cmd.Run()
	res := Result{
		Stdout:    stdout.String(),
		Stderr:    stderr.String(),
		Duration:  time.Since(start),
		Truncated: stdout.truncated || stderr.truncated,
	}
	res.DurMS = res.Duration.Milliseconds()

	if err != nil {
		var exitErr *exec.ExitError
		if errors.As(err, &exitErr) {
			res.ExitCode = exitErr.ExitCode()
			if ctx.Err() == context.DeadlineExceeded {
				return res, fmt.Errorf("%s timed out after %s", filepath.Base(bin), o.Timeout)
			}
			return res, nil
		}
		return res, err
	}
	return res, nil
}

// capped buffer, stops storing after max bytes but keeps draining the pipe
type capped struct {
	buf       bytes.Buffer
	max       int
	truncated bool
}

func (c *capped) Write(p []byte) (int, error) {
	if room := c.max - c.buf.Len(); room > 0 {
		if len(p) > room {
			c.buf.Write(p[:room])
			c.truncated = true
		} else {
			c.buf.Write(p)
		}
	} else if len(p) > 0 {
		c.truncated = true
	}
	return len(p), nil
}

func (c *capped) String() string { return c.buf.String() }
