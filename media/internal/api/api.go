// Package api is what the application asks of the recorder: start, store, state, stop, health. It is JSON over HTTP on the internal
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
	longestToken = 8 << 10
	longestHours = 24
)

var idPattern = regexp.MustCompile(`^[a-z0-9]{10,40}$`)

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
		r.Body = http.MaxBytesReader(w, r.Body, largestBody)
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

func fail(w http.ResponseWriter, code int, word string) {
	answer(w, code, map[string]string{"error": word})
}

func (a *API) start(w http.ResponseWriter, r *http.Request) {
	var in struct {
		Token   string `json:"token"`
		MinFree int64  `json:"min_free_bytes"`
		Seconds int64  `json:"max_seconds"`
	}
	if err := json.NewDecoder(r.Body).Decode(&in); err != nil {
		var kind *json.UnmarshalTypeError
		var size *http.MaxBytesError
		switch {
		case errors.As(err, &size):
			fail(w, http.StatusRequestEntityTooLarge, "size")
		case errors.As(err, &kind):
			fail(w, http.StatusUnprocessableEntity, "field")
		default:
			fail(w, http.StatusBadRequest, "json")
		}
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

func (a *API) store(w http.ResponseWriter, r *http.Request) {
	found := a.known(w, r)
	if found == nil {
		return
	}
	if found.Store() != nil {
		fail(w, http.StatusConflict, "ended")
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
