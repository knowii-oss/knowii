package filmapi

import (
	"bytes"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/knowii-oss/knowii/media/internal/codec"
	"github.com/knowii-oss/knowii/media/internal/film"
	"github.com/knowii-oss/knowii/media/internal/matroska"
)

const (
	secret = "a-secret-of-this-test-that-is-long-enough"
	name   = "film000000000000000a"
)

type stage struct {
	t      *testing.T
	api    *API
	server http.Handler
	free   int64
	order  string
}

type contract struct {
	Order    json.RawMessage `json:"order"`
	Refusals []struct {
		What   string          `json:"what"`
		Call   string          `json:"call"`
		Status int             `json:"status"`
		Body   json.RawMessage `json:"body"`
	} `json:"refusals"`
}

func readContract(t *testing.T) (c contract) {
	t.Helper()
	b, err := os.ReadFile("../film/testdata/contract.json")
	if err = errors.Join(err, json.Unmarshal(b, &c)); err != nil {
		t.Fatal(err)
	}
	return c
}

// newStage has the files of the good order of the contract, and an FFmpeg that never ends.
func newStage(t *testing.T) *stage {
	t.Helper()
	var order film.Order
	contract := readContract(t)
	err := json.Unmarshal(contract.Order, &order)
	root := t.TempDir()
	s := &stage{t: t, free: 1 << 40, order: string(contract.Order)}
	for _, r := range order.Recordings {
		for _, f := range r.Files {
			err = errors.Join(err, os.MkdirAll(filepath.Join(root, r.Folder), 0o750), os.WriteFile(filepath.Join(root, r.Folder, f.Name), nil, 0o600))
		}
	}
	free := func() (int64, error) { return s.free, nil }
	maker := &film.Maker{FFmpeg: "/bin/cat", Fonts: "/fonts", Recordings: root, Films: t.TempDir(), Longest: time.Minute, Free: free}
	films := &film.Films{Maker: maker, Log: func(string, string, string) {}}
	t.Cleanup(films.StopAll)
	mark := func() (string, error) { return "mark", nil }
	s.api = &API{Secret: secret, Version: "1.2.3", Films: films, Free: free, Mark: mark, RecordingsMark: func() (string, error) { return "other", nil }}
	s.server = s.api.Handler()
	if err != nil {
		t.Fatal(err)
	}
	return s
}

func (s *stage) expect(method, path, body string, code int, part string) {
	s.t.Helper()
	if got, text := s.call(method, path, "Bearer "+secret, body); got != code || !strings.Contains(text, part) {
		s.t.Errorf("%s %s: %d %s, want %d and %s", method, path, got, text, code, part)
	}
}

func (s *stage) call(method, path, given, body string) (int, string) {
	r := httptest.NewRequest(method, path, strings.NewReader(body))
	if given != "" {
		r.Header.Set("Authorization", given)
	}
	w := httptest.NewRecorder()
	s.server.ServeHTTP(w, r)
	return w.Code, strings.TrimSpace(w.Body.String())
}

func TestTheSecret(t *testing.T) {
	s := newStage(t)
	for _, given := range []string{"", "Bearer", "Bearer ", "Bearer " + secret + "x", secret, "Basic " + secret} {
		for _, path := range []string{"/health", "/films/" + name, "/anything"} {
			if code, body := s.call("GET", path, given, ""); code != http.StatusUnauthorized || body != `{"error":"secret"}` {
				t.Errorf("%q at %s: %d %s", given, path, code, body)
			}
		}
	}
	if code, body := s.call("GET", "/health/live", "", ""); code != http.StatusOK || body != "" {
		t.Errorf("the look of Docker: %d %s", code, body)
	}
	s.api.Secret = ""
	s.server = s.api.Handler()
	if code, _ := s.call("GET", "/health", "Bearer ", ""); code != http.StatusUnauthorized {
		t.Error("an empty secret opens the door")
	}
}

