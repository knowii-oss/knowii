package recording

import (
	"context"
	"encoding/json"
	"fmt"
	"maps"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"testing/synctest"
	"time"

	"github.com/knowii-oss/knowii/media/internal/matroska/matroskatest"
	"github.com/knowii-oss/knowii/media/internal/track"
)

const enough = 1 << 40

// yes puts a person in the list of the people. Another word leaves them out
const yes = "yes"

// falseRoom is a live room in the memory. A test says who is in it, and every offer that the recorder wants sends its packets.
type falseRoom struct {
	mu     sync.Mutex
	events Events
	people []Person
	allow  Allowed // the last list of our server
	wants  map[string]bool
	asked  []string // every wish, in its order
	stops  map[string]func()
	left   bool
	stuck  bool   // the packets go on after the wish to end them
	mime   string // of the pictures
}

func (f *falseRoom) enter(_ context.Context, _ string, events Events) (Room, error) {
	f.events = events
	f.wants, f.stops = map[string]bool{}, map[string]func(){}
	return f, nil
}

func (f *falseRoom) People() []Person {
	f.mu.Lock()
	defer f.mu.Unlock()
	return slices.Clone(f.people)
}

// set puts somebody in the room, or changes them, and our server gives the list of now. Without offers a person leaves.
func (f *falseRoom) set(session, id, answer string, offers ...Offer) {
	f.mu.Lock()
	f.people = slices.DeleteFunc(f.people, func(p Person) bool { return p.Session == session })
	if len(offers) > 0 {
		f.people = append(f.people, Person{session, id, offers})
	}
	f.mu.Unlock()
	f.events.Changed()
	_ = f.says(session, id, answer, offers...)
}

// says gives the next list, with this person or without.
func (f *falseRoom) says(session, id, answer string, offers ...Offer) error {
	f.mu.Lock()
	people := map[string]Allow{}
	maps.Copy(people, f.allow.People)
	delete(people, session)
	if answer == yes && len(offers) > 0 {
		one := Allow{Person: id, Microphone: true, Camera: true}
		for _, o := range offers {
			if o.Kind == track.Screen || o.Kind == track.ScreenSound {
				one.Screens = append(one.Screens, o.ID)
			}
		}
		people[session] = one
	}
	f.allow = Allowed{f.allow.Number + 1, people}
	next := f.allow
	f.mu.Unlock()
	return f.events.(*Recording).Allow(next)
}

func (f *falseRoom) Want(session, offer string, yes bool) {
	key := session + "/" + offer
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.wants[key] == yes {
		return
	}
	f.wants[key] = yes
	f.asked = append(f.asked, fmt.Sprintf("%s %v", key, yes))
	if yes {
		if f.stops[key] == nil {
			f.stops[key] = f.send(session, offer)
		}
	} else if stop := f.stops[key]; stop != nil && !f.stuck {
		stop()
		delete(f.stops, key)
	}
}

func (f *falseRoom) Leave() {
	f.events.Ended(RoomEnded) // the library says it also when the recorder leaves by itself
	time.Sleep(10 * time.Millisecond)
	f.mu.Lock()
	defer f.mu.Unlock()
	f.left = true
	for key, stop := range f.stops {
		stop()
		delete(f.stops, key)
	}
}

