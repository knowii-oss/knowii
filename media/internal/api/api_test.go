package api

import (
	"context"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/knowii-oss/knowii/media/internal/recording"
	"github.com/knowii-oss/knowii/media/internal/track"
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
	room   recording.Room // another one than emptyRoom
	enters chan struct{}  // when it is there, the recorder is in the room only after it closes
}

func newStage(t *testing.T) *stage {
	s := &stage{t: t, free: 1 << 40}
	free := func() (int64, error) { return s.free, nil }
	set := &recording.Set{Folder: t.TempDir(), Free: free, Log: func(string, string, string) {},
		Connect: func(_ context.Context, token string, _ recording.Events) (recording.Room, error) {
			s.token = token
			if s.enters != nil {
				<-s.enters
			}
			if s.room != nil {
				return s.room, s.fail
			}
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

	nobody   = `{"number":1,"people":[]}`
	somebody = `{"number":2,"people":[{"session":"PA_a","person":"ann","microphone":true,"camera":false,"screens":["TR_a"]},{"session":"PA_b","person":"ann"}]}`
)

func TestALifeOfARecording(t *testing.T) {
	s := newStage(t)
	path := "/recordings/" + id
	s.expect("GET", path, "", 404, `{"error":"unknown"}`)
	s.expect("POST", path+"/store", `{"list":0}`, 404, "unknown")
	s.expect("PUT", path+"/people", nobody, 404, `{"error":"unknown"}`)
	s.expect("POST", path+"/stop", "", 404, "unknown")
	s.expect("POST", path+"/start", good, 201, `"state":"ready"`)
	if s.token != "tok" {
		t.Errorf("the token: %q", s.token)
	}
	s.expect("POST", path+"/start", good, 200, `"state":"ready"`)
	s.expect("GET", "/health", "", 200, `"running":1`)
	s.expect("POST", path+"/store", `{"list":1}`, 409, `{"error":"list"}`)
	s.expect("PUT", path+"/people", nobody, 200, `{"number":1}`)
	s.expect("POST", path+"/store", `{"list":1}`, 200, `"state":"recording"`)
	s.expect("POST", path+"/store", `{"list":1}`, 200, `"state":"recording"`)
	s.expect("PUT", path+"/people", somebody, 200, `{"number":2}`)
	s.expect("PUT", path+"/people", somebody, 200, `{"number":2}`)
	s.expect("PUT", path+"/people", nobody, 409, `{"error":"newer"}`)
	s.expect("PUT", path+"/people", `{"number":2,"people":[]}`, 409, `{"error":"number"}`)
	s.expect("POST", path+"/start", good, 200, `"state":"recording"`)
	s.expect("GET", path, "", 200, `"people":0,"away":false}`)
	s.expect("POST", path+"/stop", "", 200, `"state":"stopped","why":"asked"`)
	s.expect("POST", path+"/stop", "", 200, `"state":"stopped","why":"asked"`)
	s.expect("GET", path, "", 200, `"why":"asked"`)
	s.expect("POST", path+"/store", `{"list":1}`, 409, "ended")
	s.expect("PUT", path+"/people", nobody, 409, `{"error":"ended"}`)
	s.expect("POST", path+"/start", good, 409, `{"error":"ended"}`)
	s.expect("GET", "/health", "", 200, `{"version":"1.2.3","list_version":1,"free_bytes":1099511627776,"running":0,"disk_mark":"mark"}`)
}

func TestTheSecret(t *testing.T) {
	s := newStage(t)
	calls := [][2]string{{"POST", "/recordings/" + id + "/start"}, {"POST", "/recordings/" + id + "/store"}, {"POST", "/recordings/" + id + "/stop"}, {"PUT", "/recordings/" + id + "/people"}, {"GET", "/recordings/" + id}, {"GET", "/health"}, {"GET", "/other"}}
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

// Entering a room takes seconds, and the answer to a no comes before that.
func TestAListWhileItEnters(t *testing.T) {
	s := newStage(t)
	s.enters = make(chan struct{})
	path := "/recordings/" + id
	started := make(chan struct{})
	go func() {
		s.expect("POST", path+"/start", good, 201, "ready")
		close(started)
	}()
	answered := make(chan struct{})
	go func() {
		for code := 404; code == 404; { // until the call before it is there
			code, _ = s.call("PUT", path+"/people", "Bearer "+secret, somebody)
		}
		s.expect("PUT", path+"/people", nobody, 409, `{"error":"newer"}`)
		close(answered)
	}()
	select {
	case <-answered:
	case <-time.After(5 * time.Second):
		t.Error("the list waits until the recorder is in the room")
	}
	close(s.enters)
	<-started
	<-answered
}

// A list that is not clear changes nothing: the one of before counts.
func TestWrongLists(t *testing.T) {
	s := newStage(t)
	path := "/recordings/" + id
	s.expect("POST", path+"/start", good, 201, "ready")
	s.expect("PUT", path+"/people", somebody, 200, "2")
	one := `{"session":"PA_a","person":"ann"}`
	many := strings.TrimSuffix(strings.Repeat(one+",", 201), ",")
	for body, code := range map[string]int{
		"":                           400,
		`{"number":3,"people":[]`:    400,
		`{}`:                         422,
		`{"number":3}`:               422,
		`{"number":3,"people":null}`: 422,
		`{"people":[]}`:              422,
		`{"number":0,"people":[]}`:   422,
		`{"number":-1,"people":[]}`:  422,
		`{"number":"3","people":[]}`: 422,
		`{"number":3,"people":[` + one + `,` + one + `]}`:                              422,
		`{"number":3,"people":[{"session":"PA_a"}]}`:                                   422,
		`{"number":3,"people":[{"person":"ann"}]}`:                                     422,
		`{"number":3,"people":[{"session":"a b","person":"ann"}]}`:                     422,
		`{"number":3,"people":[{"session":"PA_a","person":"ann","voice":true}]}`:       422,
		`{"number":3,"people":[{"session":"PA_a","person":"ann","screens":[""]}]}`:     422,
		`{"number":3,"people":[{"session":"PA_a","person":"ann","microphone":"yes"}]}`: 422,
		`{"number":3,"people":[` + many + `]}`:                                         422,
		`{"number":3,"people":[],"more":"` + strings.Repeat("x", 70000) + `"}`:         413,
	} {
		s.expect("PUT", path+"/people", body, code, `{"error":"`)
	}
	for _, body := range []string{"", `{}`, `{"list":-1}`, `{"list":"1"}`} {
		if code, text := s.call("POST", path+"/store", "Bearer "+secret, body); code != 400 && code != 422 {
			t.Errorf("store %q: %d %s", body, code, text)
		}
	}
	s.expect("GET", path, "", 200, "ready")
	s.expect("PUT", path+"/people", somebody, 200, "2")
	full := make([]string, 200)
	for i := range full {
		full[i] = fmt.Sprintf(`{"session":"PA_%060d","person":"%040d","microphone":true,"camera":true,"screens":["TR_abcdefghijkl","TR_mnopqrstuvwx"]}`, i, i)
	}
	s.expect("PUT", path+"/people", `{"number":3,"people":[`+strings.Join(full, ",")+`]}`, 200, "3")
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

// fullRoom has Ann with all that a person can send, and keeps what the recorder asks for.
type fullRoom struct {
	emptyRoom
	mu    sync.Mutex
	asked []string
}

func (f *fullRoom) People() []recording.Person {
	return []recording.Person{{Session: "PA_a", ID: "ann", Offers: []recording.Offer{
		{ID: "TR_mic", Kind: track.Microphone}, {ID: "TR_cam", Kind: track.Camera}, {ID: "TR_scr", Kind: track.Screen}, {ID: "TR_snd", Kind: track.ScreenSound},
	}}}
}

func (f *fullRoom) Want(_, offer string, yes bool) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if yes {
		f.asked = append(f.asked, offer)
	}
}

// Each word of an entry lets the recorder store that source, and no other one.
func TestEachWordOfAnEntry(t *testing.T) {
	for entry, want := range map[string][]string{
		`"microphone":true`:             {"TR_mic"},
		`"camera":true`:                 {"TR_cam"},
		`"screens":["TR_scr"]`:          {"TR_scr"},
		`"screens":["TR_scr","TR_snd"]`: {"TR_scr", "TR_snd"},
		`"microphone":false`:            nil,
	} {
		s, room := newStage(t), &fullRoom{}
		s.room = room
		path := "/recordings/" + id
		s.expect("POST", path+"/start", good, 201, "ready")
		s.expect("POST", path+"/store", `{"list":0}`, 200, "recording")
		s.expect("PUT", path+"/people", `{"number":1,"people":[{"session":"PA_a","person":"ann",`+entry+`}]}`, 200, "1")
		if !slices.Equal(room.asked, want) {
			t.Errorf("%s: %v, want %v", entry, room.asked, want)
		}
	}
}

func TestAListHasLimits(t *testing.T) {
	s := newStage(t)
	path := "/recordings/" + id
	s.expect("POST", path+"/start", good, 201, "ready")
	people := make([]string, 201)
	for i := range people {
		people[i] = fmt.Sprintf(`{"session":"PA_%d","person":"ann"}`, i)
	}
	s.expect("PUT", path+"/people", `{"number":1,"people":[`+strings.Join(people, ",")+`]}`, 422, "field")
	s.expect("PUT", path+"/people", `{"number":1,"people":[{"session":"PA_a","person":"ann","screens":["a","b","c","d","e"]}]}`, 422, "field")
	s.expect("PUT", path+"/people", `{"number":1,"people":[`+strings.Join(people[:200], ",")+`]}`, 200, "1")
}
