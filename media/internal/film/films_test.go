package film

import (
	"errors"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"
)

type counter struct {
	mu    sync.Mutex
	lines []string
	why   []Failure
}

func (c *counter) log(film, act, cause string, why Failure) {
	c.mu.Lock()
	defer c.mu.Unlock()
	c.lines = append(c.lines, film+" "+act+" "+cause)
	c.why = append(c.why, why)
}

func (s *session) films(m *Maker) (*Films, *counter) {
	c := &counter{}
	f := &Films{Maker: m, Log: c.log}
	s.t.Cleanup(f.StopAll)
	return f, c
}

func (f *Films) wait(t *testing.T, name string) State {
	t.Helper()
	for range 1200 {
		if state, err := f.Get(name); err != nil || state.State != Making {
			if now := f.job(); now != nil && now.name == name {
				<-now.over // the last line of the log comes after the state
			}
			return state
		}
		time.Sleep(50 * time.Millisecond)
	}
	t.Fatal("the film is never done")
	return State{}
}

// hangs is an FFmpeg that never ends. It writes a line for each start, and one when it is still alive a moment later.
func (s *session) hangs(m *Maker) (alive func() bool) {
	log := filepath.Join(s.root, "alive")
	m.FFmpeg = filepath.Join(s.root, "hangs.sh")
	s.make(os.WriteFile(m.FFmpeg, []byte("#!/bin/bash\nwhile :; do echo x >>"+log+"; read -t 0.05 <> <(:); done\n"), 0o700))
	return func() bool {
		before, _ := os.ReadFile(log)
		time.Sleep(300 * time.Millisecond)
		after, _ := os.ReadFile(log)
		return len(after) > len(before)
	}
}

func TestAFilmFromItsOrderToItsEnd(t *testing.T) {
	t.Parallel()
	s := newSession(t, 5000)
	s.is("ben", 0, 5000)
	m := s.maker()
	calls := s.watched(m)
	f, log := s.films(m)
	if _, err := f.Get(name); !errors.Is(err, ErrUnknown) {
		t.Errorf("before the order: %v", err)
	}
	state, created, err := f.Start(name, s.order)
	sum := s.order.sum()
	if err != nil || !created || state.State != Making || state.Order != sum {
		t.Fatalf("%+v %v %v", state, created, err)
	}
	if f.Busy() != name {
		t.Errorf("busy with %q", f.Busy())
	}
	if _, created, err := f.Start(name, s.order); err != nil || created {
		t.Errorf("the same order again: %v %v", created, err)
	}
	if state = f.wait(t, name); state.State != Done || state.Order != sum || state.DoneMs != 5000 || state.Length != 5000 || state.Bytes == 0 || !state.HasSound {
		t.Fatalf("%+v", state)
	}
	if f.Busy() != "" {
		t.Errorf("busy with %q after the end", f.Busy())
	}
	if len(calls()) == 0 {
		t.Error("the film came from nothing")
	}

	// A new start of the program knows the film, and the same order makes nothing. Another one makes a new film.
	again, _ := s.films(m)
	s.make(m.Sweep())
	if state, err := again.Get(name); err != nil || state.State != Done || state.Order != sum || state.LengthMs != 5000 {
		t.Errorf("after a new start: %+v %v", state, err)
	}
	if state, created, err := again.Start(name, s.order); err != nil || created || state.State != Done || len(calls()) != 0 {
		t.Errorf("the same order after a new start: %+v %v %v", state, created, err)
	}
	s.order.People[0].Name = "Another Name"
	if state, created, err := again.Start(name, s.order); err != nil || !created || state.Order == sum || state.Order != s.order.sum() {
		t.Errorf("another order: %+v %v %v", state, created, err)
	}
	if state := again.wait(t, name); state.State != Done || pictures(calls()) == 0 {
		t.Errorf("another order: %+v", state)
	}

	// Beside the film nothing stays, and nothing tells a name
	b, _ := os.ReadFile(filepath.Join(s.root, "films", name, doneName))
	for _, text := range append(log.lines, string(b), strings.Join(s.folder(), " ")) {
		if strings.Contains(text, "ben") || strings.Contains(text, "Another") {
			t.Errorf("a name stays: %s", text)
		}
	}
	if got := s.folder(); !slices.Equal(got, []string{doneName, filmName}) {
		t.Errorf("beside the film stays %v", got)
	}
}

