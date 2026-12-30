// Package filmapi is what the application asks of the film maker: make a film, how is it, stop, health. The page
// documentation/architecture/film-maker.md describes it.
package filmapi

import (
	"errors"
	"net/http"

	"github.com/knowii-oss/knowii/media/internal/film"
	"github.com/knowii-oss/knowii/media/internal/web"
)

const (
	largestBody  = 16 << 10
	largestOrder = 4 << 20 // five hours, a hundred people
)

// API answers the application.
type API struct {
	Secret         string
	Version        string
	Films          *film.Films
	Free           func() (int64, error)
	Mark           func() (string, error) // of the volume of the films
	RecordingsMark func() (string, error) // of the one of the recorder
}

type health struct {
	Version        string `json:"version"`
	OrderVersion   int    `json:"order_version"`
	FreeBytes      int64  `json:"free_bytes"`
	Busy           string `json:"busy"` // the film that is made now
	DiskMark       string `json:"disk_mark"`
	RecordingsMark string `json:"recordings_mark"`
}

// Handler gives the routes.
func (a *API) Handler() http.Handler {
	calls := http.NewServeMux()
	calls.HandleFunc("PUT /films/{name}", a.make)
	calls.HandleFunc("GET /films/{name}", a.state)
	calls.HandleFunc("DELETE /films/{name}", a.stop)
	calls.HandleFunc("GET /health", a.health)
	return web.Guard(a.Secret, func(r *http.Request) int64 {
		if r.Method == http.MethodPut {
			return largestOrder
		}
		return largestBody
	}, calls)
}

func (a *API) make(w http.ResponseWriter, r *http.Request) {
	var order film.Order
	if !web.Read(w, r, &order) {
		return
	}
	state, created, err := a.Films.Start(r.PathValue("name"), order)
	var busy film.BusyError
	switch {
	case errors.As(err, &busy):
		web.Answer(w, http.StatusConflict, map[string]string{"error": "busy", "film": busy.Name})
	case errors.Is(err, film.ErrNoSpace):
		web.Fail(w, http.StatusInsufficientStorage, err.Error())
	case errors.Is(err, film.ErrField), errors.Is(err, film.ErrVersion), errors.Is(err, film.ErrMissing):
		web.Fail(w, http.StatusUnprocessableEntity, err.Error())
	case err != nil:
		web.Fail(w, http.StatusInternalServerError, "unknown")
	case created:
		web.Answer(w, http.StatusCreated, state)
	default:
		web.Answer(w, http.StatusOK, state)
	}
}

func (a *API) state(w http.ResponseWriter, r *http.Request) {
	state, err := a.Films.Get(r.PathValue("name"))
	if err != nil {
		web.Fail(w, http.StatusNotFound, "unknown")
		return
	}
	web.Answer(w, http.StatusOK, state)
}

func (a *API) stop(w http.ResponseWriter, r *http.Request) {
	a.Films.Stop(r.PathValue("name"))
	w.WriteHeader(http.StatusNoContent)
}

func (a *API) health(w http.ResponseWriter, _ *http.Request) {
	free, err := a.Free()
	mark, noMark := a.Mark()
	recordings, noRecordings := a.RecordingsMark()
	if errors.Join(err, noMark, noRecordings) != nil {
		web.Fail(w, http.StatusInternalServerError, "disk")
		return
	}
	web.Answer(w, http.StatusOK, health{a.Version, film.OrderVersion, free, a.Films.Busy(), mark, recordings})
}
