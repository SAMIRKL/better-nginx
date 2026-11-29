package nginx

import (
	"bufio"
	"context"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"strconv"
	"strings"
	"time"

	"betternginx/agent/internal/execx"
	"betternginx/agent/internal/ops"
)

type TestResult struct {
	OK     bool   `json:"ok"`
	Output string `json:"output"`
}

func (m *Manager) ready() (Install, error) {
	inst := m.Current()
	if !inst.Found {
		return inst, ops.Errf("nginx_not_found", "nginx was not detected on this server")
	}
	return inst, nil
}

// Test runs nginx -t against the main config nginx actually uses.
func (m *Manager) Test(ctx context.Context) (TestResult, error) {
	inst, err := m.ready()
	if err != nil {
		return TestResult{}, err
	}
	args := append(m.BaseArgs(inst), "-t")
	res, err := m.Runner.Run(ctx, inst.Binary, args...)
	if err != nil {
		return TestResult{}, err
	}
	return TestResult{OK: res.OK(), Output: strings.TrimSpace(res.Combined())}, nil
}

type DumpResult struct {
	ExitCode  int    `json:"exit_code"`
	Config    string `json:"config"`
	Stderr    string `json:"stderr"`
	Truncated bool   `json:"truncated"`
}

// Dump runs nginx -T. Callers MUST look at exit_code, a failed dump is not a discovery.
func (m *Manager) Dump(ctx context.Context) (DumpResult, error) {
	inst, err := m.ready()
	if err != nil {
		return DumpResult{}, err
	}
	args := append(m.BaseArgs(inst), "-T")
	res, err := m.Runner.RunOpts(ctx, execx.Opts{Timeout: 60 * time.Second, MaxOutput: 32 << 20}, inst.Binary, args...)
	if err != nil {
		return DumpResult{}, err
	}
	return DumpResult{ExitCode: res.ExitCode, Config: res.Stdout, Stderr: strings.TrimSpace(res.Stderr), Truncated: res.Truncated}, nil
}

type ControlResult struct {
	OK        bool        `json:"ok"`
	Action    string      `json:"action"`
	Method    string      `json:"method"` // systemd | signal | direct
	Output    string      `json:"output"`
	Test      *TestResult `json:"test,omitempty"`
	Running   bool        `json:"running"`
	PID       int         `json:"pid"`
	Unit      string      `json:"unit,omitempty"`
	UnitState string      `json:"unit_state,omitempty"`
	Warnings  []string    `json:"warnings,omitempty"`
}

func (m *Manager) useSystemd(inst Install) bool {
	return m.Services.Available() && inst.Unit != ""
}

// Control does start/stop/reload/restart. reload/restart/start always run -t first;
// we never hand nginx a config that fails the test.
func (m *Manager) Control(ctx context.Context, action string) (ControlResult, error) {
	inst, err := m.ready()
	if err != nil {
		return ControlResult{}, err
	}
	out := ControlResult{Action: action, Unit: inst.Unit}

	if action != "stop" {
		t, err := m.Test(ctx)
		if err != nil {
			return out, err
		}
		out.Test = &t
		if !t.OK {
			return out, ops.ErrWith("config_test_failed", "nginx -t failed, refusing to "+action, map[string]any{"output": t.Output})
		}
	}

	logBefore := m.errorLogSize(inst)

	var res execx.Result
	if m.useSystemd(inst) {
		out.Method = "systemd"
		res, err = m.Services.Control(ctx, inst.Unit, action)
	} else {
		out.Method = "signal"
		res, err = m.direct(ctx, inst, action)
	}
	out.Output = strings.TrimSpace(res.Combined())
	if err != nil {
		m.fillState(ctx, inst, &out)
		var detail map[string]any = map[string]any{"output": out.Output}
		if oe, ok := err.(*ops.Error); ok {
			oe.Details = detail
			return out, oe
		}
		return out, ops.ErrWith("nginx_action_failed", err.Error(), detail)
	}

	// give nginx a moment to spawn workers / exit, then wait for the error log to
	// go quiet. A failed bind() is retried 5 times 500ms apart by the master, and
	// those lines keep coming (with a stale cached timestamp) after the first one.
	// Judging too early lets them leak into the next operation's window.
	time.Sleep(700 * time.Millisecond)
	m.waitLogQuiet(inst, 900*time.Millisecond, 5*time.Second)
	m.fillState(ctx, inst, &out)

	if emerg := m.newEmergLines(inst, logBefore); len(emerg) > 0 {
		out.Warnings = append(out.Warnings, emerg...)
	}

	switch action {
	case "stop":
		out.OK = !out.Running
	default:
		out.OK = out.Running && (out.UnitState == "" || out.UnitState == "active" || out.UnitState == "reloading")
	}
	// on reload the master keeps the old config when e.g. bind() fails, and still
	// exits 0. If it logged [emerg] the new config is NOT live, so this is a failure.
	if action == "reload" && hasEmerg(out.Warnings) {
		out.OK = false
	}
	if !out.OK {
		return out, ops.ErrWith("verify_failed", fmt.Sprintf("nginx %s did not leave the service in the expected state", action), out)
	}
	return out, nil
}