func (f *falseRoom) send(session, offer string) func() {
	var kind track.Kind
	for _, p := range f.people {
		for _, o := range p.Offers {
			if p.Session == session && o.ID == offer {
				kind = o.Kind
			}
		}
	}
	quit := make(chan struct{})
	go func() {
		m := Media{Session: session, Offer: offer, MIME: "audio/opus", Rate: 48000, AskPicture: func() {}}
		payload, every := []byte{0xFC, 1, 2}, 20*time.Millisecond
		if !kind.Sound() {
			m.MIME, m.Rate, every = "video/VP8", 90000, 40*time.Millisecond
			if f.mime != "" {
				m.MIME = f.mime
			}
			payload = append([]byte{0x90, 0x80, 0, 0x10, 0, 0, 0x9D, 1, 0x2A, 0x80, 2, 0x68, 1}, make([]byte, 500)...)
		}
		sink := f.events.Begin(m)
		tick := time.NewTicker(every)
		defer tick.Stop()
		begin := time.Now()
		for n := uint16(0); ; n++ {
			select {
			case <-quit:
				sink.End()
				return
			case <-tick.C:
			}
			stamp := uint32(time.Since(begin).Milliseconds() * int64(m.Rate) / 1000)
			if !kind.Sound() {
				payload[2] = byte(n) & 0x7F
			}
			sink.Push(track.Packet{Sequence: n, Timestamp: stamp, Marker: true, Payload: payload})
			if n%50 == 1 {
				sink.Report(stamp, time.Now().UnixNano())
			}
		}
	}()
	return sync.OnceFunc(func() { close(quit) })
}

type stage struct {
	t      *testing.T
	room   *falseRoom
	folder string
	free   atomic.Int64
	log    []string
	r      *Recording
}

// alone is how long a recording goes on without a question of the application, as documentation/architecture/recorder.md says it.
const alone = 4 * time.Minute

// play runs a test on a clock of its own, so minutes take a moment.
func play(t *testing.T, do func(*stage)) {
	t.Helper()
	playFor(t, 3*time.Hour, do)
}

func playFor(t *testing.T, longest time.Duration, do func(*stage)) {
	t.Helper()
	folder := filepath.Join(t.TempDir(), "r1")
	synctest.Test(t, func(t *testing.T) {
		s := &stage{t: t, room: &falseRoom{}, folder: folder}
		s.free.Store(enough)
		r, err := New(Options{ID: "r1", Folder: folder, MinFree: 1000, Longest: longest,
			Free: func() (int64, error) { return s.free.Load(), nil },
			Log:  func(act, cause string) { s.log = append(s.log, act+" "+cause) }})
		if err != nil {
			t.Fatal(err)
		}
		s.r = r
		if err := r.Enter(t.Context(), s.room.enter, "token"); err != nil {
			t.Fatal(err)
		}
		do(s)
		r.Stop(Asked)
		synctest.Wait()
	})
}

func (s *stage) store() {
	s.t.Helper()
	if err := s.r.Store(0); err != nil {
		s.t.Fatal(err)
	}
}

func (s *stage) wait(d time.Duration) {
	time.Sleep(d)
	synctest.Wait()
}

type entryOf map[string]any

func (s *stage) list() (lines []entryOf) {
	s.t.Helper()
	b, err := os.ReadFile(filepath.Join(s.folder, ListName))
	if err != nil {
		s.t.Fatal(err)
	}
	for _, text := range strings.Split(strings.TrimSpace(string(b)), "\n") {
		var line entryOf
		if err := json.Unmarshal([]byte(text), &line); err != nil {
			s.t.Fatal(err)
		}
		lines = append(lines, line)
	}
	return lines
}

func (s *stage) lines(kind string) (lines []entryOf) {
	s.t.Helper()
	for _, l := range s.list() {
		if l["type"] == kind {
			lines = append(lines, l)
		}
	}
	return lines
}

// files gives how many pictures or sounds each person has in the files, by the list.
func (s *stage) files() map[string]int {
	s.t.Helper()
	owners, stored := map[string]string{}, map[string]int{}
	named := 0
	for _, l := range s.list() {
		switch l["type"] {
		case "track":
			owners[l["track"].(string)] = l["person"].(string)
		case "file":
			named++
			f, err := matroskatest.Read(filepath.Join(s.folder, l["file"].(string)))
			if err != nil {
				s.t.Fatal(err)
			}
			stored[owners[l["track"].(string)]] += len(f.Blocks)
		}
	}
	if all, _ := os.ReadDir(s.folder); len(all) != named+1 {
		s.t.Errorf("%d files are in the folder, the list names %d", len(all), named)
	}
	return stored
}

