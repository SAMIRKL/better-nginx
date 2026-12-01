// Package update installs signed Better Nginx release packages.
//
// A release is two files:
//
//	better-nginx-<version>-linux-<arch>.tar.gz
//	better-nginx-<version>-linux-<arch>.tar.gz.sig
//
// The .sig is a few key=value lines (format, version, arch, sha256, signature).
// The signature is Ed25519 over the statement built from the other lines, so
// version and arch can't be relabelled, and the tarball is checked by streaming
// its sha256 instead of loading 100+ MB into memory. The release scripts make
// and check the same statement with `openssl pkeyutl -rawin`.
package update

import (
	"bufio"
	"crypto/ed25519"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/hex"
	"encoding/pem"
	"fmt"
	"io"
	"os"
	"regexp"
	"strings"
)

const Format = "bnrel1"

var (
	versionRe = regexp.MustCompile(`^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]{1,20})?$`)
	archRe    = regexp.MustCompile(`^(amd64|arm64)$`)
	shaRe     = regexp.MustCompile(`^[0-9a-f]{64}$`)
)

type Sidecar struct {
	Version   string
	Arch      string
	SHA256    string
	Signature []byte
}

// Statement is exactly what gets signed.
func (s Sidecar) Statement() []byte {
	return []byte(fmt.Sprintf("%s\nversion=%s\narch=%s\nsha256=%s\n", Format, s.Version, s.Arch, s.SHA256))
}

func ParseSidecar(r io.Reader) (Sidecar, error) {
	var s Sidecar
	seen := map[string]bool{}
	sc := bufio.NewScanner(io.LimitReader(r, 4096))
	for sc.Scan() {
		line := strings.TrimSpace(sc.Text())
		if line == "" || strings.HasPrefix(line, "#") {
			continue
		}
		k, v, ok := strings.Cut(line, "=")
		if !ok || seen[k] {
			return s, fmt.Errorf("signature file: bad or repeated line %q", k)
		}
		seen[k] = true
		switch k {
		case "format":
			if v != Format {
				return s, fmt.Errorf("signature file: unknown format %q", v)
			}
		case "version":
			s.Version = v
		case "arch":
			s.Arch = v
		case "sha256":
			s.SHA256 = strings.ToLower(v)
		case "signature":
			b, err := base64.StdEncoding.DecodeString(v)
			if err != nil || len(b) != ed25519.SignatureSize {
				return s, fmt.Errorf("signature file: signature is not a base64 ed25519 signature")
			}
			s.Signature = b
		default:
			return s, fmt.Errorf("signature file: unknown key %q", k)
		}
	}
	if err := sc.Err(); err != nil {
		return s, err
	}
	if !seen["format"] || !versionRe.MatchString(s.Version) || !archRe.MatchString(s.Arch) || !shaRe.MatchString(s.SHA256) || s.Signature == nil {
		return s, fmt.Errorf("signature file: format, version, arch, sha256 and signature are all required")
	}
	return s, nil
}

// LoadPublicKey reads a PEM "PUBLIC KEY" (what `openssl pkey -pubout` writes).
func LoadPublicKey(path string) (ed25519.PublicKey, error) {
	b, err := os.ReadFile(path)
	if err != nil {
		return nil, fmt.Errorf("release public key: %w", err)
	}
	block, _ := pem.Decode(b)
	if block == nil || block.Type != "PUBLIC KEY" {
		return nil, fmt.Errorf("release public key %s: not a PEM public key", path)
	}
	k, err := x509.ParsePKIXPublicKey(block.Bytes)
	if err != nil {
		return nil, fmt.Errorf("release public key %s: %w", path, err)
	}
	pub, ok := k.(ed25519.PublicKey)
	if !ok {
		return nil, fmt.Errorf("release public key %s: not an ed25519 key", path)
	}
	return pub, nil
}

// Verify checks the signature and then that the package is the one it signs.
func Verify(pkg io.Reader, s Sidecar, pub ed25519.PublicKey) error {
	if !ed25519.Verify(pub, s.Statement(), s.Signature) {
		return fmt.Errorf("signature does not match the release key")
	}
	h := sha256.New()
	if _, err := io.Copy(h, pkg); err != nil {
		return err
	}
	if got := hex.EncodeToString(h.Sum(nil)); got != s.SHA256 {
		return fmt.Errorf("package sha256 %s does not match the signed %s", got, s.SHA256)
	}
	return nil
}

// Compare orders versions like 1.2.3 < 1.2.4-rc.1 < 1.2.4. Both must be valid.
func Compare(a, b string) int {
	pa, preA, _ := strings.Cut(a, "-")
	pb, preB, _ := strings.Cut(b, "-")
	na, nb := strings.Split(pa, "."), strings.Split(pb, ".")
	for i := 0; i < 3; i++ {
		x, y := atoi(get(na, i)), atoi(get(nb, i))
		if x != y {
			if x < y {
				return -1
			}
			return 1
		}
	}
	switch {
	case preA == preB:
		return 0
	case preA == "":
		return 1 // a release beats its pre-releases
	case preB == "":
		return -1
	}
	return strings.Compare(preA, preB)
}

func ValidVersion(v string) bool { return versionRe.MatchString(v) }

func get(s []string, i int) string {
	if i < len(s) {
		return s[i]
	}
	return "0"
}

func atoi(s string) int {
	n := 0
	for _, c := range s {
		if c < '0' || c > '9' {
			return n
		}
		n = n*10 + int(c-'0')
	}
	return n
}
