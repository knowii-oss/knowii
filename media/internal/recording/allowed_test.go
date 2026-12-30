package recording

import (
	"context"
	"errors"
	"fmt"
	"path/filepath"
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
		if err := s.Allow("a", Allowed{3, nil}); err != nil || time.Since(begin) != 0 {
			t.Fatalf("%v, after %s", err, time.Since(begin))
		}
		time.Sleep(6 * time.Second)
		if err := s.Allow("a", Allowed{2, nil}); !errors.Is(err, ErrNewer) {
			t.Errorf("the list of before is gone: %v", err)
		}
		if err := s.Allow("b", Allowed{1, nil}); !errors.Is(err, ErrUnknown) {
			t.Errorf("%v", err)
		}
	})
}

// Every answer that says that a list counts comes after the files of the others are closed, also a refusal: the list that counts can
// be one whose own call is still busy with the files.
func TestARefusedListWaitsForTheFilesToo(t *testing.T) {
	ann := map[string]Allow{"s1": {"ann", true, true, nil}}
	for name, c := range map[string]struct {
		number int64
		ends   bool
		err    error
	}{
		"newer":  {1, false, ErrNewer},
		"number": {2, false, ErrNumber},
		"ended":  {3, true, ErrEnded},
	} {
		t.Run(name, func(t *testing.T) {
			play(t, func(s *stage) {
				s.room.stuck = true
				s.store()
				everything(s)
				if err := s.allow(1, ann); err != nil || len(s.kinds()) != 2 {
					t.Fatal(err, s.kinds())
				}
				s.r.mu.Lock() // the moment when another call has taken the list 2, or the stop, and closed nothing yet
				s.r.allowed = Allowed{2, nil}
				if c.ends {
					s.r.phase = stopping
				}
				s.r.mu.Unlock()
				if err := s.allow(c.number, ann); !errors.Is(err, c.err) {
					t.Errorf("%v, want %v", err, c.err)
				}
				if ended := s.lines("track_end"); len(ended) != 2 {
					t.Errorf("%d tracks ended when the call answered", len(ended))
				}
				if c.ends {
					s.r.mu.Lock()
					s.r.phase = Running // the stop of the stage does the rest
					s.r.mu.Unlock()
				}
			})
		})
	}
}

// A sound waits before it is written, so the line of a short track is written when the list without it is there already. It names the
// list that allowed it.
func TestAShortTrackNamesTheListThatAllowedIt(t *testing.T) {
	play(t, func(s *stage) {
		s.store()
		everything(s)
		_ = s.allow(4, map[string]Allow{"s1": {"ann", true, false, nil}})
		s.wait(500 * time.Millisecond)
		if len(s.lines("track")) != 0 {
			t.Fatal("the sound did not wait")
		}
		_ = s.allow(5, nil)
		if lines := s.lines("track"); len(lines) != 1 || lines[0]["list"] != 4.0 {
			t.Errorf("%v", lines)
		}
	})
}

// A number belongs to one list: each part of an entry counts.
func TestANumberBelongsToOneList(t *testing.T) {
	first := Allow{"ann", true, false, []string{"scr"}}
	for name, other := range map[string]Allow{
		"the person":     {"bob", true, false, []string{"scr"}},
		"the microphone": {"ann", false, false, []string{"scr"}},
		"the camera":     {"ann", true, true, []string{"scr"}},
		"the screen":     {"ann", true, false, nil},
	} {
		play(t, func(s *stage) {
			_ = s.allow(1, map[string]Allow{"s1": first})
			if err := s.allow(1, map[string]Allow{"s1": other}); !errors.Is(err, ErrNumber) {
				t.Errorf("%s: %v", name, err)
			}
		})
	}
}