func microphone(muted bool) Offer { return Offer{"mic", track.Microphone, muted} }

var camera = Offer{"cam", track.Camera, false}

func TestOnlyAYesIsStored(t *testing.T) {
	for _, kind := range []track.Kind{track.Microphone, track.Camera, track.Screen, track.ScreenSound} {
		t.Run(string(kind), func(t *testing.T) {
			play(t, func(s *stage) {
				o := Offer{"o", kind, false}
				s.store()
				for i, answer := range []string{yes, "no", "", "", "", "", ""} {
					s.room.set(fmt.Sprintf("session%d", i), fmt.Sprintf("person%d", i), answer, o)
				}
				s.wait(20 * time.Second)
				if want := []string{"session0/o true"}; !slices.Equal(s.room.asked, want) {
					t.Errorf("the recorder asked for %v", s.room.asked)
				}
				if state := s.r.State(); state.People != 1 {
					t.Errorf("%+v", state)
				}
				s.r.Stop(Asked)
				files := s.files()
				if len(files) != 1 || files["person0"] < 400 {
					t.Errorf("stored: %v", files)
				}
				b, _ := os.ReadFile(filepath.Join(s.folder, ListName))
				for _, name := range []string{"person1", "person2", "person3", "person4", "person5", "person6", "session"} {
					if strings.Contains(string(b), name) {
						t.Errorf("the list names %s", name)
					}
				}
			})
		})
	}
}

// The media server sends only what the recorder wants. When it sends more, the recorder still stores nothing.
func TestPacketsThatNobodyWanted(t *testing.T) {
	play(t, func(s *stage) {
		s.store()
		s.room.set("s1", "ann", "asked", microphone(false))
		s.room.set("s2", "bob", "", microphone(false))
		var stops []func()
		for _, session := range []string{"s1", "s2", "nobody", "s1", "s1", "s1"} { // also more than one person may have
			stops = append(stops, s.room.send(session, "mic"))
		}
		s.wait(10 * time.Second)
		for _, x := range s.r.all() {
			if x.track != nil {
				t.Errorf("%s has a track in the memory", x.person.ID)
			}
		}
		for _, stop := range stops {
			stop()
		}
		s.r.Stop(Asked)
		if files := s.files(); len(files) != 0 {
			t.Errorf("stored: %v", files)
		}
		b, _ := os.ReadFile(filepath.Join(s.folder, ListName))
		if strings.Contains(string(b), "ann") || strings.Contains(string(b), "bob") {
			t.Errorf("the list has a name: %s", b)
		}
	})
}

func TestNothingIsStoredBeforeStore(t *testing.T) {
	play(t, func(s *stage) {
		s.room.set("s1", "ann", yes, microphone(false), camera)
		s.wait(30 * time.Second)
		if all, _ := os.ReadDir(s.folder); len(all) != 0 || len(s.room.asked) != 0 || s.r.State().State != Ready {
			t.Errorf("before: %v, asked %v, %+v", all, s.room.asked, s.r.State())
		}
		s.store()
		s.wait(10 * time.Second)
		if state := s.r.State(); state.State != Running || state.At != 10000 || state.People != 1 || state.Bytes == 0 || state.FreeBytes != enough {
			t.Errorf("%+v", state)
		}
		s.store() // a second time
		s.r.Stop(Asked)
		if start := s.list()[0]; start["type"] != "start" || start["version"] != 1.0 || start["recording"] != "r1" || start["started_at"] != "2000-01-01T00:00:30.000Z" {
			t.Errorf("the first line: %v", start)
		}
		for _, l := range s.lines("track") {
			if at := l["at"].(float64); at > 100 {
				t.Errorf("the first line of a track: %v", l)
			}
		}
	})
}

