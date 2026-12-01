// Package acme issues certificates with golang.org/x/crypto/acme.
//
// HTTP-01 writes tokens into the acme webroot, which managed nginx sites serve via
// the `location ^~ /.well-known/acme-challenge/` snippet. DNS-01 goes through a
// Provider (only Cloudflare for now, the interface is small on purpose).
package acme

import (
	"context"
	"crypto"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/hex"
	"encoding/pem"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"

	xacme "golang.org/x/crypto/acme"

	"betternginx/agent/internal/certs"
	"betternginx/agent/internal/files"
	"betternginx/agent/internal/ops"
)

var domainRe = regexp.MustCompile(`^(\*\.)?([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$`)

type DNSParams struct {
	Provider string `json:"provider"`
	APIToken string `json:"api_token"`
	ZoneID   string `json:"zone_id"`
}

type IssueParams struct {
	Name         string     `json:"name"`
	Domains      []string   `json:"domains"`
	Email        string     `json:"email"`
	DirectoryURL string     `json:"directory_url"`
	Challenge    string     `json:"challenge"` // http-01 | dns-01
	KeyType      string     `json:"key_type"`  // ecdsa (default) | rsa2048 | rsa4096
	DNS          *DNSParams `json:"dns"`
}

type IssueResult struct {
	Stored certs.Stored `json:"stored"`
	Log    []string     `json:"log"`
}

type Issuer struct {
	DataDir  string
	Webroot  string
	CABundle string
}

func (i *Issuer) challengeDir() string {
	return filepath.Join(i.Webroot, ".well-known", "acme-challenge")
}

func (i *Issuer) httpClient() *http.Client {
	tr := http.DefaultTransport.(*http.Transport).Clone()
	if i.CABundle != "" {
		if pemData, err := os.ReadFile(i.CABundle); err == nil {
			pool, _ := x509.SystemCertPool()
			if pool == nil {
				pool = x509.NewCertPool()
			}
			pool.AppendCertsFromPEM(pemData)
			tr.TLSClientConfig = &tls.Config{RootCAs: pool}
		}
	}
	return &http.Client{Transport: tr, Timeout: 60 * time.Second}
}

func ValidateDomains(domains []string, challenge string) error {
	if len(domains) == 0 || len(domains) > 100 {
		return ops.Errf("invalid_params", "need 1-100 domains")
	}
	for _, d := range domains {
		if !domainRe.MatchString(d) {
			return ops.Errf("invalid_params", "%q is not a valid domain name", d)
		}
		if strings.HasPrefix(d, "*.") && challenge != "dns-01" {
			return ops.Errf("invalid_params", "wildcard %s needs the dns-01 challenge", d)
		}
	}
	return nil
}

