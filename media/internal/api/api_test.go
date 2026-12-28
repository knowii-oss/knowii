package api

import (
	"context"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"testing"

	"github.com/knowii-oss/knowii/media/internal/recording"
)

const secret = "a-secret-of-this-test-that-is-long-enough"

type emptyRoom struct{}

func (emptyRoom) People() []recording.Person { return nil }
func (emptyRoom) Want(string, string, bool)  {}
func (emptyRoom) Leave()                     {}

type stage struct {
	t      *testing.T
	server http.Handler
	api    *API
	fail   error
	free   int64
	token  string
}

func newStage(t *testing.T) *stage {
	s := &stage{t: t, free: 1 << 40}
	free := func() (int64, error) { return s.free, nil }
	set := &recording.Set{Folder: t.TempDir(), Free: free, Log: func(string, string, string) {},
		Connect: func(_ context.Context, token string, _ recording.Events) (recording.Room, error) {
			s.token = token
			return emptyRoom{}, s.fail
		}}
	t.Cleanup(func() { set.StopAll(recording.Shutdown) })
	s.api = &API{Secret: secret, Version: "1.2.3", Set: set, Free: free, Mark: func() (string, error) { return "mark", nil }}
	s.server = s.api.Handler()
	return s
}

func (s *stage) call(method, path, given, body string) (int, string) {
	s.t.Helper()
	r := httptest.NewRequest(method, path, strings.NewReader(body))
	if given != "" {
		r.Header.Set("Authorization", given)
	}
	w := httptest.NewRecorder()
	s.server.ServeHTTP(w, r)
	return w.Code, strings.TrimSpace(w.Body.String())
}

func (s *stage) expect(method, path, body string, code int, part string) {
	s.t.Helper()
	if got, text := s.call(method, path, "Bearer "+secret, body); got != code || !strings.Contains(text, part) {
		s.t.Errorf("%s %s: %d %s, want %d and %s", method, path, got, text, code, part)
	}
}

const (
	id   = "abcdefghij0123456789"
	good = `{"token":"tok","min_free_bytes":1000,"max_seconds":14400}`
)

func TestALifeOfARecording(t *testing.T) {
	s := newStage(t)
	path := "/recordings/" + id
	s.expect("GET", path, "", 404, `{"error":"unknown"}`)
	s.expect("POST", path+"/store", "", 404, "unknown")
	s.expect("POST", path+"/stop", "", 404, "unknown")
	s.expect("POST", path+"/start", good, 201, `"state":"ready"`)
	if s.token != "tok" {
		t.Errorf("the token: %q", s.token)
	}
	s.expect("POST", path+"/start", good, 200, `"state":"ready"`)
	s.expect("GET", "/health", "", 200, `"running":1`)
	s.expect("POST", path+"/store", "", 200, `"state":"recording"`)
	s.expect("POST", path+"/store", "", 200, `"state":"recording"`)
	s.expect("POST", path+"/start", good, 200, `"state":"recording"`)
	s.expect("GET", path, "", 200, `"people":0,"away":false,"left_out":false`)
	s.expect("POST", path+"/stop", "", 200, `"state":"stopped","why":"asked"`)
	s.expect("POST", path+"/stop", "", 200, `"state":"stopped","why":"asked"`)
	s.expect("GET", path, "", 200, `"why":"asked"`)
	s.expect("POST", path+"/store", "", 409, "ended")
	s.expect("POST", path+"/start", good, 409, `{"error":"ended"}`)
	s.expect("GET", "/health", "", 200, `{"version":"1.2.3","list_version":1,"free_bytes":1099511627776,"running":0,"disk_mark":"mark"}`)
}

func TestTheSecret(t *testing.T) {
	s := newStage(t)
	calls := [][2]string{{"POST", "/recordings/" + id + "/start"}, {"POST", "/recordings/" + id + "/store"}, {"POST", "/recordings/" + id + "/stop"}, {"GET", "/recordings/" + id}, {"GET", "/health"}, {"GET", "/other"}}
	for _, given := range []string{"", "Bearer", "Bearer ", "Bearer " + secret + "x", "Bearer " + secret[1:], "Basic " + secret, secret} {
		for _, c := range calls {
			if code, text := s.call(c[0], c[1], given, good); code != 401 || text != `{"error":"secret"}` {
				t.Errorf("%q %v: %d %s", given, c, code, text)
			}
		}
	}
	if code, text := s.call("GET", "/health/live", "", ""); code != 200 || text != "" {
		t.Errorf("the look of Docker: %d %q", code, text)
	}
	if s.token != "" {
		t.Error("somebody without the secret started a recording")
	}
	s.api.Secret = ""
	if code, _ := s.call("GET", "/health", "Bearer ", ""); code != 401 {
		t.Error("an empty secret opens the recorder")
	}
}

func TestWrongCalls(t *testing.T) {
	s := newStage(t)
	path := "/recordings/" + id + "/start"
	for body, code := range map[string]int{
		"":                400,
		"token=tok":       400,
		`{"token":"tok"`:  400,
		`{"token":5}`:     422,
		`{}`:              422,
		`{"token":"tok"}`: 422,
		`{"token":"","min_free_bytes":1,"max_seconds":1}`:                                   422,
		`{"token":"tok","min_free_bytes":-1,"max_seconds":1}`:                               422,
		`{"token":"tok","min_free_bytes":1,"max_seconds":0}`:                                422,
		`{"token":"tok","min_free_bytes":1,"max_seconds":86401}`:                            422,
		`{"token":"` + strings.Repeat("x", 9000) + `","min_free_bytes":1,"max_seconds":1}`:  422,
		`{"token":"` + strings.Repeat("x", 17000) + `","min_free_bytes":1,"max_seconds":1}`: 413,
	} {
		s.expect("POST", path, body, code, `{"error":"`)
	}
	for _, id := range []string{"short", "UPPERCASE0123", "with-a-line-0123", "%2e%2e%2f%2e%2e%2fetc", strings.Repeat("a", 41)} {
		s.expect("POST", "/recordings/"+id+"/start", good, 422, "field")
	}
	s.expect("GET", "/recordings/"+id+"/start", "", 405, "")
	s.expect("GET", "/other", "", 404, "")
	if s.token != "" {
		t.Error("a wrong call entered a room")
	}
}

func TestARoomThatDoesNotOpen(t *testing.T) {
	s := newStage(t)
	path := "/recordings/" + id + "/start"
	s.fail = recording.ErrRefused
	s.expect("POST", path, good, 502, `{"error":"refused"}`)
	s.fail = recording.ErrUnreachable
	s.expect("POST", path, good, 502, `{"error":"unreachable"}`)
	s.fail = os.ErrInvalid
	s.expect("POST", path, good, 502, `{"error":"unreachable"}`)
	s.fail, s.free = nil, 999
	s.expect("POST", path, good, 507, `{"error":"space"}`)
	s.free = 1000
	for _, more := range []string{"1", "2", "3", "4"} {
		s.expect("POST", "/recordings/"+id+more+"/start", good, 201, "ready")
	}
	s.expect("POST", path, good, 503, `{"error":"busy"}`)
}

func TestTheHealthOfADiskThatIsAway(t *testing.T) {
	s := newStage(t)
	s.api.Mark = func() (string, error) { return "", os.ErrPermission }
	s.expect("GET", "/health", "", 500, `{"error":"disk"}`)
}