func TestAYesThatBecomesANo(t *testing.T) {
	for name, stuck := range map[string]bool{"the packets end": false, "the packets go on for a while": true} {
		t.Run(name, func(t *testing.T) {
			play(t, func(s *stage) {
				s.room.stuck = stuck
				s.store()
				s.room.set("s1", "ann", yes, microphone(false), camera)
				s.wait(10 * time.Second)
				s.room.set("s1", "ann", "no", microphone(false), camera)
				before, _ := os.ReadFile(filepath.Join(s.folder, ListName))
				s.room.events.Speaking([]string{"s1"})
				s.wait(8 * time.Second)
				if state := s.r.State(); state.People != 0 {
					t.Errorf("after the no: %+v", state)
				}
				if log := strings.Join(s.log, ","); log != "start ,store " {
					t.Errorf("the log says %q", log)
				}
				if speaking := s.lines("speaking"); len(speaking) != 0 {
					t.Errorf("the list says who spoke after the no: %v", speaking)
				}
				s.room.events.Speaking(nil)
				s.room.set("s1", "ann", yes, microphone(false), camera)
				s.wait(10 * time.Second)
				s.r.Stop(Asked)

				if n := strings.Count(string(before), `"track_end"`); n != 2 {
					t.Errorf("%d tracks ended at the moment of the no", n)
				}
				tracks := s.lines("track")
				if len(tracks) != 4 {
					t.Fatalf("%d tracks: a yes after a no is a new track", len(tracks))
				}
				for _, l := range s.lines("file_end") {
					if from, to := l["from"].(float64), l["to"].(float64); from < 10000 && to > 10000 || from > 10000 && from < 18000 {
						t.Errorf("something of the time of the no is stored: %v", l)
					}
				}
			})
		})
	}
}

// Closing a file can take time. Nobody who said no waits for the file of somebody else.
func TestANoDoesNotWaitForAFile(t *testing.T) {
	room := &falseRoom{}
	r, err := New(Options{ID: "r1", Folder: filepath.Join(t.TempDir(), "r1"), Longest: time.Hour,
		Free: func() (int64, error) { return enough, nil }, Log: func(string, string) {}})
	if err != nil || r.Enter(t.Context(), room.enter, "token") != nil || r.Store(0) != nil {
		t.Fatal(err)
	}
	room.set("s1", "ann", yes, microphone(false), camera)
	for start := time.Now(); r.State().Bytes == 0 && time.Since(start) < 20*time.Second; {
		time.Sleep(10 * time.Millisecond)
	}
	r.list.mu.Lock() // the end of a track writes a line, and now it cannot
	done := make(chan struct{})
	go func() {
		room.set("s1", "ann", "no", microphone(false), camera)
		close(done)
	}()
	time.Sleep(300 * time.Millisecond)
	waiting := 0
	for _, s := range r.all() {
		if s.mu.TryLock() {
			if s.allowed {
				t.Errorf("the %s is still stored", s.kind)
			}
			s.mu.Unlock()
		} else {
			waiting++
		}
	}
	if waiting > 1 {
		t.Errorf("%d tracks wait for the list", waiting)
	}
	r.list.mu.Unlock()
	<-done
	r.Stop(Asked)
}

// ADR 0101: an answer belongs to one connection.
func TestANewConnectionHasNoAnswer(t *testing.T) {
	play(t, func(s *stage) {
		s.store()
		s.room.set("s1", "ann", yes, microphone(false))
		s.wait(5 * time.Second)
		s.room.set("s1", "ann", yes) // gone
		s.room.set("s2", "ann", "", microphone(false))
		s.wait(5 * time.Second)
		if s.r.State().People != 0 {
			t.Error("the new connection is stored without an answer")
		}
		s.room.set("s2", "ann", yes, microphone(false))
		s.wait(5 * time.Second)
		s.r.Stop(Asked)
		if len(s.lines("track")) != 2 || s.files()["ann"] < 400 {
			t.Errorf("%v", s.files())
		}
	})
}