func TestTheRefusals(t *testing.T) {
	s := newStage(t)
	path := "/films/" + name
	s.expect("PUT", path, "no", http.StatusBadRequest, `"json"`)
	s.expect("PUT", path, `{"version":"1"}`, http.StatusUnprocessableEntity, `"field"`)
	s.expect("PUT", path, `{"version":1,"more":1}`, http.StatusUnprocessableEntity, `"field"`)
	s.expect("PUT", path, `{"version":9}`, http.StatusUnprocessableEntity, `"version"`)
	s.expect("PUT", path, strings.Repeat(" ", largestOrder)+s.order, http.StatusRequestEntityTooLarge, `"size"`)
	s.expect("PUT", "/films/short", s.order, http.StatusUnprocessableEntity, `"field"`)
	s.expect("PUT", path, strings.Replace(s.order, "t1-1", "t77-1", 1), http.StatusUnprocessableEntity, `"file"`)
	s.free = 5
	s.expect("PUT", path, s.order, http.StatusInsufficientStorage, `"space"`)
	s.expect("GET", path, "", http.StatusNotFound, `"unknown"`)
	s.expect("POST", path, "", http.StatusMethodNotAllowed, "")
}

func TestAFilm(t *testing.T) {
	s := newStage(t)
	path := "/films/" + name
	s.expect("GET", "/health", "", http.StatusOK, `{"version":"1.2.3","order_version":1,"free_bytes":1099511627776,"busy":"","disk_mark":"mark","recordings_mark":"other"}`)
	// Its files are empty, so nothing can be made of it
	s.expect("PUT", path, s.order, http.StatusCreated, `{"state":"making","done_ms":0,"length_ms":0}`)
	for range 100 {
		if _, body := s.call("GET", path, "Bearer "+secret, ""); !strings.Contains(body, "making") {
			break
		}
		time.Sleep(20 * time.Millisecond)
	}
	s.expect("GET", path, "", http.StatusOK, `{"state":"failed","code":"empty","done_ms":0,"length_ms":0}`)
	s.expect("DELETE", path, "", http.StatusNoContent, "")
	s.expect("GET", path, "", http.StatusNotFound, `"unknown"`)
	s.expect("DELETE", path, "", http.StatusNoContent, "")
	s.api.Mark = func() (string, error) { return "", os.ErrPermission }
	s.expect("GET", "/health", "", http.StatusInternalServerError, `"disk"`)
}

// hangs makes that a film with this name is never ready.
func (s *stage) hangs(name string) {
	s.t.Helper()
	t := s.t
	hangs := filepath.Join(t.TempDir(), "hangs.sh")
	if err := os.WriteFile(hangs, []byte("#!/bin/bash\nwhile :; do read -t 1 <> <(:); done\n"), 0o700); err != nil {
		t.Fatal(err)
	}
	s.api.Films.Maker.FFmpeg = hangs
	// One sound that has a packet, so that FFmpeg is asked
	path := filepath.Join(s.api.Films.Maker.Recordings, "abcdefghij0123456789", "t1-1.mkv")
	if err := os.Remove(path); err != nil {
		t.Fatal(err)
	}
	sound, err := matroska.Create(path, codec.Format{Codec: codec.Opus})
	if err = errors.Join(err, sound.Add(1000, true, []byte{0}), sound.Close()); err != nil {
		t.Fatal(err)
	}
	s.expect("PUT", "/films/"+name, s.order, http.StatusCreated, "making")
}

// While one film is made, the answer to an order for another one says which.
func TestBusy(t *testing.T) {
	s := newStage(t)
	s.hangs(name)
	s.expect("PUT", "/films/"+name, s.order, http.StatusOK, "making")
	s.expect("PUT", "/films/film000000000000000b", s.order, http.StatusConflict, `{"error":"busy","film":"`+name+`"}`)
	s.expect("GET", "/health", "", http.StatusOK, `"busy":"`+name+`"`)
	s.expect("DELETE", "/films/"+name, "", http.StatusNoContent, "")
	s.expect("GET", "/health", "", http.StatusOK, `"busy":""`)
}

// The application reads these answers from the contract too.
func TestTheRefusalsOfTheContract(t *testing.T) {
	happens := map[int]func(*stage){
		http.StatusConflict:            func(s *stage) { s.hangs("film000000000000000b") },
		http.StatusInsufficientStorage: func(s *stage) { s.free = 5 },
		http.StatusNotFound:            func(*stage) {},
	}
	all := readContract(t).Refusals
	if len(all) != len(happens) {
		t.Fatalf("the contract has %d refusals, and this test knows %d", len(all), len(happens))
	}
	for _, one := range all {
		s := newStage(t)
		happens[one.Status](s)
		var want bytes.Buffer
		if err := json.Compact(&want, one.Body); err != nil {
			t.Fatal(err)
		}
		if code, body := s.call(one.Call, "/films/"+name, "Bearer "+secret, s.order); code != one.Status || body != want.String() {
			t.Errorf("%s: %d %s, want %d %s", one.What, code, body, one.Status, want.String())
		}
	}
}