func (m *Manager) direct(ctx context.Context, inst Install, action string) (execx.Result, error) {
	base := m.BaseArgs(inst)
	switch action {
	case "reload":
		return m.Runner.Run(ctx, inst.Binary, append(base, "-s", "reload")...)
	case "stop":
		return m.Runner.Run(ctx, inst.Binary, append(base, "-s", "quit")...)
	case "start":
		if _, running := MasterRunning(); running {
			return execx.Result{Stdout: "already running"}, nil
		}
		return m.Runner.Run(ctx, inst.Binary, base...)
	case "restart":
		if _, running := MasterRunning(); running {
			if r, err := m.Runner.Run(ctx, inst.Binary, append(base, "-s", "quit")...); err != nil || !r.OK() {
				return r, err
			}
			for i := 0; i < 50; i++ {
				if _, still := MasterRunning(); !still {
					break
				}
				time.Sleep(100 * time.Millisecond)
			}
		}
		return m.Runner.Run(ctx, inst.Binary, base...)
	}
	return execx.Result{}, ops.Errf("invalid_params", "unknown action %q", action)
}

func (m *Manager) fillState(ctx context.Context, inst Install, out *ControlResult) {
	out.PID, out.Running = MasterRunning()
	if m.useSystemd(inst) {
		out.UnitState, _ = m.Services.IsActive(ctx, inst.Unit)
	}
}

type Status struct {
	Install   Install `json:"install"`
	Running   bool    `json:"running"`
	PID       int     `json:"pid"`
	UnitState string  `json:"unit_state,omitempty"`
	Init      string  `json:"init"`
}

func (m *Manager) Status(ctx context.Context) Status {
	inst := m.Current()
	st := Status{Install: inst, Init: m.Services.Init()}
	st.PID, st.Running = MasterRunning()
	if m.useSystemd(inst) {
		st.UnitState, _ = m.Services.IsActive(ctx, inst.Unit)
	}
	return st
}

func (m *Manager) errorLogSize(inst Install) int64 {
	if inst.ErrorLog == "" {
		return -1
	}
	st, err := os.Stat(inst.ErrorLog)
	if err != nil {
		return -1
	}
	return st.Size()
}

// waitLogQuiet blocks until the error log size hasn't changed for `quiet`,
// or `max` passed. No error log -> returns right away.
func (m *Manager) waitLogQuiet(inst Install, quiet, max time.Duration) {
	last := m.errorLogSize(inst)
	if last < 0 {
		return
	}
	deadline := time.Now().Add(max)
	stableSince := time.Now()
	for time.Now().Before(deadline) {
		time.Sleep(150 * time.Millisecond)
		cur := m.errorLogSize(inst)
		if cur != last {
			last = cur
			stableSince = time.Now()
			continue
		}
		if time.Since(stableSince) >= quiet {
			return
		}
	}
}

