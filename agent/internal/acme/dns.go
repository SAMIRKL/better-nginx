package acme

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"net/http"
	"strings"
	"time"

	"betternginx/agent/internal/ops"
)

// Provider creates the _acme-challenge TXT record and returns a cleanup func.
type Provider interface {
	Present(ctx context.Context, domain, value string) (func(context.Context), error)
	// Verify checks the credentials work, and that the zone of each domain
	// is reachable with them. Nothing is changed at the provider.
	Verify(ctx context.Context, domains []string) error
}

func NewProvider(p DNSParams) (Provider, error) {
	switch p.Provider {
	case "cloudflare":
		if p.APIToken == "" {
			return nil, ops.Errf("invalid_params", "cloudflare needs an api token")
		}
		return &cloudflare{token: p.APIToken, zoneID: p.ZoneID, http: &http.Client{Timeout: 20 * time.Second}}, nil
	}
	return nil, ops.Errf("invalid_params", "unknown dns provider %q", p.Provider)
}

type cloudflare struct {
	token  string
	zoneID string
	http   *http.Client
}

type cfResp struct {
	Success bool                       `json:"success"`
	Errors  []struct{ Message string } `json:"errors"`
	Result  json.RawMessage            `json:"result"`
}

func (c *cloudflare) call(ctx context.Context, method, path string, body any) (json.RawMessage, error) {
	var rd io.Reader
	if body != nil {
		b, _ := json.Marshal(body)
		rd = bytes.NewReader(b)
	}
	req, _ := http.NewRequestWithContext(ctx, method, "https://api.cloudflare.com/client/v4"+path, rd)
	req.Header.Set("Authorization", "Bearer "+c.token)
	req.Header.Set("Content-Type", "application/json")
	resp, err := c.http.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	var r cfResp
	if err := json.NewDecoder(io.LimitReader(resp.Body, 1<<20)).Decode(&r); err != nil {
		return nil, fmt.Errorf("cloudflare: bad response (HTTP %d)", resp.StatusCode)
	}
	if !r.Success {
		msgs := []string{}
		for _, e := range r.Errors {
			msgs = append(msgs, e.Message)
		}
		return nil, fmt.Errorf("cloudflare: %s", strings.Join(msgs, "; "))
	}
	return r.Result, nil
}

func (c *cloudflare) zone(ctx context.Context, domain string) (string, error) {
	if c.zoneID != "" {
		return c.zoneID, nil
	}
	// walk up: a.b.example.com -> b.example.com -> example.com
	parts := strings.Split(domain, ".")
	for i := 0; i < len(parts)-1; i++ {
		name := strings.Join(parts[i:], ".")
		raw, err := c.call(ctx, "GET", "/zones?name="+name, nil)
		if err != nil {
			return "", err
		}
		var zones []struct {
			ID string `json:"id"`
		}
		json.Unmarshal(raw, &zones)
		if len(zones) > 0 {
			return zones[0].ID, nil
		}
	}
	return "", fmt.Errorf("no cloudflare zone found for %s", domain)
}

func (c *cloudflare) Verify(ctx context.Context, domains []string) error {
	raw, err := c.call(ctx, "GET", "/user/tokens/verify", nil)
	if err != nil {
		return err
	}
	var tok struct {
		Status string `json:"status"`
	}
	json.Unmarshal(raw, &tok)
	if tok.Status != "" && tok.Status != "active" {
		return fmt.Errorf("cloudflare: token is %s", tok.Status)
	}
	for _, d := range domains {
		if _, err := c.zone(ctx, strings.TrimPrefix(d, "*.")); err != nil {
			return err
		}
	}
	return nil
}

func (c *cloudflare) Present(ctx context.Context, domain, value string) (func(context.Context), error) {
	zone, err := c.zone(ctx, domain)
	if err != nil {
		return nil, err
	}
	raw, err := c.call(ctx, "POST", "/zones/"+zone+"/dns_records", map[string]any{
		"type": "TXT", "name": "_acme-challenge." + domain, "content": value, "ttl": 60,
	})
	if err != nil {
		return nil, err
	}
	var rec struct {
		ID string `json:"id"`
	}
	json.Unmarshal(raw, &rec)
	return func(ctx context.Context) {
		c.call(ctx, "DELETE", "/zones/"+zone+"/dns_records/"+rec.ID, nil)
	}, nil
}

// WaitTXT polls public resolvers until the TXT value shows up.
func WaitTXT(ctx context.Context, name, value string, max time.Duration) error {
	deadline := time.Now().Add(max)
	resolvers := []string{"1.1.1.1:53", "8.8.8.8:53"}
	for time.Now().Before(deadline) {
		seen := 0
		for _, srv := range resolvers {
			r := &net.Resolver{PreferGo: true, Dial: func(ctx context.Context, network, _ string) (net.Conn, error) {
				d := net.Dialer{Timeout: 3 * time.Second}
				return d.DialContext(ctx, network, srv)
			}}
			txts, err := r.LookupTXT(ctx, name)
			if err != nil {
				continue
			}
			for _, t := range txts {
				if t == value {
					seen++
					break
				}
			}
		}
		if seen == len(resolvers) {
			return nil
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(5 * time.Second):
		}
	}
	return fmt.Errorf("TXT record not visible after %s", max)
}