// The recorder says nothing about a person who is not stored: not in its state, not in its list of files, and not
// in its log.
func TestNothingIsSaidAboutWhoIsNotStored(t *testing.T) {
	said := func(people ...Person) (state, list, log string) {
		play(t, func(s *stage) {
			s.room.people = append([]Person{{"s1", "ann", []Offer{microphone(false)}}}, people...)
			_ = s.allow(1, map[string]Allow{"s1": {"ann", true, false, nil}})
			s.store()
			s.room.events.Speaking([]string{"s1", "s2"})
			s.wait(5 * time.Second)
			state = fmt.Sprintf("%+v", s.r.State())
			s.r.Stop(Asked)
			var types []string
			for _, l := range s.list() {
				types = append(types, l["type"].(string))
			}
			list, log = fmt.Sprint(types), fmt.Sprint(s.log)
		})
		return state, list, log
	}
	state, list, log := said()
	if other, otherList, otherLog := said(Person{"s2", "bob", []Offer{{"mic2", track.Microphone, false}, {"cam2", track.Camera, false}}}); other != state || otherList != list || otherLog != log {
		t.Errorf("alone:    %s %s %s\nwith bob: %s %s %s", state, list, log, other, otherList, otherLog)
	}
}

// The same people in another order are the same list.
func TestTheOrderOfTheScreensSaysNothing(t *testing.T) {
	play(t, func(s *stage) {
		_ = s.allow(1, map[string]Allow{"s1": {"ann", false, false, []string{"scr", "sound"}}})
		if err := s.allow(1, map[string]Allow{"s1": {"ann", false, false, []string{"sound", "scr"}}}); err != nil {
			t.Error(err)
		}
	})
}

// The highest number of an id counts, also after a start that failed.
func TestAListOutlivesAStartThatFailed(t *testing.T) {
	ann := map[string]Allow{"s1": {"ann", true, true, nil}}
	for name, c := range map[string]struct {
		during func(Events) // while the recorder comes in, after the list 5
		answer error        // to the list 6
		after  bool         // the list 6 comes after the start has failed
	}{
		"the list comes while it enters":          {nil, nil, false},
		"the list comes after the start failed":   {nil, ErrUnknown, true},
		"the room ends while the recorder enters": {func(e Events) { e.Ended(RoomEnded) }, ErrEnded, false},
	} {
		t.Run(name, func(t *testing.T) {
			playSet(t, func(t *testing.T, s *setStage) {
				no := func() {
					if err := s.Allow("a", Allowed{6, nil}); !errors.Is(err, c.answer) {
						t.Errorf("the answer to the no: %v, want %v", err, c.answer)
					}
				}
				s.fail = ErrUnreachable
				s.during = func(e Events) {
					if err := s.Allow("a", Allowed{5, ann}); err != nil {
						t.Error(err)
					}
					if c.during != nil {
						c.during(e)
					}
					if !c.after {
						no()
					}
				}
				if _, _, err := s.start(t, "a"); !errors.Is(err, ErrUnreachable) {
					t.Fatal(err)
				}
				if c.after {
					no()
				}
				s.fail, s.during = nil, nil
				if state, first, err := s.start(t, "a"); err != nil || !first || state.State != Ready {
					t.Fatalf("the next start: %+v %v", state, err)
				}
				for _, late := range []int64{4, 5} { // a yes that was on its way
					if err := s.Allow("a", Allowed{late, ann}); !errors.Is(err, ErrNewer) {
						t.Errorf("the list %d: %v", late, err)
					}
				}
				r, _ := s.Get("a")
				if len(r.allowed.People) != 0 || r.allowed.Number != 6 {
					t.Errorf("the list that counts: %+v", r.allowed)
				}
				if err := r.Store(7); !errors.Is(err, ErrOld) {
					t.Errorf("store: %v", err)
				}
				if err := s.Allow("a", Allowed{7, ann}); err != nil || r.Store(7) != nil {
					t.Errorf("the next list: %v", err)
				}
			})
		})
	}
}

// A call found the recording, and then its start failed: this recording takes no list any more, and says so. The set gives the list to
// the next start.
func TestARecordingThatFailedTakesNoList(t *testing.T) {
	playSet(t, func(t *testing.T, s *setStage) {
		var found *Recording
		s.fail = ErrRefused
		s.during = func(Events) {
			s.mu.Lock()
			found = s.all["a"].Recording
			s.mu.Unlock()
		}
		_, _, _ = s.start(t, "a")
		if err := found.Allow(Allowed{6, nil}); !errors.Is(err, ErrUnknown) || found.allowed.Number != 0 {
			t.Errorf("%v, %+v", err, found.allowed)
		}
	})
}