func TestTheListOfAWholeRecording(t *testing.T) {
	play(t, func(s *stage) {
		s.store()
		s.room.set("s1", "ann", yes, microphone(false), camera)
		s.room.set("s2", "bob", "no", microphone(false))
		s.wait(3 * time.Second)
		s.room.events.Speaking([]string{"s1", "s2"})
		s.wait(3 * time.Second)
		s.room.events.Speaking([]string{"s2"})
		s.wait(time.Second)
		s.room.events.Speaking([]string{"s2", "s3"})
		s.wait(time.Second)
		s.room.set("s1", "ann", yes, microphone(true), camera)
		s.wait(2 * time.Second)
		s.room.set("s1", "ann", yes, microphone(false), camera)
		s.wait(2 * time.Second)
		s.r.Stop(Asked)
		var kinds []string
		last := -1.0
		for _, l := range s.list() {
			kinds = append(kinds, l["type"].(string))
			if at, ok := l["at"].(float64); ok && l["type"] != "track" {
				if at < last {
					t.Errorf("the time goes back: %v", l)
				}
				last = at
			}
		}
		slices.Sort(kinds)
		want := "file file file_end file_end off on speaking speaking start stop stored stored track track track_end track_end"
		if got := strings.Join(kinds, " "); got != want {
			t.Errorf("the lines: %s", got)
		}
		speaking := s.lines("speaking")
		if fmt.Sprint(speaking[0]["people"], speaking[1]["people"]) != "[ann] []" {
			t.Errorf("who speaks: %v", speaking)
		}
		for _, l := range s.lines("track_end") {
			if l["reports"].(float64) == 0 || l["lost"] != 0.0 || l["dropped"] != 0.0 || l["full_pictures_asked"] == nil || l["clock_changes"] != 0.0 {
				t.Errorf("the end of a track: %v", l)
			}
		}
		if stop := s.list()[len(s.list())-1]; stop["type"] != "stop" || stop["why"] != "asked" || stop["at"] != 12000.0 {
			t.Errorf("the last line: %v", stop)
		}
		stored := s.lines("stored")[0]
		files := stored["files"].([]any)
		if len(files) != 2 || files[0].(map[string]any)["to"].(float64) < 3000 || files[0].(map[string]any)["bytes"].(float64) == 0 {
			t.Errorf("what is safe after 5 s: %v", stored)
		}
	})
}

func TestAMicrophoneThatIsOffFromTheStart(t *testing.T) {
	play(t, func(s *stage) {
		s.store()
		s.room.set("s1", "ann", yes, microphone(true))
		s.room.set("s2", "bob", "", microphone(true))
		s.wait(3 * time.Second)
		s.r.Stop(Asked)
		if off := s.lines("off"); len(off) != 1 {
			t.Errorf("%v", off)
		}
	})
}

func TestTheEnds(t *testing.T) {
	cases := []struct {
		name string
		do   func(s *stage)
		why  Why
		at   float64
	}{
		{"asked", func(s *stage) { s.wait(time.Second); s.r.Stop(Asked) }, Asked, 1000},
		{"the room ends", func(s *stage) { s.wait(time.Second); s.room.events.Ended(RoomEnded) }, RoomEnded, 1000},
		{"the disk is nearly full", func(s *stage) { s.wait(6 * time.Second); s.free.Store(999) }, DiskFull, 10000},
		{"nobody asks", func(s *stage) {}, NotAsked, 240100},
		{"it is too long", func(s *stage) {}, TooLong, 180000},
		{"the media server is away", func(s *stage) { s.wait(5 * time.Second); s.room.events.Lost() }, Connection, 35100},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			longest := 3 * time.Hour
			if c.why == TooLong {
				longest = 3 * time.Minute
			}
			playFor(t, longest, func(s *stage) {
				s.store()
				s.room.set("s1", "ann", yes, microphone(false))
				c.do(s)
				<-s.r.Done()
				state := s.r.State()
				if state.State != Stopped || state.Why != c.why || float64(state.At) != c.at || state.People != 0 || state.Bytes == 0 || !s.room.left {
					t.Errorf("%+v, left the room: %v", state, s.room.left)
				}
				list := s.list()
				if stop := list[len(list)-1]; stop["why"] != string(c.why) || stop["at"] != c.at {
					t.Errorf("the last line: %v", stop)
				}
				if s.files()["ann"] == 0 || len(s.lines("file_end")) != 1 {
					t.Error("the file is not closed")
				}
				if again := s.r.Stop(Asked); again != state {
					t.Errorf("a second stop changes it: %+v", again)
				}
				if s.r.room != nil || len(s.r.clocks) != 0 || len(s.r.all()) != 0 {
					t.Error("an ended recording keeps its room in the memory")
				}
				if s.r.Store(0) != ErrEnded {
					t.Error("an ended recording began again")
				}
				s.room.events.Changed()
				s.room.events.Back()
			})
		})
	}
}

