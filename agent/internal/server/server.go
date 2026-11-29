// Package server is the unix socket http server.
//
// Auth is layered: socket file mode (0660 root:<group>), SO_PEERCRED uid check,
// then HMAC over the body with a timestamp + one time request id.
package server

import (
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"net"
	"net/http"
	"os"
	"os/user"
	"path/filepath"
	"strconv"
	"sync"
	"syscall"
	"time"

	"betternginx/agent/internal/audit"
	"betternginx/agent/internal/ops"
)

const (
	maxBody    = 8 << 20
	clockSkew  = 30 * time.Second
	replayKeep = 2 * clockSkew
)

type ctxKey struct{}

type peer struct {
	UID int
	PID int
}

type request struct {
	Op        string          `json:"op"`
	Params    json.RawMessage `json:"params"`
	RequestID string          `json:"request_id"`
	TS        int64           `json:"ts"`
}

type response struct {
	OK    bool       `json:"ok"`
	Data  any        `json:"data,omitempty"`
	Error *ops.Error `json:"error,omitempty"`
}

type Server struct {
	Registry    *ops.Registry
	Audit       *audit.Logger
	Key         []byte
	AllowedUIDs map[int]bool

	mu   sync.Mutex
	seen map[string]time.Time
}

func New(reg *ops.Registry, au *audit.Logger, key []byte, uids []int) *Server {
	allowed := map[int]bool{}
	for _, u := range uids {
		allowed[u] = true
	}
	return &Server{Registry: reg, Audit: au, Key: key, AllowedUIDs: allowed, seen: map[string]time.Time{}}
}

// Listen creates the socket with tight permissions. group may be empty in dev.
func Listen(path, group string) (net.Listener, error) {
	if err := os.MkdirAll(filepath.Dir(path), 0o750); err != nil {
		return nil, err
	}
	// stale socket from a previous run
	if fi, err := os.Lstat(path); err == nil {
		if fi.Mode()&os.ModeSocket == 0 {
			return nil, fmt.Errorf("%s exists and is not a socket, refusing to remove it", path)
		}
		os.Remove(path)
	}
	old := syscall.Umask(0o117)
	l, err := net.Listen("unix", path)
	syscall.Umask(old)
	if err != nil {
		return nil, err
	}
	if err := os.Chmod(path, 0o660); err != nil {
		l.Close()
		return nil, err
	}
	if group != "" {
		g, err := user.LookupGroup(group)
		if err != nil {
			l.Close()
			return nil, fmt.Errorf("socket group %q: %w", group, err)
		}
		gid, _ := strconv.Atoi(g.Gid)
		if err := os.Chown(path, 0, gid); err != nil && os.Geteuid() == 0 {
			l.Close()
			return nil, err
		}
		os.Chown(filepath.Dir(path), 0, gid)
		os.Chmod(filepath.Dir(path), 0o750)
	}
	return l, nil
}

func (s *Server) Serve(ctx context.Context, l net.Listener) error {
	mux := http.NewServeMux()
	mux.HandleFunc("/v1/op", s.handleOp)

	srv := &http.Server{
		Handler:           mux,
		ReadHeaderTimeout: 5 * time.Second,
		// op handlers have their own timeouts, these just stop idle sockets piling up
		IdleTimeout: 60 * time.Second,
		ConnContext: func(ctx context.Context, c net.Conn) context.Context {
			return context.WithValue(ctx, ctxKey{}, peerOf(c))
		},
	}
	go func() {
		<-ctx.Done()
		shutdown, cancel := context.WithTimeout(context.Background(), 10*time.Second)
		defer cancel()
		srv.Shutdown(shutdown)
	}()
	err := srv.Serve(l)
	if errors.Is(err, http.ErrServerClosed) {
		return nil
	}
	return err
}

func peerOf(c net.Conn) peer {
	p := peer{UID: -1, PID: -1}
	uc, ok := c.(*net.UnixConn)
	if !ok {
		return p
	}
	raw, err := uc.SyscallConn()
	if err != nil {
		return p
	}
	raw.Control(func(fd uintptr) {
		cred, err := syscall.GetsockoptUcred(int(fd), syscall.SOL_SOCKET, syscall.SO_PEERCRED)
		if err == nil {
			p.UID = int(cred.Uid)
			p.PID = int(cred.Pid)
		}
	})
	return p
}

