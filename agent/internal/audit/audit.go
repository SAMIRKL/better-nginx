// Package audit writes one json line per agent request.
package audit

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"
)

type Entry struct {
	Time      string         `json:"time"`
	RequestID string         `json:"request_id,omitempty"`
	PeerUID   int            `json:"peer_uid"`
	PeerPID   int            `json:"peer_pid"`
	Op        string         `json:"op"`
	Params    map[string]any `json:"params,omitempty"`
	OK        bool           `json:"ok"`
	Error     string         `json:"error,omitempty"`
	DurMS     int64          `json:"duration_ms"`
}

type Logger struct {
	mu sync.Mutex
	f  *os.File
}

func Open(path string) (*Logger, error) {
	if path == "" {
		return &Logger{}, nil
	}
	if err := os.MkdirAll(filepath.Dir(path), 0o750); err != nil {
		return nil, err
	}
	f, err := os.OpenFile(path, os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0o640)
	if err != nil {
		return nil, err
	}
	return &Logger{f: f}, nil
}

func (l *Logger) Write(e Entry) {
	if l == nil || l.f == nil {
		return
	}
	e.Time = time.Now().UTC().Format(time.RFC3339Nano)
	b, err := json.Marshal(e)
	if err != nil {
		return
	}
	l.mu.Lock()
	defer l.mu.Unlock()
	l.f.Write(append(b, '\n'))
}

// keys whose values must never be written as-is (file content, keys, tokens)
var sensitive = map[string]bool{
	"content": true, "cert_pem": true, "key_pem": true, "chain_pem": true, "api_token": true,
	"credentials": true, "password": true, "dns": true,
	// cert.import uses these names
	"private_key": true, "certificate": true, "chain": true,
}

// Sanitize turns params into something safe to log: sensitive strings become
// "sha256:<hash> len:<n>" so we can still correlate without storing the data.
func Sanitize(raw json.RawMessage) map[string]any {
	var m map[string]any
	if len(raw) == 0 || json.Unmarshal(raw, &m) != nil {
		return nil
	}
	return scrub(m).(map[string]any)
}

func scrub(v any) any {
	switch t := v.(type) {
	case map[string]any:
		out := make(map[string]any, len(t))
		for k, val := range t {
			if sensitive[k] {
				out[k] = fingerprint(val)
			} else {
				out[k] = scrub(val)
			}
		}
		return out
	case []any:
		out := make([]any, len(t))
		for i, val := range t {
			out[i] = scrub(val)
		}
		return out
	case string:
		// whatever the field is called, a key never goes into the log
		if strings.Contains(t, "PRIVATE KEY") {
			return fingerprint(t)
		}
		return v
	default:
		return v
	}
}

func fingerprint(v any) string {
	b, _ := json.Marshal(v)
	sum := sha256.Sum256(b)
	return "sha256:" + hex.EncodeToString(sum[:8]) + " len:" + itoa(len(b))
}

func itoa(n int) string {
	b, _ := json.Marshal(n)
	return string(b)
}