// A list that comes at the moment when the start fails is either in the recording that fails or in what the next start begins with.
func TestNoListIsLostWhenAStartFails(t *testing.T) {
	for range 300 {
		s := &Set{Folder: t.TempDir(), Free: func() (int64, error) { return enough, nil }, Log: func(string, string, string) {}}
		entering, fails := make(chan struct{}), make(chan struct{})
		s.Connect = func(context.Context, string, Events) (Room, error) {
			close(entering)
			<-fails
			return nil, ErrUnreachable
		}
		var wait sync.WaitGroup
		wait.Go(func() { _, _, _ = s.Start(t.Context(), "a", "token", 1, time.Hour) })
		<-entering
		wait.Go(func() { close(fails) })
		for n := int64(1); n <= 20; n++ {
			wait.Go(func() { _ = s.Allow("a", Allowed{n, nil}) })
		}
		wait.Wait()
		s.mu.Lock()
		last := s.lists["a"]
		s.mu.Unlock()
		if last == nil || last.Number != 20 {
			t.Fatalf("the last list is %+v", last)
		}
	}
}

// A call found the recording, and its start fails before the call is done: the next start begins with the list of this call.
func TestAListAtTheMomentWhenAStartFails(t *testing.T) {
	s := &Set{}
	r := &Recording{Options: Options{ID: "a"}, allowed: Allowed{5, nil}}
	s.all, s.lists = map[string]*entry{"a": {Recording: r}}, map[string]*Allowed{}
	r.mu.Lock()
	answer := make(chan error)
	go func() { answer <- s.Allow("a", Allowed{6, nil}) }()
	time.Sleep(100 * time.Millisecond) // it has found the recording, and waits for it
	s.mu.Lock()                        // what drop does
	r.failed = true
	delete(s.all, "a")
	s.keep("a", r.allowed)
	s.mu.Unlock()
	r.mu.Unlock()
	if err := <-answer; !errors.Is(err, ErrUnknown) || s.lists["a"].Number != 6 {
		t.Errorf("%v, the next start begins with the list %d", err, s.lists["a"].Number)
	}
}

// What is kept after a start that failed follows the rules of every list, for ten minutes.
func TestWhatTheNextStartBeginsWith(t *testing.T) {
	ann := map[string]Allow{"s1": {"ann", true, true, nil}}
	for name, c := range map[string]struct {
		later  Allowed // a list after the failure
		wait   time.Duration
		number int64
	}{
		"nothing comes":                   {Allowed{1, ann}, 0, 6},
		"another list with this number":   {Allowed{6, ann}, 0, 6},
		"a moment before the ten minutes": {Allowed{1, ann}, 10*time.Minute - time.Second, 6},
		"after the ten minutes":           {Allowed{1, ann}, 10*time.Minute + time.Second, 0},
	} {
		t.Run(name, func(t *testing.T) {
			playSet(t, func(t *testing.T, s *setStage) {
				if err := s.Allow("a", Allowed{4, ann}); !errors.Is(err, ErrUnknown) || len(s.lists) != 0 {
					t.Errorf("before any start: %v, %v", err, s.lists)
				}
				s.fail, s.during = ErrRefused, func(Events) { _ = s.Allow("a", Allowed{6, nil}) }
				_, _, _ = s.start(t, "a")
				if err := s.Allow("never", Allowed{4, ann}); !errors.Is(err, ErrUnknown) || len(s.lists) != 1 {
					t.Errorf("a recording that never began: %v, %v", err, s.lists)
				}
				_ = s.Allow("a", c.later)
				time.Sleep(c.wait)
				synctest.Wait()
				s.fail, s.during = nil, nil
				if _, _, err := s.start(t, "a"); err != nil {
					t.Fatal(err)
				}
				r, _ := s.Get("a")
				if r.allowed.Number != c.number || len(r.allowed.People) != 0 {
					t.Errorf("it begins with %+v", r.allowed)
				}
				if len(s.lists) != 0 {
					t.Errorf("still kept: %v", s.lists)
				}
			})
		})
	}
}

// The room ends while the recorder comes in: the last list is kept whole, and an older one that comes then changes nothing.
func TestTheLastListIsKeptWhole(t *testing.T) {
	ann := map[string]Allow{"s1": {"ann", true, false, nil}}
	playSet(t, func(t *testing.T, s *setStage) {
		s.during = func(e Events) {
			_ = s.Allow("a", Allowed{6, ann})
			e.Ended(RoomEnded)
			synctest.Wait()
			if err := s.Allow("a", Allowed{4, nil}); !errors.Is(err, ErrEnded) {
				t.Errorf("an older list: %v", err)
			}
		}
		_, _, _ = s.start(t, "a")
		if last := s.lists["a"]; last == nil || last.Number != 6 || !last.same(Allowed{6, ann}) {
			t.Errorf("kept: %+v", last)
		}
	})
}