func TestOneFilmAtATime(t *testing.T) {
	t.Parallel()
	const other = "film000000000000000b"
	s := newSession(t, 5000)
	s.is("ben", 0, 5000)
	m := s.maker()
	alive := s.hangs(m)
	f, log := s.films(m)
	if _, _, err := f.Start(name, s.order); err != nil {
		t.Fatal(err)
	}
	var busy BusyError
	if _, _, err := f.Start(other, s.order); !errors.As(err, &busy) || busy.Name != name {
		t.Errorf("a second film: %v", err)
	}
	f.Stop(other)
	if !alive() {
		t.Error("a stop of another film ends this one")
	}

	// Another order for the same film: the work on the first one ends first
	next := s.order
	next.Width, next.Height = 1280, 720
	if _, created, err := f.Start(name, next); err != nil || !created {
		t.Errorf("another order: %v %v", created, err)
	}
	f.Stop(name)
	if alive() {
		t.Error("FFmpeg still works after the stop")
	}
	if _, err := f.Get(name); !errors.Is(err, ErrUnknown) || f.Busy() != "" {
		t.Errorf("after the stop: %v, busy with %q", err, f.Busy())
	}
	f.Stop(name)
	if want := []string{name + " start ", name + " stopped ", name + " start ", name + " stopped "}; !slices.Equal(log.lines, want) {
		t.Errorf("the log has %q", log.lines)
	}
	if _, created, err := f.Start(other, s.order); err != nil || !created {
		t.Errorf("the next film: %v %v", created, err)
	}
}

func TestAnOrderThatIsRefused(t *testing.T) {
	t.Parallel()
	s := newSession(t, 5000)
	s.is("ben", 0, 5000)
	m := s.maker()
	f, log := s.films(m)
	refused := func(what, name string, order Order, want error) {
		t.Helper()
		if _, created, err := f.Start(name, order); !errors.Is(err, want) || created {
			t.Errorf("%s: %v %v, want %v", what, created, err, want)
		}
	}
	refused("a name that is a path", "../../recordings/abcd", s.order, ErrField)
	newer := s.order
	newer.Version++
	refused("another version", name, newer, ErrVersion)
	wants := s.order
	wants.MinFree = 1 << 50
	refused("too little space", name, wants, ErrNoSpace)

	first := s.path(s.last().Files[0].Name)
	s.make(os.Rename(first, first+"x"))
	refused("a file that is not there", name, s.order, ErrMissing)
	s.make(os.Symlink(first+"x", first))
	refused("a link in place of a file", name, s.order, ErrMissing)
	if len(log.lines) != 0 || len(s.folder()) != 0 {
		t.Errorf("a refusal left %v and %v", log.lines, s.folder())
	}
}

func TestAFilmThatFails(t *testing.T) {
	t.Parallel()
	s := newSession(t, 5000)
	s.is("ben", 0, 5000)
	m := s.maker()
	m.Longest = time.Nanosecond
	f, log := s.films(m)
	_, _, err := f.Start(name, s.order)
	if state := f.wait(t, name); err != nil || state.State != Failed || state.Code != "broken" || state.Result != nil {
		t.Errorf("%+v %v", state, err)
	}
	if !slices.Contains(log.lines, name+" failed broken") {
		t.Errorf("the log has %q", log.lines)
	}
	m.Longest = time.Minute
	if _, created, err := f.Start(name, s.order); err != nil || !created {
		t.Errorf("the next try: %v %v", created, err)
	}
	if state := f.wait(t, name); state.State != Done {
		t.Errorf("the next try: %+v", state)
	}
}

func TestTheSweepAtTheStart(t *testing.T) {
	s := newSession(t, 5000)
	folder := filepath.Join(s.root, "films", name)
	s.make(os.Mkdir(folder, 0o750))
	piece, sound := "p"+digest("a")+".mp4", "s"+digest("a")+".m4a"
	for _, file := range []string{piece, sound, filmName, doneName, piece + partial, "n" + digest("Ben") + ".txt", "card-2x2.rgb", "list.txt"} {
		s.make(os.WriteFile(filepath.Join(folder, file), nil, 0o600))
	}
	s.make(os.WriteFile(filepath.Join(s.root, "films", ".mark"), nil, 0o600))
	s.make(s.maker().Sweep())
	if got := s.folder(); !slices.Equal(got, []string{doneName, filmName, piece, sound}) {
		t.Errorf("after the sweep stays %v", got)
	}
	if _, err := os.Stat(filepath.Join(s.root, "films", ".mark")); err != nil {
		t.Errorf("the mark of the volume: %v", err)
	}
}
