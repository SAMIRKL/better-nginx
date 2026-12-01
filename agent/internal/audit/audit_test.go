package audit

import (
	"encoding/json"
	"strings"
	"testing"
)

func TestSanitizeNeverKeepsKeys(t *testing.T) {
	key := "-----BEGIN PRIVATE KEY-----\nMIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQg\n-----END PRIVATE KEY-----\n"
	raw, _ := json.Marshal(map[string]any{
		"name":        "shop",
		"private_key": key,
		"certificate": "-----BEGIN CERTIFICATE-----\nabc\n-----END CERTIFICATE-----\n",
		// a field we don't know about yet still gets caught by its content
		"nested": map[string]any{"whatever": key, "list": []any{key}},
	})
	out, _ := json.Marshal(Sanitize(raw))
	if strings.Contains(string(out), "PRIVATE KEY") || strings.Contains(string(out), "BEGIN CERTIFICATE") {
		t.Fatalf("leaked: %s", out)
	}
	if !strings.Contains(string(out), `"name":"shop"`) {
		t.Fatalf("lost the harmless fields: %s", out)
	}
}
