package certs

import (
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"encoding/pem"
	"os"
	"strings"
	"testing"
)

func TestSelfSignedStoreInspect(t *testing.T) {
	dir := t.TempDir()
	s, err := SelfSigned(dir, "panel", []string{"panel.example.com", "203.0.113.5"}, 30)
	if err != nil {
		t.Fatal(err)
	}
	if s.Info.CommonName != "panel.example.com" || !s.Info.SelfSigned || *s.Info.KeyMatches != true {
		t.Fatalf("%+v", s.Info)
	}
	st, _ := os.Stat(s.KeyPath)
	if st.Mode().Perm() != 0o600 {
		t.Fatalf("key mode %o", st.Mode().Perm())
	}
	// re-issue keeps the old pair as .prev
	if _, err := SelfSigned(dir, "panel", []string{"panel.example.com"}, 30); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(s.CertPath + ".prev"); err != nil {
		t.Fatal("no .prev kept")
	}
}

func TestStoreRejectsMismatchedKey(t *testing.T) {
	dir := t.TempDir()
	s, _ := SelfSigned(dir, "a", []string{"a.example.com"}, 30)
	certPEM, _ := os.ReadFile(s.CertPath)
	other, _ := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	der, _ := x509.MarshalPKCS8PrivateKey(other)
	keyPEM := pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: der})
	if _, err := Store(dir, "b", certPEM, keyPEM, nil); err == nil || !strings.Contains(err.Error(), "key_mismatch") {
		t.Fatalf("mismatch accepted: %v", err)
	}
	if _, err := Store(dir, "../etc", certPEM, keyPEM, nil); err == nil {
		t.Fatal("bad name accepted")
	}
}

func TestRollbackRestoresThePreviousPair(t *testing.T) {
	dir := t.TempDir()
	first, err := SelfSigned(dir, "site", []string{"old.example.com"}, 30)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := Rollback(dir, "site"); err == nil {
		t.Fatal("rollback without a previous pair should fail")
	}
	second, _ := SelfSigned(dir, "site", []string{"new.example.com"}, 30)
	if second.Info.Serial == first.Info.Serial {
		t.Fatal("same cert twice")
	}
	back, err := Rollback(dir, "site")
	if err != nil {
		t.Fatal(err)
	}
	if back.Info.Serial != first.Info.Serial || back.Info.CommonName != "old.example.com" {
		t.Fatalf("got %+v", back.Info)
	}
	// key and cert must still belong together
	certPEM, _ := os.ReadFile(back.CertPath)
	keyPEM, _ := os.ReadFile(back.KeyPath)
	_, cert, _ := Parse(certPEM)
	key, _ := ParseKey(keyPEM)
	if !KeyMatches(cert, key) {
		t.Fatal("restored key does not match the restored cert")
	}
	if entries, _ := os.ReadDir(dir + "/certs/site"); len(entries) == 0 {
		t.Fatal("empty dir")
	} else {
		for _, e := range entries {
			if strings.HasSuffix(e.Name(), ".new") {
				t.Fatalf("staging file left behind: %s", e.Name())
			}
		}
	}
}
