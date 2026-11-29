// Package ops holds the operation registry. An op is a name + handler; the
// handler decodes its own params (strictly) and returns data or an *Error.
package ops

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"sort"
	"time"
)

type Error struct {
	Code    string `json:"code"`
	Message string `json:"message"`
	Details any    `json:"details,omitempty"`
}

func (e *Error) Error() string { return e.Code + ": " + e.Message }

func Errf(code, format string, args ...any) *Error {
	return &Error{Code: code, Message: fmt.Sprintf(format, args...)}
}

func ErrWith(code, message string, details any) *Error {
	return &Error{Code: code, Message: message, Details: details}
}

type Handler func(ctx context.Context, params json.RawMessage) (any, error)

type Op struct {
	Name    string
	Handler Handler
	// most ops are quick, the few slow ones (acme, backups, apt) get more
	Timeout time.Duration
}

type Registry struct {
	ops map[string]Op
}

func NewRegistry() *Registry { return &Registry{ops: map[string]Op{}} }

func (r *Registry) Add(name string, timeout time.Duration, h Handler) {
	if timeout == 0 {
		timeout = 60 * time.Second
	}
	r.ops[name] = Op{Name: name, Handler: h, Timeout: timeout}
}

func (r *Registry) Get(name string) (Op, bool) {
	op, ok := r.ops[name]
	return op, ok
}

func (r *Registry) Names() []string {
	out := make([]string, 0, len(r.ops))
	for n := range r.ops {
		out = append(out, n)
	}
	sort.Strings(out)
	return out
}

// Decode parses params into T and rejects unknown fields, so a typo in the
// panel fails loudly instead of being ignored.
func Decode[T any](raw json.RawMessage) (T, error) {
	var v T
	if len(raw) == 0 || string(raw) == "null" {
		raw = []byte("{}")
	}
	dec := json.NewDecoder(bytes.NewReader(raw))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&v); err != nil {
		return v, Errf("invalid_params", "%v", err)
	}
	return v, nil
}

// AsError converts anything into an *Error for the response
func AsError(err error) *Error {
	var e *Error
	if errors.As(err, &e) {
		return e
	}
	return &Error{Code: "internal", Message: err.Error()}
}