// The recorder keeps the people of a list only as long as it can need them.
func TestTheListGoesWithItsRecording(t *testing.T) {
	ann := map[string]Allow{"s1": {"ann", true, false, nil}}
	play(t, func(s *stage) {
		_ = s.allow(3, ann)
		s.r.Stop(Asked)
		if s.r.allowed.People != nil {
			t.Error("a recording that ended has its list")
		}
		if err := s.allow(4, ann); !errors.Is(err, ErrEnded) || s.r.allowed.People != nil {
			t.Errorf("%v, %+v", err, s.r.allowed)
		}
	})
	playSet(t, func(t *testing.T, s *setStage) {
		s.fail = ErrRefused
		s.during = func(Events) { _ = s.Allow("a", Allowed{5, ann}) }
		_, _, _ = s.start(t, "a")
		if len(s.lists) != 1 {
			t.Fatal("the list is not kept")
		}
		_ = s.Allow("a", Allowed{4, nil}) // an older one changes nothing
		if s.lists["a"].Number != 5 {
			t.Errorf("%+v", s.lists)
		}
		time.Sleep(keepFailed / 2)
		_ = s.Allow("a", Allowed{6, ann}) // it has its own time
		time.Sleep(keepFailed/2 + time.Second)
		synctest.Wait()
		if s.lists["a"] == nil {
			t.Fatal("the newer list went with the older one")
		}
		time.Sleep(keepFailed / 2)
		synctest.Wait()
		s.mu.Lock()
		defer s.mu.Unlock()
		if len(s.lists) != 0 {
			t.Errorf("kept: %+v", s.lists)
		}
	})
}

// slowLook lets the first look at the people after hold wait: the media server gives them, and the recorder is busy.
type slowLook struct {
	*falseRoom
	mu      sync.Mutex
	gate    chan struct{}
	entered chan struct{}
}

func (s *slowLook) People() []Person {
	s.mu.Lock()
	gate := s.gate
	s.gate = nil
	s.mu.Unlock()
	people := s.falseRoom.People()
	if gate != nil {
		close(s.entered)
		<-gate
	}
	return people
}

// A look that began with the list of before never comes after the answer to the next list.
func TestAnOlderLookNeverComesAfterTheAnswer(t *testing.T) {
	room := &slowLook{falseRoom: &falseRoom{}}
	r, err := New(Options{ID: "r1", Folder: filepath.Join(t.TempDir(), "r1"), Longest: time.Hour,
		Free: func() (int64, error) { return enough, nil }, Log: func(string, string) {}})
	if err != nil {
		t.Fatal(err)
	}
	enter := func(ctx context.Context, token string, events Events) (Room, error) {
		_, err := room.enter(ctx, token, events)
		return room, err
	}
	if err := r.Enter(t.Context(), enter, "token"); err != nil {
		t.Fatal(err)
	}
	defer r.Stop(Asked)
	if err := r.Store(0); err != nil {
		t.Fatal(err)
	}
	room.stuck = true
	room.set("s1", "ann", yes, microphone(false))
	allowed := func() bool {
		return slices.ContainsFunc(r.all(), func(s *source) bool {
			s.mu.Lock()
			defer s.mu.Unlock()
			return s.allowed
		})
	}
	for start := time.Now(); !allowed(); time.Sleep(time.Millisecond) {
		if time.Since(start) > 10*time.Second {
			t.Fatal("ann is not stored")
		}
	}
	gate, entered := make(chan struct{}), make(chan struct{})
	room.mu.Lock()
	room.gate, room.entered = gate, entered
	room.mu.Unlock()
	looked, answered := make(chan struct{}), make(chan struct{})
	go func() { r.Changed(); close(looked) }()
	<-entered
	go func() { _ = r.Allow(Allowed{99, nil}); close(answered) }()
	time.Sleep(200 * time.Millisecond)
	close(gate)
	<-looked
	<-answered
	if allowed() {
		t.Error("ann is stored after the answer to a list without her")
	}
}
