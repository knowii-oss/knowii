package recording

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"sync"
	"sync/atomic"
	"testing"
	"testing/synctest"
	"time"
)

type setStage struct {
	*Set
	enters atomic.Int64
	fail   error
	slow   time.Duration
	during func(Events)
}

func playSet(t *testing.T, do func(*testing.T, *setStage)) {
	t.Helper()
	folder := t.TempDir()
	synctest.Test(t, func(t *testing.T) {
		s := &setStage{}
		s.Set = &Set{
			Folder: folder, Free: func() (int64, error) { return enough, nil }, Log: func(string, string, string) {},
			Connect: func(ctx context.Context, token string, events Events) (Room, error) {
				s.enters.Add(1)
				time.Sleep(s.slow)
				if s.during != nil {
					s.during(events)
				}
				if s.fail != nil {
					return nil, s.fail
				}
				return (&falseRoom{}).enter(ctx, token, events)
			},
		}
		do(t, s)
		s.StopAll(Shutdown)
		if n := s.Running(); n != 0 {
			t.Errorf("%d recordings run after the end", n)
		}
	})
}

func (s *setStage) start(t *testing.T, id string) (State, bool, error) {
	return s.Start(t.Context(), id, "token", 1000, time.Hour)
}

func TestTheSecondStartGivesTheFirst(t *testing.T) {
	playSet(t, func(t *testing.T, s *setStage) {
		s.slow = 2 * time.Second // two hosts press the button at the same time
		var created atomic.Int64
		var wait sync.WaitGroup
		for range 5 {
			wait.Go(func() {
				state, first, err := s.start(t, "abc")
				if err != nil || state.State != Ready {
					t.Errorf("%+v %v", state, err)
				}
				if first {
					created.Add(1)
				}
			})
		}
		wait.Wait()
		if created.Load() != 1 || s.enters.Load() != 1 || s.Running() != 1 {
			t.Errorf("%d began, the room was entered %d times", created.Load(), s.enters.Load())
		}
		r, err := s.Get("abc")
		if err != nil || r.Store(0) != nil {
			t.Fatal(err)
		}
		if state, first, err := s.start(t, "abc"); first || err != nil || state.State != Running {
			t.Errorf("while it runs: %+v %v %v", state, first, err)
		}
		r.Stop(Asked)
		if state, _, err := s.start(t, "abc"); !errors.Is(err, ErrEnded) || state.Why != Asked {
			t.Errorf("after its end: %+v %v", state, err)
		}
	})
}

func TestARecordingOfBeforeIsNeverWrittenOver(t *testing.T) {
	playSet(t, func(t *testing.T, s *setStage) {
		folder := filepath.Join(s.Folder, "old")
		if err := os.Mkdir(folder, 0o750); err != nil {
			t.Fatal(err)
		}
		if _, _, err := s.start(t, "old"); !errors.Is(err, ErrEnded) || s.enters.Load() != 0 {
			t.Errorf("%v", err)
		}
		if _, err := s.Get("old"); !errors.Is(err, ErrUnknown) {
			t.Errorf("%v", err)
		}
	})
}

func TestARoomThatDoesNotOpen(t *testing.T) {
	playSet(t, func(t *testing.T, s *setStage) {
		for _, fail := range []error{ErrRefused, ErrUnreachable} {
			s.fail = fail
			if _, _, err := s.start(t, "abc"); !errors.Is(err, fail) {
				t.Errorf("%v", err)
			}
			if _, err := s.Get("abc"); !errors.Is(err, ErrUnknown) || s.Running() != 0 {
				t.Errorf("it stays: %v", err)
			}
		}
		s.fail = nil
		s.during = func(e Events) { e.Ended(RoomEnded) }
		if _, _, err := s.start(t, "abc"); !errors.Is(err, ErrUnreachable) {
			t.Errorf("a room that ends in the first moment: %v", err)
		}
		s.during = nil
		if state, first, err := s.start(t, "abc"); err != nil || !first || state.State != Ready {
			t.Errorf("the next try: %+v %v", state, err)
		}
	})
}

func TestTheLimits(t *testing.T) {
	playSet(t, func(t *testing.T, s *setStage) {
		for i := range mostRunning {
			if _, _, err := s.start(t, fmt.Sprint("r", i)); err != nil {
				t.Fatal(err)
			}
		}
		if _, _, err := s.start(t, "one-more"); !errors.Is(err, ErrBusy) {
			t.Errorf("%v", err)
		}
		r, _ := s.Get("r0")
		r.Stop(Asked)
		if _, _, err := s.start(t, "one-more"); err != nil {
			t.Errorf("after one ended: %v", err)
		}
		r, _ = s.Get("r1")
		r.Stop(Asked)
		s.Free = func() (int64, error) { return 999, nil }
		if _, _, err := s.start(t, "full"); !errors.Is(err, ErrNoSpace) {
			t.Errorf("%v", err)
		}
		s.Free = func() (int64, error) { return enough, os.ErrInvalid }
		if _, _, err := s.start(t, "full"); !errors.Is(err, ErrNoSpace) {
			t.Errorf("%v", err)
		}
	})
}

func TestOldOnesAreForgotten(t *testing.T) {
	playSet(t, func(t *testing.T, s *setStage) {
		if _, _, err := s.start(t, "runs"); err != nil {
			t.Fatal(err)
		}
		for i := range mostKept + 20 {
			id := fmt.Sprint("r", i)
			if _, _, err := s.start(t, id); err != nil {
				t.Fatal(err)
			}
			r, _ := s.Get(id)
			r.Stop(Asked)
		}
		if _, err := s.Get("runs"); err != nil {
			t.Error("one that runs is forgotten")
		}
		if _, err := s.Get("r0"); !errors.Is(err, ErrUnknown) {
			t.Error("the oldest is still known")
		}
		if _, err := s.Get(fmt.Sprint("r", mostKept+19)); err != nil || len(s.all) > mostKept || len(s.order) != len(s.all) {
			t.Errorf("%v, %d are known", err, len(s.all))
		}
	})
}