func TestAQuestionKeepsItRunning(t *testing.T) {
	play(t, func(s *stage) {
		s.store()
		for range 5 {
			s.wait(alone - time.Second)
			if state := s.r.State(); state.State != Running {
				t.Fatalf("%+v", state)
			}
		}
	})
}

// A question at the last moment counts in full. One that comes a moment later finds a recording that is over, with every file whole.
func TestAQuestionAroundTheLastMoment(t *testing.T) {
	const beat = 100 * time.Millisecond // it looks at the time so often
	for name, c := range map[string]struct {
		asked time.Duration // after the start
		over  time.Duration // when the recording is over
	}{
		"just before": {alone, 2*alone + beat},
		"just after":  {alone + 2*beat, alone + beat},
	} {
		t.Run(name, func(t *testing.T) {
			play(t, func(s *stage) {
				s.store()
				begin := time.Now()
				s.room.set("s1", "ann", yes, microphone(false), camera)
				s.wait(c.asked)
				s.room.mu.Lock()
				left := s.room.left
				s.room.mu.Unlock()
				if state, runs := s.r.State(), c.asked < c.over; (state.State == Running) != runs || left == runs || (state.Why == NotAsked) == runs {
					t.Fatalf("the question after %s: %+v, left the room: %v", c.asked, state, left)
				}
				<-s.r.Done()
				if after := time.Since(begin).Truncate(beat); after != max(c.asked, c.over) {
					t.Errorf("it ended after %s", after)
				}
				state, end := s.r.State(), float64(c.over.Milliseconds())
				if state.State != Stopped || state.Why != NotAsked || float64(state.At) != end || !s.room.left {
					t.Errorf("%+v, left the room: %v", state, s.room.left)
				}
				list, files := s.list(), s.lines("file_end")
				if stop := list[len(list)-1]; stop["type"] != "stop" || stop["why"] != string(NotAsked) || stop["at"] != end {
					t.Errorf("the last line: %v", stop)
				}
				if len(files) != 2 || s.files()["ann"] == 0 {
					t.Fatalf("the files: %v", files)
				}
				for _, f := range files {
					if to := f["to"].(float64); to < end-1000 || to > end {
						t.Errorf("the recording ends at %v, and a file at %v", end, to)
					}
				}
			})
		})
	}
}

func TestAShortOutageIsAGap(t *testing.T) {
	play(t, func(s *stage) {
		s.store()
		s.wait(4 * time.Second)
		s.room.events.Lost()
		s.wait(20 * time.Second)
		s.room.events.Lost() // it tries another way
		s.wait(5 * time.Second)
		s.room.events.Back()
		s.wait(60 * time.Second)
		if s.r.State().State != Running {
			t.Error("it stopped")
		}
		s.r.Stop(Asked)
		if gap := s.lines("gap"); len(gap) != 1 || gap[0]["from"] != 4000.0 || gap[0]["to"] != 29000.0 {
			t.Errorf("%v", gap)
		}
	})
}

