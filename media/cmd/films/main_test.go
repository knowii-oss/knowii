package main

import (
	"strings"
	"testing"
)

func TestTheSettings(t *testing.T) {
	long := strings.Repeat("s", 32)
	given := map[string]string{"MEDIA_SECRET": long}
	get := func(name string) string { return given[name] }
	if s, err := read(get); err != nil || s != (settings{long, "/media-work", "/media-films"}) {
		t.Errorf("%+v %v", s, err)
	}
	given["MEDIA_FOLDER"], given["FILMS_FOLDER"] = "/a", "/b"
	if s, err := read(get); err != nil || s.recordings != "/a" || s.films != "/b" {
		t.Errorf("%+v %v", s, err)
	}
	given["MEDIA_SECRET"] = long[1:]
	if _, err := read(get); err == nil || strings.Contains(err.Error(), long[1:]) || !strings.Contains(err.Error(), "MEDIA_SECRET") {
		t.Errorf("a short secret: %v", err)
	}
}
