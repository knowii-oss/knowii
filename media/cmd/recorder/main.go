// The recorder of the live rooms: it joins a room as a hidden participant and stores the people who said yes. It decides nothing by
// itself: the application starts it, tells it to store, and stops it. The page documentation/architecture/recorder.md says more.
package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"log"
	"log/slog"
	"net/http"
	"os"
	"os/signal"
	"path/filepath"
	"syscall"
	"time"

	"github.com/knowii-oss/knowii/media"
	"github.com/knowii-oss/knowii/media/internal/api"
	"github.com/knowii-oss/knowii/media/internal/disk"
	"github.com/knowii-oss/knowii/media/internal/recording"
	"github.com/knowii-oss/knowii/media/internal/room"
)

const (
	address        = ":8090"
	shortestSecret = 32
)

func main() {
	if len(os.Args) == 2 && os.Args[1] == "health" {
		os.Exit(look("http://127.0.0.1" + address + "/health/live"))
	}
	if err := run(); err != nil {
		fmt.Fprintln(os.Stderr, "The recorder does not start:", err)
		os.Exit(1)
	}
}

// look is the health check of the container, which has no other program.
func look(url string) int {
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

type settings struct{ secret, server, folder string }

func read(get func(string) string) (settings, error) {
	s := settings{secret: get("MEDIA_SECRET"), server: get("MEDIA_SERVER_URL"), folder: get("MEDIA_FOLDER")}
	if s.folder == "" {
		s.folder = "/media-work"
	}
	if len(s.secret) < shortestSecret {
		return s, fmt.Errorf("MEDIA_SECRET needs %d characters or more", shortestSecret)
	}
	if s.server == "" {
		return s, errors.New("MEDIA_SERVER_URL is empty")
	}
	return s, nil
}

func run() error {
	s, err := read(os.Getenv)
	if err != nil {
		return err
	}
	if _, err := disk.Mark(s.folder); err != nil {
		return fmt.Errorf("nothing can be written in %s", s.folder)
	}
	recordings := filepath.Join(s.folder, "recordings")
	if err := os.Mkdir(recordings, 0o750); err != nil && !errors.Is(err, fs.ErrExist) {
		return fmt.Errorf("nothing can be written in %s", s.folder)
	}
	log.SetOutput(io.Discard) // the libraries write here
	room.Silence()
	out := slog.New(slog.NewJSONHandler(os.Stdout, nil))

	free := func() (int64, error) { return disk.Free(s.folder) }
	set := &recording.Set{
		Folder: recordings, Connect: room.Connect(s.server), Free: free,
		Log: func(id, act, cause string) { out.Info(act, "recording", id, "cause", cause) },
	}
	calls := &api.API{Secret: s.secret, Version: media.Version(), Set: set, Free: free, Mark: func() (string, error) { return disk.Mark(s.folder) }}
	server := &http.Server{
		Addr: address, Handler: calls.Handler(), ErrorLog: log.New(io.Discard, "", 0),
		ReadHeaderTimeout: 5 * time.Second, ReadTimeout: 10 * time.Second, WriteTimeout: 30 * time.Second, IdleTimeout: time.Minute, MaxHeaderBytes: 16 << 10,
	}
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
	// Docker waits 15 seconds. The files come first: nobody needs an answer now.
	set.StopAll(recording.Shutdown)
	end, cancelEnd := context.WithTimeout(context.Background(), time.Second)
	defer cancelEnd()
	_ = server.Shutdown(end)
	set.StopAll(recording.Shutdown) // one that began at the last moment
	out.Info("end")
	return nil
}