func (i *Issuer) Issue(ctx context.Context, p IssueParams) (IssueResult, error) {
	res := IssueResult{Log: []string{}}
	logf := func(format string, args ...any) {
		res.Log = append(res.Log, time.Now().UTC().Format("15:04:05")+" "+fmt.Sprintf(format, args...))
	}

	if p.Challenge == "" {
		p.Challenge = "http-01"
	}
	if !certs.NameRe.MatchString(p.Name) {
		return res, ops.Errf("invalid_params", "bad certificate name")
	}
	if err := ValidateDomains(p.Domains, p.Challenge); err != nil {
		return res, err
	}
	u, err := url.Parse(p.DirectoryURL)
	if err != nil || u.Scheme != "https" {
		return res, ops.Errf("invalid_params", "directory_url must be an https url")
	}
	var provider Provider
	if p.Challenge == "dns-01" {
		if p.DNS == nil {
			return res, ops.Errf("invalid_params", "dns-01 needs dns provider settings")
		}
		provider, err = NewProvider(*p.DNS)
		if err != nil {
			return res, err
		}
	} else if p.Challenge != "http-01" {
		return res, ops.Errf("invalid_params", "challenge must be http-01 or dns-01")
	}

	accountKey, err := i.accountKey(p.DirectoryURL, p.Email)
	if err != nil {
		return res, err
	}
	client := &xacme.Client{Key: accountKey, DirectoryURL: p.DirectoryURL, HTTPClient: i.httpClient(), UserAgent: "better-nginx-agent"}

	acct := &xacme.Account{}
	if p.Email != "" {
		acct.Contact = []string{"mailto:" + p.Email}
	}
	if _, err := client.Register(ctx, acct, xacme.AcceptTOS); err != nil && !errors.Is(err, xacme.ErrAccountAlreadyExists) {
		return res, acmeErr("account registration failed", err, res.Log)
	}
	logf("account ready at %s", u.Host)

	order, err := client.AuthorizeOrder(ctx, xacme.DomainIDs(p.Domains...))
	if err != nil {
		return res, acmeErr("could not create order", err, res.Log)
	}
	logf("order created for %s", strings.Join(p.Domains, ", "))

	var cleanups []func()
	defer func() {
		for _, c := range cleanups {
			c()
		}
	}()

	for _, authzURL := range order.AuthzURLs {
		authz, err := client.GetAuthorization(ctx, authzURL)
		if err != nil {
			return res, acmeErr("could not load authorization", err, res.Log)
		}
		if authz.Status == xacme.StatusValid {
			logf("%s already authorized", authz.Identifier.Value)
			continue
		}
		var chal *xacme.Challenge
		for _, c := range authz.Challenges {
			if c.Type == p.Challenge {
				chal = c
			}
		}
		if chal == nil {
			return res, ops.ErrWith("acme_failed", "the CA did not offer "+p.Challenge+" for "+authz.Identifier.Value, res.Log)
		}

		domain := authz.Identifier.Value
		switch p.Challenge {
		case "http-01":
			body, err := client.HTTP01ChallengeResponse(chal.Token)
			if err != nil {
				return res, acmeErr("challenge response", err, res.Log)
			}
			path := filepath.Join(i.challengeDir(), chal.Token)
			if err := i.writeToken(path, body); err != nil {
				return res, err
			}
			cleanups = append(cleanups, func() { os.Remove(path) })
			logf("http-01 token for %s placed", domain)
		case "dns-01":
			val, err := client.DNS01ChallengeRecord(chal.Token)
			if err != nil {
				return res, acmeErr("challenge record", err, res.Log)
			}
			cleanup, err := provider.Present(ctx, strings.TrimPrefix(domain, "*."), val)
			if err != nil {
				return res, ops.ErrWith("dns_failed", "could not create the TXT record for "+domain+": "+err.Error(), res.Log)
			}
			cleanups = append(cleanups, func() { cleanup(context.Background()) })
			logf("dns-01 TXT record for %s created, waiting for propagation", domain)
			if err := WaitTXT(ctx, "_acme-challenge."+strings.TrimPrefix(domain, "*."), val, 3*time.Minute); err != nil {
				logf("propagation check: %v (continuing, the CA may still see it)", err)
			}
		}

		if _, err := client.Accept(ctx, chal); err != nil {
			return res, acmeErr("could not accept challenge", err, res.Log)
		}
		if _, err := client.WaitAuthorization(ctx, authz.URI); err != nil {
			return res, acmeErr("validation of "+domain+" failed", err, res.Log)
		}
		logf("%s validated", domain)
	}

	// only the new-order response carries the order URL (Location header);
	// orders fetched later come back without it
	orderURI := order.URI
	order, err = client.WaitOrder(ctx, orderURI)
	if err != nil {
		return res, acmeErr("order did not become ready", err, res.Log)
	}
	order.URI = orderURI

	key, keyPEM, err := newKey(p.KeyType)
	if err != nil {
		return res, err
	}
	csr, err := x509.CreateCertificateRequest(rand.Reader, &x509.CertificateRequest{
		Subject:  pkix.Name{CommonName: strings.TrimPrefix(p.Domains[0], "*.")},
		DNSNames: p.Domains,
	}, key)
	if err != nil {
		return res, err
	}
	der, err := finalize(ctx, client, order, csr)
	if err != nil {
		return res, acmeErr("finalize failed", err, res.Log)
	}
	var leaf, chain []byte
	for idx, b := range der {
		block := pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: b})
		if idx == 0 {
			leaf = block
		} else {
			chain = append(chain, block...)
		}
	}
	stored, err := certs.Store(i.DataDir, p.Name, leaf, keyPEM, chain)
	if err != nil {
		return res, err
	}
	logf("certificate stored, valid until %s", stored.Info.NotAfter.Format(time.RFC3339))
	res.Stored = stored
	return res, nil
}

// finalize sends the CSR and returns the chain. When the CA finalizes in the
// background and leaves the Location header off the finalize response (pebble
// does, async finalization in general may), x/crypto ends up polling an empty
// URL; the order URL from AuthorizeOrder is the same resource, so poll that.
func finalize(ctx context.Context, client *xacme.Client, order *xacme.Order, csr []byte) ([][]byte, error) {
	der, _, err := client.CreateOrderCert(ctx, order.FinalizeURL, csr, true)
	if err == nil {
		return der, nil
	}
	if order.URI == "" {
		return nil, err
	}
	o, werr := client.WaitOrder(ctx, order.URI)
	if werr != nil || o.Status != xacme.StatusValid || o.CertURL == "" {
		// the finalize itself failed (order still "ready"), report that
		return nil, err
	}
	return client.FetchCert(ctx, o.CertURL, true)
}

func acmeErr(what string, err error, log []string) error {
	msg := what + ": " + err.Error()
	var ae *xacme.Error
	if errors.As(err, &ae) {
		msg = what + ": " + ae.Detail
	}
	return ops.ErrWith("acme_failed", msg, map[string]any{"log": log})
}

