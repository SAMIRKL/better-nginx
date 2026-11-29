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
