// Package certs inspects and stores certificates. Private keys go in, never out.
package certs

import (
	"crypto"
	"crypto/ecdsa"
	"crypto/ed25519"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/x509"
	"encoding/hex"
	"encoding/pem"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"

	"betternginx/agent/internal/files"
	"betternginx/agent/internal/ops"
	"betternginx/agent/internal/policy"
)

type Info struct {
	Path        string    `json:"path"`
	Subject     string    `json:"subject"`
	CommonName  string    `json:"common_name"`
	DNSNames    []string  `json:"dns_names"`
	Issuer      string    `json:"issuer"`
	Serial      string    `json:"serial"`
	NotBefore   time.Time `json:"not_before"`
	NotAfter    time.Time `json:"not_after"`
	Fingerprint string    `json:"fingerprint_sha256"`
	KeyType     string    `json:"key_type"`
	ChainLength int       `json:"chain_length"`
	SelfSigned  bool      `json:"self_signed"`
	KeyMatches  *bool     `json:"key_matches,omitempty"`
}

var NameRe = regexp.MustCompile(`^[a-z0-9][a-z0-9._-]{0,100}$`)

func Parse(pemData []byte) (Info, *x509.Certificate, error) {
	var certs []*x509.Certificate
	rest := pemData
	for {
		var block *pem.Block
		block, rest = pem.Decode(rest)
		if block == nil {
			break
		}
		if block.Type != "CERTIFICATE" {
			continue
		}
		c, err := x509.ParseCertificate(block.Bytes)
		if err != nil {
			return Info{}, nil, fmt.Errorf("bad certificate: %w", err)
		}
		certs = append(certs, c)
	}
	if len(certs) == 0 {
		return Info{}, nil, fmt.Errorf("no PEM certificate found")
	}
	c := certs[0]
	fp := sha256.Sum256(c.Raw)
	info := Info{
		Subject:     c.Subject.String(),
		CommonName:  c.Subject.CommonName,
		DNSNames:    c.DNSNames,
		Issuer:      c.Issuer.String(),
		Serial:      c.SerialNumber.Text(16),
		NotBefore:   c.NotBefore,
		NotAfter:    c.NotAfter,
		Fingerprint: colonHex(fp[:]),
		KeyType:     keyType(c.PublicKey),
		ChainLength: len(certs),
		SelfSigned:  c.Subject.String() == c.Issuer.String(),
	}
	if info.DNSNames == nil {
		info.DNSNames = []string{}
	}
	return info, c, nil
}

func keyType(pub any) string {
	switch k := pub.(type) {
	case *rsa.PublicKey:
		return fmt.Sprintf("RSA %d", k.N.BitLen())
	case *ecdsa.PublicKey:
		return "ECDSA " + k.Curve.Params().Name
	case ed25519.PublicKey:
		return "Ed25519"
	}
	return "unknown"
}

func colonHex(b []byte) string {
	h := strings.ToUpper(hex.EncodeToString(b))
	var parts []string
	for i := 0; i < len(h); i += 2 {
		parts = append(parts, h[i:i+2])
	}
	return strings.Join(parts, ":")
}

func ParseKey(pemData []byte) (crypto.Signer, error) {
	block, _ := pem.Decode(pemData)
	if block == nil {
		return nil, fmt.Errorf("no PEM private key found")
	}
	if k, err := x509.ParsePKCS8PrivateKey(block.Bytes); err == nil {
		if s, ok := k.(crypto.Signer); ok {
			return s, nil
		}
	}
	if k, err := x509.ParseECPrivateKey(block.Bytes); err == nil {
		return k, nil
	}
	if k, err := x509.ParsePKCS1PrivateKey(block.Bytes); err == nil {
		return k, nil
	}
	return nil, fmt.Errorf("unsupported or encrypted private key")
}

func KeyMatches(cert *x509.Certificate, key crypto.Signer) bool {
	type eq interface{ Equal(crypto.PublicKey) bool }
	if p, ok := cert.PublicKey.(eq); ok {
		return p.Equal(key.Public())
	}
	return false
}

// Inspect reads the certificate at path. If keyPath is set we also check the
// key matches, but the key itself is never returned.
func Inspect(pol *policy.Policy, path, keyPath string) (Info, error) {
	real, err := pol.Check(policy.Cert, path)
	if err != nil {
		return Info{}, ops.Errf("path_denied", "%v", err)
	}
	b, err := os.ReadFile(real)
	if err != nil {
		return Info{}, ops.Errf("not_found", "%v", err)
	}
	info, cert, err := Parse(b)
	if err != nil {
		return Info{}, ops.Errf("invalid_certificate", "%v", err)
	}
	info.Path = path
	if keyPath != "" {
		if realKey, err := pol.Check(policy.Cert, keyPath); err == nil {
			if kb, err := os.ReadFile(realKey); err == nil {
				if k, err := ParseKey(kb); err == nil {
					m := KeyMatches(cert, k)
					info.KeyMatches = &m
				}
			}
		}
	}
	return info, nil
}

type Stored struct {
	Name      string `json:"name"`
	CertPath  string `json:"cert_path"`
	KeyPath   string `json:"key_path"`
	ChainPath string `json:"chain_path"`
	Info      Info   `json:"info"`
}

