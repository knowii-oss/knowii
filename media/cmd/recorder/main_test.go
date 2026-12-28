package main

import (
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestTheSettings(t *testing.T) {
	long := strings.Repeat("s", 32)
	for _, c := range []struct {
		name, secret, server string
		ok                   bool
	}{
		{"all", long, "ws://livekit:7880", true},
		{"no secret", "", "ws://livekit:7880", false},
		{"a short secret", long[1:], "ws://livekit:7880", false},
		{"no server", long, "", false},
	} {
		s, err := read(func(name string) string {
			return map[string]string{"MEDIA_SECRET": c.secret, "MEDIA_SERVER_URL": c.server}[name]
		})
		if (err == nil) != c.ok || s.folder != "/media-work" {
			t.Errorf("%s: %+v %v", c.name, s, err)
		}
		if err != nil && c.secret != "" && strings.Contains(err.Error(), c.secret) {
			t.Errorf("%s: the error holds the secret", c.name)
		}
	}
}

func TestTheLook(t *testing.T) {
	code := http.StatusOK
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) { w.WriteHeader(code) }))
	if look(server.URL) != 0 {
		t.Error("a recorder that answers is not healthy")
	}
	if code = http.StatusInternalServerError; look(server.URL) == 0 {
		t.Error("a recorder with an error is healthy")
	}
	server.Close()
	if look(server.URL) == 0 {
		t.Error("a recorder that is away is healthy")
	}
}
