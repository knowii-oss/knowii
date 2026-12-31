// Package web is what the programs of this folder share about the calls of the application: JSON over HTTP on the internal network, one
// shared secret, and refusals of one word.
package web

import (
	"crypto/sha256"
	"crypto/subtle"
	"encoding/json"
	"errors"
	"io"
	"log"
	"net/http"
	"strings"
	"time"
)

// ShortestSecret is what the secret of a program needs, in characters.
const ShortestSecret = 32

// Guard lets a call through that has the secret, with a body of largest bytes at most. Only the look of Docker needs no secret, and it gives
// nothing.
func Guard(secret string, largest func(*http.Request) int64, calls http.Handler) http.Handler {
	all := http.NewServeMux()
	all.HandleFunc("GET /health/live", func(http.ResponseWriter, *http.Request) {})
	all.HandleFunc("/", func(w http.ResponseWriter, r *http.Request) {
		if !allowed(secret, r) {
			Fail(w, http.StatusUnauthorized, "secret")
			return
		}
		r.Body = http.MaxBytesReader(w, r.Body, largest(r))
		calls.ServeHTTP(w, r)
	})
	return all
}

func allowed(secret string, r *http.Request) bool {
	given, ok := strings.CutPrefix(r.Header.Get("Authorization"), "Bearer ")
	x, y := sha256.Sum256([]byte(given)), sha256.Sum256([]byte(secret))
	return ok && secret != "" && subtle.ConstantTimeCompare(x[:], y[:]) == 1
}

// Answer writes a body as JSON.
func Answer(w http.ResponseWriter, code int, body any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(code)
	_ = json.NewEncoder(w).Encode(body)
}

// Fail answers with a word: never with what the call said.
func Fail(w http.ResponseWriter, code int, word string) {
	Answer(w, code, map[string]string{"error": word})
}

// Read takes the body of a call, or answers what is wrong with it. A field that it does not know is wrong: it could be a limit.
func Read(w http.ResponseWriter, r *http.Request, in any) bool {
	from := json.NewDecoder(r.Body)
	from.DisallowUnknownFields()
	err := from.Decode(in)
	var kind *json.UnmarshalTypeError
	var size *http.MaxBytesError
	switch {
	case err == nil:
		return true
	case errors.As(err, &size):
		Fail(w, http.StatusRequestEntityTooLarge, "size")
	case errors.As(err, &kind), strings.HasPrefix(err.Error(), "json: unknown field"):
		Fail(w, http.StatusUnprocessableEntity, "field")
	default:
		Fail(w, http.StatusBadRequest, "json")
	}
	return false
}

// Server gives a server with the limits that all have.
func Server(address string, calls http.Handler) *http.Server {
	return &http.Server{
		Addr: address, Handler: calls, ErrorLog: log.New(io.Discard, "", 0),
		ReadHeaderTimeout: 5 * time.Second, ReadTimeout: 10 * time.Second, WriteTimeout: 30 * time.Second, IdleTimeout: time.Minute, MaxHeaderBytes: 16 << 10,
	}
}

// Look is the health check of a container, which has no other program. It gives the status of the program.
func Look(url string) int {
	client := http.Client{Timeout: 3 * time.Second}
	answer, err := client.Get(url)
	if err != nil {
		return 1
	}
	defer answer.Body.Close()
	if answer.StatusCode != http.StatusOK {
		return 1
	}
	return 0
}
