package recording

import (
	"context"
	"errors"
	"fmt"
	"slices"
	"sync"
	"testing"
	"testing/synctest"
	"time"

	"github.com/knowii-oss/knowii/media/internal/track"
)

var screen, screenSound = Offer{"scr", track.Screen, false}, Offer{"sound", track.ScreenSound, false}

// everything puts Ann in the room with all that a person can send, without an answer.
func everything(s *stage) {
	s.room.people = append(s.room.people, Person{"s1", "ann", []Offer{microphone(false), camera, screen, screenSound}})
	s.r.Changed()
}

func (s *stage) allow(number int64, people map[string]Allow) error {
	return s.r.Allow(Allowed{number, people})
}

// kinds gives what is stored now.
func (s *stage) kinds() (kinds []string) {
	s.wait(3 * time.Second)
	for _, one := range s.r.all() {
		if one.stored() {
			kinds = append(kinds, string(one.kind))
		}
	}
	slices.Sort(kinds)
	return kinds
}

// ADR 0101: a recording begins with an empty list, and stores what the list holds and nothing else.
func TestOnlyWhatTheListHoldsIsStored(t *testing.T) {
	for name, c := range map[string]struct {
		session string
		allow   Allow
		stored  []string
	}{
		"nobody":                   {"s2", Allow{"bob", true, true, nil}, nil},
		"the session of another":   {"s1", Allow{"bob", true, true, []string{"scr"}}, nil},
		"the person of another":    {"s2", Allow{"ann", true, true, []string{"scr"}}, nil},
		"nothing of a person":      {"s1", Allow{"ann", false, false, nil}, nil},
		"the microphone":           {"s1", Allow{"ann", true, false, nil}, []string{"microphone"}},
		"the camera":               {"s1", Allow{"ann", false, true, nil}, []string{"camera"}},
		"no screen without its id": {"s1", Allow{"ann", true, true, nil}, []string{"camera", "microphone"}},
		"a screen of before":       {"s1", Allow{"ann", false, false, []string{"scr0", ""}}, nil},
		"a screen":                 {"s1", Allow{"ann", false, false, []string{"scr"}}, []string{"screen"}},
		"a screen with its sound":  {"s1", Allow{"ann", false, false, []string{"scr", "sound"}}, []string{"screen", "screen_sound"}},
		"the id of the microphone": {"s1", Allow{"ann", false, false, []string{"mic", "cam"}}, nil},
	} {
		t.Run(name, func(t *testing.T) {
			play(t, func(s *stage) {
				s.store()
				everything(s)
				if got := s.kinds(); len(got) != 0 {
					t.Fatalf("before the first list: %v", got)
				}
				if err := s.allow(1, map[string]Allow{c.session: c.allow}); err != nil {
					t.Fatal(err)
				}
				if got := s.kinds(); !slices.Equal(got, c.stored) {
					t.Errorf("stored: %v, want %v", got, c.stored)
				}
			})
		})
	}
}

// The order in which the lists arrive does not matter: the highest number counts.
func TestALowerNumberChangesNothing(t *testing.T) {
	ann := map[string]Allow{"s1": {"ann", true, false, nil}}
	play(t, func(s *stage) {
		s.store()
		everything(s)
		for _, c := range []struct {
			number int64
			people map[string]Allow
			err    error
			stored int
		}{
			{5, ann, nil, 1},
			{5, ann, nil, 1}, // the same call again
			{7, map[string]Allow{}, nil, 0},
			{6, ann, ErrNewer, 0}, // a yes that was on its way
			{7, ann, ErrNumber, 0},
			{7, nil, nil, 0},
			{8, ann, nil, 1},
			{1, nil, ErrNewer, 1},
		} {
			if err := s.allow(c.number, c.people); !errors.Is(err, c.err) {
				t.Errorf("%d: %v, want %v", c.number, err, c.err)
			}
			if got := s.kinds(); len(got) != c.stored {
				t.Errorf("after %d: %v", c.number, got)
			}
		}
		s.r.Stop(Asked)
		var lists []float64
		for _, l := range s.lines("track") {
			lists = append(lists, l["list"].(float64))
		}
		if fmt.Sprint(lists) != "[5 8]" {
			t.Errorf("the lists that allowed the tracks: %v", lists)
		}
	})
}

// The answer to a call says that its list counts: no packet after it is stored, and the files are closed.
func TestTheFilesAreClosedWhenAListIsAnswered(t *testing.T) {
	play(t, func(s *stage) {
		s.room.stuck = true
		s.store()
		everything(s)
		if err := s.allow(1, map[string]Allow{"s1": {"ann", true, true, []string{"scr", "sound"}}}); err != nil {
			t.Fatal(err)
		}
		if got := s.kinds(); len(got) != 4 {
			t.Fatalf("stored: %v", got)
		}
		if err := s.allow(2, nil); err != nil {
			t.Fatal(err)
		}
		if ended := s.lines("track_end"); len(ended) != 4 {
			t.Errorf("%d tracks ended when the call answered", len(ended))
		}
		before := s.files()["ann"]
		s.wait(10 * time.Second)
		if after := s.files()["ann"]; after != before {
			t.Errorf("%d, and %d after the no", before, after)
		}
	})
}