func (s *Server) handleOp(w http.ResponseWriter, r *http.Request) {
	start := time.Now()
	pr, _ := r.Context().Value(ctxKey{}).(peer)
	entry := audit.Entry{PeerUID: pr.UID, PeerPID: pr.PID}

	fail := func(status int, e *ops.Error) {
		entry.OK = false
		entry.Error = e.Code + ": " + e.Message
		entry.DurMS = time.Since(start).Milliseconds()
		s.Audit.Write(entry)
		writeJSON(w, status, response{OK: false, Error: e})
	}

	if r.Method != http.MethodPost {
		fail(http.StatusMethodNotAllowed, ops.Errf("method_not_allowed", "use POST"))
		return
	}
	if !s.AllowedUIDs[pr.UID] {
		fail(http.StatusForbidden, ops.Errf("peer_denied", "uid %d is not allowed to use the agent", pr.UID))
		return
	}

	body, err := io.ReadAll(io.LimitReader(r.Body, maxBody+1))
	if err != nil || len(body) > maxBody {
		fail(http.StatusRequestEntityTooLarge, ops.Errf("body_too_large", "request body over %d bytes", maxBody))
		return
	}

	ts, err := strconv.ParseInt(r.Header.Get("X-BN-Timestamp"), 10, 64)
	if err != nil {
		fail(http.StatusUnauthorized, ops.Errf("unauthorized", "missing timestamp"))
		return
	}
	if d := time.Since(time.Unix(ts, 0)); d > clockSkew || d < -clockSkew {
		fail(http.StatusUnauthorized, ops.Errf("unauthorized", "timestamp outside allowed window"))
		return
	}
	if !s.validSignature(r.Header.Get("X-BN-Timestamp"), body, r.Header.Get("X-BN-Signature")) {
		fail(http.StatusUnauthorized, ops.Errf("unauthorized", "bad signature"))
		return
	}

	var req request
	dec := json.NewDecoder(bytesReader(body))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&req); err != nil {
		fail(http.StatusBadRequest, ops.Errf("bad_request", "invalid request json: %v", err))
		return
	}
	entry.Op = req.Op
	entry.RequestID = req.RequestID
	entry.Params = audit.Sanitize(req.Params)

	if req.RequestID == "" || len(req.RequestID) > 64 || !s.markSeen(req.RequestID) {
		fail(http.StatusUnauthorized, ops.Errf("replay", "missing or reused request_id"))
		return
	}

	op, ok := s.Registry.Get(req.Op)
	if !ok {
		fail(http.StatusNotFound, ops.Errf("unknown_op", "operation %q is not supported", req.Op))
		return
	}

	ctx, cancel := context.WithTimeout(r.Context(), op.Timeout)
	defer cancel()

	data, err := safeCall(ctx, op, req.Params)
	if err != nil {
		e := ops.AsError(err)
		status := http.StatusUnprocessableEntity
		if e.Code == "internal" {
			status = http.StatusInternalServerError
		}
		fail(status, e)
		return
	}

	entry.OK = true
	entry.DurMS = time.Since(start).Milliseconds()
	s.Audit.Write(entry)
	writeJSON(w, http.StatusOK, response{OK: true, Data: data})
}

// a panic in one handler must not take the whole agent down
func safeCall(ctx context.Context, op ops.Op, params json.RawMessage) (data any, err error) {
	defer func() {
		if r := recover(); r != nil {
			log.Printf("panic in op %s: %v", op.Name, r)
			err = ops.Errf("internal", "operation crashed: %v", r)
		}
	}()
	return op.Handler(ctx, params)
}

func (s *Server) validSignature(ts string, body []byte, sig string) bool {
	want, err := hex.DecodeString(sig)
	if err != nil || len(s.Key) == 0 {
		return false
	}
	mac := hmac.New(sha256.New, s.Key)
	mac.Write([]byte(ts))
	mac.Write([]byte("\n"))
	mac.Write(body)
	return hmac.Equal(mac.Sum(nil), want)
}

func (s *Server) markSeen(id string) bool {
	s.mu.Lock()
	defer s.mu.Unlock()
	now := time.Now()
	for k, t := range s.seen {
		if now.Sub(t) > replayKeep {
			delete(s.seen, k)
		}
	}
	if _, dup := s.seen[id]; dup {
		return false
	}
	s.seen[id] = now
	return true
}

func writeJSON(w http.ResponseWriter, status int, v any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	json.NewEncoder(w).Encode(v)
}