func (i *Issuer) writeToken(path string, body string) error {
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		return err
	}
	// webroot must be traversable by the nginx worker user
	os.Chmod(i.Webroot, 0o755)
	os.Chmod(filepath.Join(i.Webroot, ".well-known"), 0o755)
	os.Chmod(filepath.Dir(path), 0o755)
	return files.WriteAtomic(path, []byte(body), 0o644, -1, -1)
}

func (i *Issuer) accountKey(directory, email string) (crypto.Signer, error) {
	sum := sha256.Sum256([]byte(directory + "|" + email))
	path := filepath.Join(i.DataDir, "acme", "accounts", hex.EncodeToString(sum[:8])+".key")
	if b, err := os.ReadFile(path); err == nil {
		return certs.ParseKey(b)
	}
	key, keyPEM, err := newKey("ecdsa")
	if err != nil {
		return nil, err
	}
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return nil, err
	}
	if err := files.WriteAtomic(path, keyPEM, 0o600, 0, 0); err != nil {
		return nil, err
	}
	return key, nil
}

func newKey(kind string) (crypto.Signer, []byte, error) {
	var key crypto.Signer
	var err error
	switch kind {
	case "", "ecdsa":
		key, err = ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	case "rsa2048":
		key, err = rsa.GenerateKey(rand.Reader, 2048)
	case "rsa4096":
		key, err = rsa.GenerateKey(rand.Reader, 4096)
	default:
		return nil, nil, ops.Errf("invalid_params", "key_type must be ecdsa, rsa2048 or rsa4096")
	}
	if err != nil {
		return nil, nil, err
	}
	der, err := x509.MarshalPKCS8PrivateKey(key)
	if err != nil {
		return nil, nil, err
	}
	return key, pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: der}), nil
}

// ---- prerequisites check

type DomainCheck struct {
	Domain      string   `json:"domain"`
	Resolves    bool     `json:"resolves"`
	Addresses   []string `json:"addresses"`
	PointsHere  *bool    `json:"points_here"`
	HTTPReached bool     `json:"http_reached"`
	HTTPError   string   `json:"http_error,omitempty"`
}

// Precheck resolves each domain and fetches a random token through
// http://domain/.well-known/acme-challenge/ to prove the challenge path works
// before we spend a (rate limited) ACME order on it.
func (i *Issuer) Precheck(ctx context.Context, domains []string) ([]DomainCheck, error) {
	if err := ValidateDomains(domains, "http-01"); err != nil {
		return nil, err
	}
	local := localAddrs()
	tokenBytes := make([]byte, 16)
	rand.Read(tokenBytes)
	token := "bn-precheck-" + hex.EncodeToString(tokenBytes)
	path := filepath.Join(i.challengeDir(), token)
	if err := i.writeToken(path, token); err != nil {
		return nil, err
	}
	defer os.Remove(path)

	client := &http.Client{
		Timeout: 8 * time.Second,
		CheckRedirect: func(req *http.Request, via []*http.Request) error {
			if len(via) > 3 {
				return errors.New("too many redirects")
			}
			return nil
		},
	}
	out := []DomainCheck{}
	for _, d := range domains {
		c := DomainCheck{Domain: d, Addresses: []string{}}
		addrs, err := net.DefaultResolver.LookupHost(ctx, d)
		if err == nil && len(addrs) > 0 {
			c.Resolves = true
			c.Addresses = addrs
			if len(local) > 0 {
				here := false
				for _, a := range addrs {
					if local[a] {
						here = true
					}
				}
				c.PointsHere = &here
			}
		}
		if c.Resolves {
			req, _ := http.NewRequestWithContext(ctx, http.MethodGet, "http://"+d+"/.well-known/acme-challenge/"+token, nil)
			resp, err := client.Do(req)
			if err != nil {
				c.HTTPError = err.Error()
			} else {
				body, _ := io.ReadAll(io.LimitReader(resp.Body, 1024))
				resp.Body.Close()
				if resp.StatusCode == 200 && strings.TrimSpace(string(body)) == token {
					c.HTTPReached = true
				} else {
					c.HTTPError = fmt.Sprintf("got HTTP %d instead of the test token", resp.StatusCode)
				}
			}
		} else {
			c.HTTPError = "domain does not resolve"
		}
		out = append(out, c)
	}
	return out, nil
}

func localAddrs() map[string]bool {
	out := map[string]bool{}
	ifaces, err := net.InterfaceAddrs()
	if err != nil {
		return out
	}
	for _, a := range ifaces {
		if ipn, ok := a.(*net.IPNet); ok && !ipn.IP.IsLoopback() && !ipn.IP.IsPrivate() && !ipn.IP.IsLinkLocalUnicast() {
			out[ipn.IP.String()] = true
		}
	}
	// behind NAT (most VPS providers do 1:1 so this is fine) we can't know, return
	// empty -> the panel shows "can't tell" instead of a false "no"
	return out
}