// newEmergLines reads what got appended to the error log since `before` and
// returns [emerg]/[alert] lines - e.g. a port bind failure after a "successful" reload.
func (m *Manager) newEmergLines(inst Install, before int64) []string {
	if before < 0 {
		return nil
	}
	f, err := os.Open(inst.ErrorLog)
	if err != nil {
		return nil
	}
	defer f.Close()
	st, err := f.Stat()
	if err != nil || st.Size() <= before {
		return nil
	}
	f.Seek(before, io.SeekStart)
	var out []string
	sc := bufio.NewScanner(io.LimitReader(f, 256<<10))
	for sc.Scan() {
		l := sc.Text()
		if strings.Contains(l, "[emerg]") || strings.Contains(l, "[alert]") {
			out = append(out, l)
		}
	}
	return out
}

type StubStatus struct {
	Available bool   `json:"available"`
	Reason    string `json:"reason,omitempty"`
	Active    int64  `json:"active"`
	Accepts   int64  `json:"accepts"`
	Handled   int64  `json:"handled"`
	Requests  int64  `json:"requests"`
	Reading   int64  `json:"reading"`
	Writing   int64  `json:"writing"`
	Waiting   int64  `json:"waiting"`
}

// FetchStubStatus only talks to loopback, the url comes from the policy file.
func FetchStubStatus(ctx context.Context, raw string) StubStatus {
	u, err := url.Parse(raw)
	if err != nil || u.Scheme != "http" || (u.Hostname() != "127.0.0.1" && u.Hostname() != "::1" && u.Hostname() != "localhost") {
		return StubStatus{Reason: "stub_status_url must be a loopback http url"}
	}
	ctx, cancel := context.WithTimeout(ctx, 2*time.Second)
	defer cancel()
	req, _ := http.NewRequestWithContext(ctx, http.MethodGet, raw, nil)
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		return StubStatus{Reason: "stub_status endpoint not reachable (" + err.Error() + ")"}
	}
	defer resp.Body.Close()
	if resp.StatusCode != 200 {
		return StubStatus{Reason: fmt.Sprintf("stub_status endpoint returned HTTP %d", resp.StatusCode)}
	}
	body, _ := io.ReadAll(io.LimitReader(resp.Body, 4096))
	return ParseStubStatus(string(body))
}

// ParseStubStatus parses:
//
//	Active connections: 2
//	server accepts handled requests
//	 10 10 25
//	Reading: 0 Writing: 1 Waiting: 1
func ParseStubStatus(body string) StubStatus {
	s := StubStatus{}
	lines := strings.Split(strings.TrimSpace(body), "\n")
	if len(lines) < 4 || !strings.HasPrefix(lines[0], "Active connections:") {
		return StubStatus{Reason: "unexpected stub_status output"}
	}
	s.Active, _ = strconv.ParseInt(strings.TrimSpace(strings.TrimPrefix(lines[0], "Active connections:")), 10, 64)
	nums := strings.Fields(lines[2])
	if len(nums) >= 3 {
		s.Accepts, _ = strconv.ParseInt(nums[0], 10, 64)
		s.Handled, _ = strconv.ParseInt(nums[1], 10, 64)
		s.Requests, _ = strconv.ParseInt(nums[2], 10, 64)
	}
	f := strings.Fields(lines[3])
	for i := 0; i+1 < len(f); i += 2 {
		v, _ := strconv.ParseInt(f[i+1], 10, 64)
		switch f[i] {
		case "Reading:":
			s.Reading = v
		case "Writing:":
			s.Writing = v
		case "Waiting:":
			s.Waiting = v
		}
	}
	s.Available = true
	return s
}

func hasEmerg(lines []string) bool {
	for _, l := range lines {
		if strings.Contains(l, "[emerg]") {
			return true
		}
	}
	return false
}
