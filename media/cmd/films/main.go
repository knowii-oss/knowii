// The film maker: it makes the film of a recorded session from the files of the recorder (#1939). It decides nothing about who may be
// in it: the application says that, file by file. It has no way out of its network, and it cannot write the recordings. The page
// documentation/architecture/film-maker.md says more.
package main

import (
	"context"
	"fmt"
	"log/slog"
	"os"
	"os/signal"
	"path/filepath"
	"syscall"
	"time"

	"github.com/knowii-oss/knowii/media"
	"github.com/knowii-oss/knowii/media/internal/disk"
	"github.com/knowii-oss/knowii/media/internal/film"
	"github.com/knowii-oss/knowii/media/internal/filmapi"
	"github.com/knowii-oss/knowii/media/internal/web"
)

const (
	address      = ":8091"
	longestPiece = 5 * time.Minute // for a minute of the film at most
)

func main() {
	if err := toItself(); err != nil {
		fmt.Fprintln(os.Stderr, "The film maker cannot keep its settings to itself:", err)
		os.Exit(1)
	}
	if len(os.Args) == 2 && os.Args[1] == "health" {
		os.Exit(web.Look("http://127.0.0.1" + address + "/health/live"))
	}
	if err := run(); err != nil {
		fmt.Fprintln(os.Stderr, "The film maker does not start:", err)
		os.Exit(1)
	}
}

// toItself keeps the settings of this program to itself: no other program of the container, and so no FFmpeg, looks into it.
func toItself() error {
	if _, _, err := syscall.RawSyscall6(syscall.SYS_PRCTL, syscall.PR_SET_DUMPABLE, 0, 0, 0, 0, 0); err != 0 {
		return err
	}
	return nil
}

type settings struct{ secret, recordings, films string }

func read(get func(string) string) (settings, error) {
	s := settings{get("FILMS_SECRET"), get("MEDIA_FOLDER"), get("FILMS_FOLDER")}
	if s.recordings == "" {
		s.recordings = "/media-work"
	}
	if s.films == "" {
		s.films = "/media-films"
	}
	if len(s.secret) < web.ShortestSecret {
		return s, fmt.Errorf("FILMS_SECRET needs %d characters or more", web.ShortestSecret)
	}
	return s, nil
}

func run() error {
	s, err := read(os.Getenv)
	if err != nil {
		return err
	}
	if _, err := disk.Mark(s.films); err != nil {
		return fmt.Errorf("nothing can be written in %s", s.films)
	}
	free := func() (int64, error) { return disk.Free(s.films) }
	maker := &film.Maker{
		Version: media.Version(), FFmpeg: "/ffmpeg", Fonts: "/fonts", Recordings: filepath.Join(s.recordings, "recordings"), Films: s.films, Longest: longestPiece, Free: free,
	}
	if err := maker.Ready(); err != nil {
		return fmt.Errorf("a font cannot be read: %w", err)
	}
	if err := maker.Sweep(); err != nil {
		return fmt.Errorf("nothing can be deleted in %s", s.films)
	}
	out := slog.New(slog.NewJSONHandler(os.Stdout, nil))
	films := &film.Films{Maker: maker, Log: func(name, act, cause string, why film.Failure) {
		line := []any{"film", name, "cause", cause}
		if why != (film.Failure{}) {
			line = append(line, "step", why.Step, "end", why.End, "said", why.Said)
		}
		out.Info(act, line...)
	}}
	calls := &filmapi.API{
		Secret: s.secret, Version: media.Version(), Films: films, Free: free,
		Mark:           func() (string, error) { return disk.Mark(s.films) },
		RecordingsMark: func() (string, error) { return disk.ReadMark(s.recordings) },
	}
	server := web.Server(address, calls.Handler())
	stop, cancel := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	defer cancel()
	failed := make(chan error, 1)
	go func() { failed <- server.ListenAndServe() }()
	out.Info("ready", "version", media.Version())
	select {
	case err := <-failed:
		return err
	case <-stop.Done():
	}
	end, cancelEnd := context.WithTimeout(context.Background(), time.Second)
	defer cancelEnd()
	_ = server.Shutdown(end)
	films.StopAll() // the pieces stay
	out.Info("end")
	return nil
}
