package web

import (
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestTheLook(t *testing.T) {
	code := http.StatusOK
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) { w.WriteHeader(code) }))
	if Look(server.URL) != 0 {
		t.Error("a program that answers is not healthy")
	}
	if code = http.StatusInternalServerError; Look(server.URL) == 0 {
		t.Error("a program with an error is healthy")
	}
	server.Close()
	if Look(server.URL) == 0 {
		t.Error("a program that is away is healthy")
	}
}