func TestNobodyIsStoredWhileTheMediaServerIsAway(t *testing.T) {
	play(t, func(s *stage) {
		s.store()
		s.room.set("s1", "p1", yes, microphone(false), camera)
		s.room.set("s2", "p2", yes, camera)
		s.wait(4 * time.Second)
		s.room.events.Lost() // the packets go on
		s.wait(100 * time.Millisecond)
		if state := s.r.State(); state.People != 0 || !state.Away || state.State != Running {
			t.Errorf("%+v", state)
		}
		if len(s.r.clocks) != 2 {
			t.Error("the people lost their clocks")
		}
		before := s.files()
		s.wait(10 * time.Second)
		if after := s.files(); after["p1"] != before["p1"] || after["p2"] != before["p2"] || after["p1"] == 0 || after["p2"] == 0 {
			t.Errorf("%v, and then %v", before, after)
		}
		s.room.mu.Lock() // a no in the meantime
		first := s.room.people[0]
		s.room.mu.Unlock()
		if err := s.room.says(first.Session, first.ID, "no", first.Offers...); err != nil {
			t.Error(err)
		}
		s.room.events.Back()
		s.wait(4 * time.Second)
		if state := s.r.State(); state.People != 1 || state.Away {
			t.Errorf("%+v", state)
		}
		if after := s.files(); after["p1"] != before["p1"] || after["p2"] <= before["p2"] {
			t.Errorf("%v, and after it came back %v", before, after)
		}
	})
}

func TestAnOutageThatBeganBeforeStore(t *testing.T) {
	play(t, func(s *stage) {
		s.room.events.Lost()
		s.wait(2 * time.Second)
		s.store()
		s.wait(3 * time.Second)
		s.room.events.Back()
		s.r.Stop(Asked)
		if gap := s.lines("gap"); len(gap) != 1 || gap[0]["from"] != 0.0 || gap[0]["to"] != 3000.0 {
			t.Errorf("%v", gap)
		}
	})
	play(t, func(s *stage) {
		s.room.events.Lost()
		s.wait(2 * time.Second)
		if state := s.r.State(); state.State != Ready || !state.Away {
			t.Errorf("%+v", state)
		}
		s.store()
		s.wait(3 * time.Second)
		if state := s.r.Stop(Asked); state.Away {
			t.Errorf("an ended recording waits for nothing: %+v", state)
		}
		if gap := s.lines("gap"); len(gap) != 1 || gap[0]["from"] != 0.0 || gap[0]["to"] != 3000.0 {
			t.Errorf("%v", gap)
		}
	})
}

func TestReadyWithoutStoreLeavesByItself(t *testing.T) {
	play(t, func(s *stage) {
		begin := time.Now()
		<-s.r.Done()
		if after := time.Since(begin); after < time.Minute || after > 61*time.Second {
			t.Errorf("it left after %s", after)
		}
		if state := s.r.State(); state.Why != NotAsked || state.At != 0 || !s.room.left {
			t.Errorf("%+v", state)
		}
		if _, err := os.Stat(s.folder); !os.IsNotExist(err) {
			t.Error("an empty folder stays")
		}
	})
}

func TestTheDiskGivesAnError(t *testing.T) {
	t.Run("a new file", func(t *testing.T) {
		play(t, func(s *stage) {
			s.store()
			if err := os.Mkdir(filepath.Join(s.folder, "t1-1.mkv"), 0o700); err != nil {
				t.Fatal(err)
			}
			s.room.set("s1", "ann", yes, microphone(false))
			<-s.r.Done()
			if state := s.r.State(); state.Why != WriteError || state.At > 4000 {
				t.Errorf("%+v", state)
			}
			if stop := s.lines("stop"); len(stop) != 1 || stop[0]["why"] != "write" {
				t.Errorf("%v", stop)
			}
		})
	})
	t.Run("the list", func(t *testing.T) {
		play(t, func(s *stage) {
			s.store()
			s.r.list.file.Close()
			s.room.set("s1", "ann", yes, microphone(false))
			<-s.r.Done()
			if state := s.r.State(); state.Why != WriteError || !slices.Contains(s.log, "write failed") {
				t.Errorf("%+v, %v", state, s.log)
			}
		})
	})
	t.Run("the free space is not known", func(t *testing.T) {
		play(t, func(s *stage) {
			s.r.Free = func() (int64, error) { return 0, os.ErrInvalid }
			s.store()
			<-s.r.Done()
			if state := s.r.State(); state.Why != WriteError {
				t.Errorf("%+v", state)
			}
		})
	})
}