// Many lists at the same time, for the race detector: the last number wins.
func TestManyListsAtOnce(t *testing.T) {
	play(t, func(s *stage) {
		s.store()
		everything(s)
		var wait sync.WaitGroup
		for n := int64(1); n <= 50; n++ {
			wait.Go(func() {
				_ = s.allow(n, map[string]Allow{"s1": {"ann", n%2 == 1, false, nil}})
			})
		}
		wait.Wait()
		if got := s.kinds(); len(got) != 0 {
			t.Errorf("the list 50 has nothing, and this is stored: %v", got)
		}
	})
}

// The list of the start comes before `store`, and `store` names it: an older one does not begin.
func TestStoreNamesItsList(t *testing.T) {
	play(t, func(s *stage) {
		everything(s)
		if err := s.r.Store(1); !errors.Is(err, ErrOld) || s.r.State().State != Ready {
			t.Errorf("without the list: %v, %+v", err, s.r.State())
		}
		if err := s.allow(2, map[string]Allow{"s1": {"ann", true, false, nil}}); err != nil {
			t.Fatal(err)
		}
		if got := s.kinds(); len(got) != 0 || len(s.room.asked) != 0 {
			t.Errorf("a list alone stores %v, asked %v", got, s.room.asked)
		}
		if err := s.r.Store(3); !errors.Is(err, ErrOld) {
			t.Errorf("with an older list: %v", err)
		}
		if err := s.r.Store(1); err != nil {
			t.Error(err)
		}
		if err := s.r.Store(9); err != nil { // it stores already
			t.Error(err)
		}
		if got := s.kinds(); !slices.Equal(got, []string{"microphone"}) {
			t.Errorf("stored: %v", got)
		}
	})
}

func TestAListWhileTheMediaServerIsAway(t *testing.T) {
	play(t, func(s *stage) {
		s.store()
		everything(s)
		_ = s.allow(1, map[string]Allow{"s1": {"ann", true, false, nil}})
		s.room.events.Lost()
		if err := s.allow(2, map[string]Allow{"s1": {"ann", false, true, nil}}); err != nil {
			t.Error(err)
		}
		if got := s.kinds(); len(got) != 0 {
			t.Errorf("stored while it is away: %v", got)
		}
		s.room.events.Back()
		if got := s.kinds(); !slices.Equal(got, []string{"camera"}) {
			t.Errorf("stored after: %v", got)
		}
	})
}

func TestAnEndedRecordingTakesNoList(t *testing.T) {
	play(t, func(s *stage) {
		s.store()
		everything(s)
		_ = s.allow(1, map[string]Allow{"s1": {"ann", true, false, nil}})
		s.wait(3 * time.Second)
		s.r.Stop(Asked)
		if err := s.allow(2, nil); !errors.Is(err, ErrEnded) {
			t.Errorf("%v", err)
		}
	})
}

// Only the application that decides about the recording keeps it alive, not the answers of the people.
func TestAListIsNoQuestion(t *testing.T) {
	play(t, func(s *stage) {
		s.store()
		begin := time.Now()
		for n := int64(1); time.Since(begin) < 9*time.Minute; n++ {
			_ = s.allow(n, nil)
			s.wait(30 * time.Second)
		}
		<-s.r.Done()
		if after := time.Since(begin); after > 10*time.Minute+time.Second || s.r.State().Why != NotAsked {
			t.Errorf("it ended after %s: %+v", after, s.r.State())
		}
	})
}

// Entering a room takes seconds. A no does not wait for it.
func TestAListWhileItEnters(t *testing.T) {
	playSet(t, func(t *testing.T, s *setStage) {
		s.slow = 5 * time.Second
		go func() { _, _, _ = s.start(t, "a") }()
		synctest.Wait()
		begin := time.Now()
		r, err := s.Find("a")
		if err != nil || r.Allow(Allowed{3, nil}) != nil || time.Since(begin) != 0 {
			t.Fatalf("%v, after %s", err, time.Since(begin))
		}
		time.Sleep(6 * time.Second)
		if err := r.Allow(Allowed{2, nil}); !errors.Is(err, ErrNewer) {
			t.Errorf("the list of before is gone: %v", err)
		}
		if _, err := s.Find("b"); !errors.Is(err, ErrUnknown) {
			t.Errorf("%v", err)
		}
		s.fail = context.Canceled
		if _, _, err := s.start(t, "c"); err == nil {
			t.Error("it entered")
		}
		if _, err := s.Find("c"); !errors.Is(err, ErrUnknown) {
			t.Errorf("a recording that did not enter: %v", err)
		}
	})
}