// Store writes fullchain.pem + privkey.pem under <dataDir>/certs/<name>/,
// keeping the previous pair as *.prev so a bad renewal can be rolled back.
func Store(dataDir, name string, certPEM, keyPEM, chainPEM []byte) (Stored, error) {
	if !NameRe.MatchString(name) {
		return Stored{}, ops.Errf("invalid_params", "certificate name must match %s", NameRe)
	}
	info, cert, err := Parse(certPEM)
	if err != nil {
		return Stored{}, ops.Errf("invalid_certificate", "%v", err)
	}
	key, err := ParseKey(keyPEM)
	if err != nil {
		return Stored{}, ops.Errf("invalid_key", "%v", err)
	}
	if !KeyMatches(cert, key) {
		return Stored{}, ops.Errf("key_mismatch", "the private key does not belong to this certificate")
	}
	dir := filepath.Join(dataDir, "certs", name)
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return Stored{}, err
	}
	full := append([]byte{}, certPEM...)
	if len(chainPEM) > 0 {
		if !strings.HasSuffix(string(full), "\n") {
			full = append(full, '\n')
		}
		full = append(full, chainPEM...)
	}
	s := Stored{
		Name:      name,
		CertPath:  filepath.Join(dir, "fullchain.pem"),
		KeyPath:   filepath.Join(dir, "privkey.pem"),
		ChainPath: filepath.Join(dir, "chain.pem"),
	}
	// write everything next to the live files first; only when all of it is on
	// disk does the old pair move to *.prev and the new one take its place
	staged := map[string][]byte{s.KeyPath: keyPEM, s.CertPath: full}
	if len(chainPEM) > 0 {
		staged[s.ChainPath] = chainPEM
	}
	for path, data := range staged {
		mode := os.FileMode(0o644)
		if path == s.KeyPath {
			// nginx master reads it as root, workers don't need it
			mode = 0o600
		}
		if err := files.WriteAtomic(path+".new", data, mode, 0, 0); err != nil {
			for p := range staged {
				os.Remove(p + ".new")
			}
			return Stored{}, err
		}
	}
	for _, p := range []string{s.CertPath, s.KeyPath, s.ChainPath} {
		os.Remove(p + ".prev")
		if _, err := os.Stat(p); err == nil {
			os.Rename(p, p+".prev")
		}
	}
	for path := range staged {
		if err := os.Rename(path+".new", path); err != nil {
			Rollback(dataDir, name)
			return Stored{}, err
		}
	}
	info.ChainLength, info.Path = countCerts(full), s.CertPath
	m := true
	info.KeyMatches = &m
	s.Info = info
	return s, nil
}

func countCerts(b []byte) int {
	return strings.Count(string(b), "-----BEGIN CERTIFICATE-----")
}

// Rollback puts the pair from before the last Store back, e.g. when nginx
// refused a renewed certificate.
func Rollback(dataDir, name string) (Stored, error) {
	if !NameRe.MatchString(name) {
		return Stored{}, ops.Errf("invalid_params", "bad certificate name")
	}
	dir := filepath.Join(dataDir, "certs", name)
	s := Stored{Name: name, CertPath: filepath.Join(dir, "fullchain.pem"), KeyPath: filepath.Join(dir, "privkey.pem"), ChainPath: filepath.Join(dir, "chain.pem")}
	if _, err := os.Stat(s.CertPath + ".prev"); err != nil {
		return Stored{}, ops.Errf("not_found", "there is no previous certificate to go back to")
	}
	for _, p := range []string{s.CertPath, s.KeyPath, s.ChainPath} {
		if _, err := os.Stat(p + ".prev"); err == nil {
			if err := os.Rename(p+".prev", p); err != nil {
				return Stored{}, err
			}
		} else if p == s.ChainPath {
			// the previous one had no separate chain file
			os.Remove(p)
		}
	}
	b, err := os.ReadFile(s.CertPath)
	if err != nil {
		return Stored{}, err
	}
	info, _, err := Parse(b)
	if err != nil {
		return Stored{}, err
	}
	info.ChainLength, info.Path = countCerts(b), s.CertPath
	s.Info = info
	return s, nil
}

func Delete(dataDir, name string) error {
	if !NameRe.MatchString(name) {
		return ops.Errf("invalid_params", "bad certificate name")
	}
	return os.RemoveAll(filepath.Join(dataDir, "certs", name))
}

type Found struct {
	Name     string `json:"name"`
	CertPath string `json:"cert_path"`
	KeyPath  string `json:"key_path"`
	Source   string `json:"source"`
	Info     *Info  `json:"info,omitempty"`
	Error    string `json:"error,omitempty"`
}

// Scan looks at certbot's live dir and our own store. Paths referenced from
// nginx configs are inspected by the panel through Inspect.
func Scan(pol *policy.Policy, dataDir string) []Found {
	out := []Found{}
	add := func(source, dir string) {
		ents, err := os.ReadDir(dir)
		if err != nil {
			return
		}
		for _, e := range ents {
			if !e.IsDir() && e.Type()&os.ModeSymlink == 0 {
				continue
			}
			certPath := filepath.Join(dir, e.Name(), "fullchain.pem")
			if _, err := os.Stat(certPath); err != nil {
				continue
			}
			f := Found{Name: e.Name(), CertPath: certPath, KeyPath: filepath.Join(dir, e.Name(), "privkey.pem"), Source: source}
			info, err := Inspect(pol, certPath, f.KeyPath)
			if err != nil {
				f.Error = err.Error()
			} else {
				f.Info = &info
			}
			out = append(out, f)
		}
	}
	add("letsencrypt", "/etc/letsencrypt/live")
	add("better-nginx", filepath.Join(dataDir, "certs"))
	return out
}