// The file of somebody who said no is closed. The recorder makes sure that the disk has it, as it does with the open ones.
func TestAClosedFileGoesToTheDiskToo(t *testing.T) {
	play(t, func(s *stage) {
		s.store()
		s.room.set("s1", "ann", yes, microphone(false))
		s.room.set("s2", "bob", yes, microphone(false))
		s.wait(5500 * time.Millisecond)
		s.room.set("s1", "ann", "no", microphone(false))
		s.wait(100 * time.Millisecond)
		if err := os.Remove(filepath.Join(s.folder, s.lines("file_end")[0]["file"].(string))); err != nil {
			s.t.Fatal(err)
		}
		s.wait(10 * time.Second)
		if state := s.r.State(); state.State != Stopped || state.Why != WriteError {
			t.Errorf("%+v", state)
		}
	})
}

func TestTooManyTracksOfOnePerson(t *testing.T) {
	play(t, func(s *stage) {
		s.store()
		var offers []Offer
		for i := range 5 {
			offers = append(offers, Offer{fmt.Sprintf("cam%d", i), track.Camera, false})
		}
		s.room.set("s1", "ann", yes, append(offers, microphone(false))...)
		s.wait(5 * time.Second)
		s.r.Stop(Asked)
		if tracks, refused := s.lines("track"), s.lines("refused"); len(tracks) != 3 || len(refused) != 1 || refused[0]["cause"] != "too_many" || refused[0]["person"] != "ann" || refused[0]["kind"] != "camera" {
			t.Errorf("%d tracks, %v", len(tracks), refused)
		}
	})
}

func TestACodecThatCannotBeStored(t *testing.T) {
	play(t, func(s *stage) {
		s.room.mime = "video/VP9"
		s.store()
		s.room.set("s1", "ann", yes, camera, microphone(false))
		s.wait(5 * time.Second)
		s.r.Stop(Asked)
		if refused := s.lines("refused"); len(refused) != 1 || refused[0]["cause"] != "codec" || len(s.lines("track")) != 1 {
			t.Errorf("%v", s.list())
		}
	})
}

func TestATrackThatBreaksEndsAlone(t *testing.T) {
	play(t, func(s *stage) {
		s.store()
		s.room.set("s1", "ann", yes, camera, microphone(false))
		s.wait(5 * time.Second)
		for _, x := range s.r.all() {
			if x.kind == track.Camera {
				x.mu.Lock()
				x.track.Options.Listener = nil
				x.mu.Unlock()
				x.guarded(func(int64) { panic("a strange packet") })
			}
		}
		s.wait(5 * time.Second)
		if s.r.State().State != Running || !slices.Contains(s.log, "track broken") {
			t.Errorf("the recording stopped, or the log does not say it: %v", s.log)
		}
		if strings.Contains(strings.Join(s.log, ","), "ann") {
			t.Errorf("the log has a name: %v", s.log)
		}
		s.r.Stop(Asked)
		if s.files()["ann"] < 480 {
			t.Errorf("the sound: %v", s.files())
		}
	})
}

func TestTheLogHasNoName(t *testing.T) {
	play(t, func(s *stage) {
		s.store()
		s.room.set("session-ann", "ann", yes, camera, microphone(false))
		s.wait(5 * time.Second)
		s.r.Stop(Asked)
		if got := strings.Join(s.log, ","); got != "start ,store ,stop asked" {
			t.Errorf("the log: %s", got)
		}
	})
}
