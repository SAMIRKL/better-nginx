package server

import (
	"bytes"
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"strconv"
	"testing"
	"time"

	"betternginx/agent/internal/audit"
	"betternginx/agent/internal/ops"
)

var testKey = []byte("0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef")

func start(t *testing.T, uids []int) (*http.Client, string) {
	t.Helper()
	dir := t.TempDir()
	sock := filepath.Join(dir, "agent.sock")
	reg := ops.NewRegistry()
	type echoP struct {
		Msg string `json:"msg"`
	}
	reg.Add("echo", 0, func(ctx context.Context, raw json.RawMessage) (any, error) {
		p, err := ops.Decode[echoP](raw)
		if err != nil {
			return nil, err
		}
		return map[string]string{"msg": p.Msg}, nil
	})
	reg.Add("boom", 0, func(ctx context.Context, raw json.RawMessage) (any, error) { panic("kaboom") })
	au, _ := audit.Open(filepath.Join(dir, "audit.log"))
	l, err := Listen(sock, "")
	if err != nil {
		t.Fatal(err)
	}
	st, _ := os.Stat(sock)
	if st.Mode().Perm() != 0o660 {
		t.Fatalf("socket mode %o", st.Mode().Perm())
	}
	ctx, cancel := context.WithCancel(context.Background())
	t.Cleanup(cancel)
	go New(reg, au, testKey, uids).Serve(ctx, l)
	c := &http.Client{Transport: &http.Transport{DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
		return (&net.Dialer{}).DialContext(ctx, "unix", sock)
	}}}
	return c, dir
}

func send(t *testing.T, c *http.Client, body []byte, ts int64, key []byte) (int, map[string]any) {
	t.Helper()
	tss := strconv.FormatInt(ts, 10)
	mac := hmac.New(sha256.New, key)
	mac.Write([]byte(tss + "\n"))
	mac.Write(body)
	req, _ := http.NewRequest("POST", "http://agent/v1/op", bytes.NewReader(body))
	req.Header.Set("X-BN-Timestamp", tss)
	req.Header.Set("X-BN-Signature", hex.EncodeToString(mac.Sum(nil)))
	resp, err := c.Do(req)
	if err != nil {
		t.Fatal(err)
	}
	defer resp.Body.Close()
	var out map[string]any
	json.NewDecoder(resp.Body).Decode(&out)
	return resp.StatusCode, out
}

func body(op, rid string, params string) []byte {
	return []byte(`{"op":"` + op + `","params":` + params + `,"request_id":"` + rid + `","ts":0}`)
}

func errCode(out map[string]any) string {
	e, _ := out["error"].(map[string]any)
	s, _ := e["code"].(string)
	return s
}

func TestHappyPathAndAudit(t *testing.T) {
	c, dir := start(t, []int{os.Getuid()})
	code, out := send(t, c, body("echo", "r1", `{"msg":"hi","password":"x"}`), time.Now().Unix(), testKey)
	// unknown param field must be rejected
	if code != 422 || errCode(out) != "invalid_params" {
		t.Fatalf("unknown field accepted: %d %v", code, out)
	}
	code, out = send(t, c, body("echo", "r2", `{"msg":"hi"}`), time.Now().Unix(), testKey)
	if code != 200 || out["ok"] != true {
		t.Fatalf("got %d %v", code, out)
	}
	log, _ := os.ReadFile(filepath.Join(dir, "audit.log"))
	if !bytes.Contains(log, []byte(`"request_id":"r2"`)) || bytes.Contains(log, []byte(`"password":"x"`)) {
		t.Fatalf("audit log wrong or leaked secret: %s", log)
	}
}

func TestAuthFailures(t *testing.T) {
	c, _ := start(t, []int{os.Getuid()})
	now := time.Now().Unix()

	if code, out := send(t, c, body("echo", "a1", `{}`), now, []byte("wrong-key-wrong-key-wrong-key-wrong-key-wrong-key-wrong-key-xxxx")); code != 401 || errCode(out) != "unauthorized" {
		t.Errorf("bad key: %d %v", code, out)
	}
	if code, _ := send(t, c, body("echo", "a2", `{}`), now-120, testKey); code != 401 {
		t.Errorf("old timestamp accepted: %d", code)
	}
	if code, _ := send(t, c, body("echo", "a3", `{}`), now, testKey); code != 200 {
		t.Errorf("first use failed: %d", code)
	}
	if code, out := send(t, c, body("echo", "a3", `{}`), now, testKey); code != 401 || errCode(out) != "replay" {
		t.Errorf("replay accepted: %d %v", code, out)
	}
	if code, out := send(t, c, body("rm-rf", "a4", `{}`), now, testKey); code != 404 || errCode(out) != "unknown_op" {
		t.Errorf("unknown op: %d %v", code, out)
	}
	if code, _ := send(t, c, []byte(`{"op":"echo","request_id":"a5","extra":1}`), now, testKey); code != 400 {
		t.Errorf("unknown top-level field accepted: %d", code)
	}
	if code, out := send(t, c, body("boom", "a6", `{}`), now, testKey); code != 500 || errCode(out) != "internal" {
		t.Errorf("panic not contained: %d %v", code, out)
	}
	// still alive after the panic
	if code, _ := send(t, c, body("echo", "a7", `{}`), now, testKey); code != 200 {
		t.Errorf("server died after panic: %d", code)
	}
}

func TestPeerUIDDenied(t *testing.T) {
	c, _ := start(t, []int{424242})
	code, out := send(t, c, body("echo", "p1", `{}`), time.Now().Unix(), testKey)
	if code != 403 || errCode(out) != "peer_denied" {
		t.Fatalf("got %d %v", code, out)
	}
}
