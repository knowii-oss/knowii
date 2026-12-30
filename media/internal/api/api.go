// Package api is what the application asks of the recorder: start, people, store, state, stop, health. It is JSON over HTTP on the internal
// network, with one shared secret. The page documentation/architecture/recorder.md describes it.
package api

import (
	"crypto/sha256"
	"crypto/subtle"
	"encoding/json"
	"errors"
	"net/http"
	"regexp"
	"strings"
	"time"

	"github.com/knowii-oss/knowii/media/internal/recording"
)

const (
	largestBody  = 16 << 10
	largestList  = 64 << 10
	longestToken = 8 << 10
	longestHours = 24
	mostPeople   = 200 // connections: a room holds 100 people, and somebody can be in it with the old one and the new one
	mostScreens  = 4
)

var (
	idPattern   = regexp.MustCompile(`^[a-z0-9]{10,40}$`)
	namePattern = regexp.MustCompile(`^[A-Za-z0-9_-]{1,64}$`) // of a connection, a person and a shared screen
)

// API answers the application.
type API struct {
	Secret  string
	Version string
	Set     *recording.Set
	Free    func() (int64, error)
	Mark    func() (string, error)
}

type health struct {
	Version     string `json:"version"`
	ListVersion int    `json:"list_version"`
	FreeBytes   int64  `json:"free_bytes"`
	Running     int    `json:"running"`
	DiskMark    string `json:"disk_mark"`
}

// Handler gives the routes. Only the look of Docker needs no secret, and it gives nothing.
func (a *API) Handler() http.Handler {
	calls := http.NewServeMux()
	calls.HandleFunc("POST /recordings/{id}/start", a.start)
	calls.HandleFunc("PUT /recordings/{id}/people", a.people)
	calls.HandleFunc("POST /recordings/{id}/store", a.store)
	calls.HandleFunc("POST /recordings/{id}/stop", a.stop)
	calls.HandleFunc("GET /recordings/{id}", a.state)
	calls.HandleFunc("GET /health", a.health)

	all := http.NewServeMux()
	all.HandleFunc("GET /health/live", func(http.ResponseWriter, *http.Request) {})
	all.HandleFunc("/", func(w http.ResponseWriter, r *http.Request) {
		if !a.allowed(r) {
			fail(w, http.StatusUnauthorized, "secret")
			return
		}
		largest := int64(largestBody)
		if r.Method == http.MethodPut {
			largest = largestList
		}
		r.Body = http.MaxBytesReader(w, r.Body, largest)
		calls.ServeHTTP(w, r)
	})
	return all
}

func (a *API) allowed(r *http.Request) bool {
	given, ok := strings.CutPrefix(r.Header.Get("Authorization"), "Bearer ")
	x, y := sha256.Sum256([]byte(given)), sha256.Sum256([]byte(a.Secret))
	return ok && a.Secret != "" && subtle.ConstantTimeCompare(x[:], y[:]) == 1
}

func answer(w http.ResponseWriter, code int, body any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(code)
	_ = json.NewEncoder(w).Encode(body)
}

// fail answers with a word: never with what the call said.
func fail(w http.ResponseWriter, code int, word string) {
	answer(w, code, map[string]string{"error": word})
}

// read takes the body of a call, or answers what is wrong with it. A field that it does not know is wrong: it could be a limit.
func read(w http.ResponseWriter, r *http.Request, in any) bool {
	from := json.NewDecoder(r.Body)
	from.DisallowUnknownFields()
	err := from.Decode(in)
	var kind *json.UnmarshalTypeError
	var size *http.MaxBytesError
	switch {
	case err == nil:
		return true
	case errors.As(err, &size):
		fail(w, http.StatusRequestEntityTooLarge, "size")
	case errors.As(err, &kind), strings.HasPrefix(err.Error(), "json: unknown field"):
		fail(w, http.StatusUnprocessableEntity, "field")
	default:
		fail(w, http.StatusBadRequest, "json")
	}
	return false
}

