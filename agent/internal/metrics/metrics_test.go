package metrics

import "testing"

func TestDecodeAddr(t *testing.T) {
	cases := map[string]string{
		"0100007F:1F90":                         "127.0.0.1:8080",
		"00000000:0050":                         "0.0.0.0:80",
		"00000000000000000000000000000000:01BB": ":::443",
		"00000000000000000000000001000000:0016": "::1:22",
	}
	for in, want := range cases {
		a, p := decodeAddr(in)
		if got := a + ":" + itoa(p); got != want {
			t.Errorf("%s -> %s, want %s", in, got, want)
		}
	}
}

func itoa(n int) string {
	if n == 0 {
		return "0"
	}
	s := ""
	for n > 0 {
		s = string(rune('0'+n%10)) + s
		n /= 10
	}
	return s
}

func TestSampleOnThisBox(t *testing.T) {
	c := &Collector{}
	s := c.Sample()
	if s.Memory.Total == 0 || s.CPU.Cores == 0 || s.CPU.UsagePercent == nil {
		t.Fatalf("%+v", s)
	}
}