func (a *API) start(w http.ResponseWriter, r *http.Request) {
	var in struct {
		Token   string `json:"token"`
		MinFree int64  `json:"min_free_bytes"`
		Seconds int64  `json:"max_seconds"`
	}
	if !read(w, r, &in) {
		return
	}
	id := r.PathValue("id")
	if !idPattern.MatchString(id) || in.Token == "" || len(in.Token) > longestToken || in.MinFree < 0 || in.Seconds < 1 || in.Seconds > longestHours*3600 {
		fail(w, http.StatusUnprocessableEntity, "field")
		return
	}
	state, created, err := a.Set.Start(r.Context(), id, in.Token, in.MinFree, time.Duration(in.Seconds)*time.Second)
	switch {
	case errors.Is(err, recording.ErrEnded):
		fail(w, http.StatusConflict, "ended")
	case errors.Is(err, recording.ErrRefused):
		fail(w, http.StatusBadGateway, "refused")
	case errors.Is(err, recording.ErrBusy):
		fail(w, http.StatusServiceUnavailable, "busy")
	case errors.Is(err, recording.ErrNoSpace):
		fail(w, http.StatusInsufficientStorage, "space")
	case err != nil:
		fail(w, http.StatusBadGateway, "unreachable")
	case created:
		answer(w, http.StatusCreated, state)
	default:
		answer(w, http.StatusOK, state)
	}
}

// known gives the recording of a call, or answers that nobody knows it.
func (a *API) known(w http.ResponseWriter, r *http.Request) *recording.Recording {
	found, err := a.Set.Get(r.PathValue("id"))
	if err != nil {
		fail(w, http.StatusNotFound, "unknown")
		return nil
	}
	return found
}

// people takes the list of who may be stored. Every answer but 400, 413 and 422 says that this list, or a newer one, counts now.
func (a *API) people(w http.ResponseWriter, r *http.Request) {
	var in struct {
		Number int64 `json:"number"`
		People []struct {
			Session    string   `json:"session"`
			Person     string   `json:"person"`
			Microphone bool     `json:"microphone"`
			Camera     bool     `json:"camera"`
			Screens    []string `json:"screens"`
		} `json:"people"`
	}
	if !read(w, r, &in) {
		return
	}
	next := recording.Allowed{Number: in.Number, People: map[string]recording.Allow{}}
	good := in.Number > 0 && in.People != nil && len(in.People) <= mostPeople
	for _, p := range in.People {
		_, twice := next.People[p.Session]
		good = good && !twice && namePattern.MatchString(p.Session) && namePattern.MatchString(p.Person) && len(p.Screens) <= mostScreens
		for _, screen := range p.Screens {
			good = good && namePattern.MatchString(screen)
		}
		next.People[p.Session] = recording.Allow{Person: p.Person, Microphone: p.Microphone, Camera: p.Camera, Screens: p.Screens}
	}
	if !good {
		fail(w, http.StatusUnprocessableEntity, "field")
		return
	}
	found, err := a.Set.Find(r.PathValue("id")) // it does not wait until the recorder is in the room
	if err != nil {
		fail(w, http.StatusNotFound, "unknown")
		return
	}
	if err := found.Allow(next); err != nil {
		fail(w, http.StatusConflict, err.Error())
		return
	}
	answer(w, http.StatusOK, map[string]int64{"number": in.Number})
}

func (a *API) store(w http.ResponseWriter, r *http.Request) {
	in := struct {
		List int64 `json:"list"`
	}{-1}
	if !read(w, r, &in) {
		return
	}
	if in.List < 0 {
		fail(w, http.StatusUnprocessableEntity, "field")
		return
	}
	found := a.known(w, r)
	if found == nil {
		return
	}
	if err := found.Store(in.List); err != nil {
		fail(w, http.StatusConflict, err.Error())
		return
	}
	answer(w, http.StatusOK, found.State())
}

func (a *API) state(w http.ResponseWriter, r *http.Request) {
	if found := a.known(w, r); found != nil {
		answer(w, http.StatusOK, found.State())
	}
}

func (a *API) stop(w http.ResponseWriter, r *http.Request) {
	if found := a.known(w, r); found != nil {
		answer(w, http.StatusOK, found.Stop(recording.Asked))
	}
}

func (a *API) health(w http.ResponseWriter, _ *http.Request) {
	free, err := a.Free()
	mark, noMark := a.Mark()
	if err != nil || noMark != nil {
		fail(w, http.StatusInternalServerError, "disk")
		return
	}
	answer(w, http.StatusOK, health{a.Version, recording.ListVersion, free, a.Set.Running(), mark})
}
