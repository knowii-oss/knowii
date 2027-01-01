package film

import (
	"fmt"
	"math/rand/v2"
	"slices"
	"strings"
	"testing"

	"github.com/knowii-oss/knowii/media/internal/track"
)

const folder = "abcdefghij0123456789" // of the recording of the tests

// file is a file of a test, with its times in seconds.
func file(name, person string, kind track.Kind, from, to float64, off ...[]int64) File {
	f := File{Name: name + ".mkv", Person: person, Kind: kind, From: int64(from * second), To: int64(to * second), Off: off}
	if !kind.Sound() {
		f.Width, f.Height = 640, 360
	}
	return f
}

func talks(times ...float64) (all []turn) {
	for i := 0; i < len(times); i += 2 {
		all = append(all, turn{int64(times[i] * second), int64(times[i+1] * second)})
	}
	return all
}

// tell writes the shots in a short way: the second of each one, then its boxes. A screen is in brackets, and a card has a star.
func tell(shots []shot) string {
	var all []string
	for _, s := range shots {
		one := fmt.Sprintf("%.4g", float64(s.From)/fps)
		for _, b := range s.Boxes {
			switch {
			case b.Screen:
				one += " [" + b.Person + "]"
			case b.File == "":
				one += " " + b.Person + "*"
			default:
				one += " " + b.Person
			}
		}
		all = append(all, one)
	}
	return strings.Join(all, " | ")
}

func TestWhoIsSeen(t *testing.T) {
	const cam, mic, screen = track.Camera, track.Microphone, track.Screen
	ben, ana := file("t1-1", "ben", cam, 0, 200), file("t2-1", "ana", cam, 0, 200)
	for _, c := range []struct {
		what  string
		files []File
		turns map[string][]turn
		want  string
	}{
		{"nobody spoke yet: who has a camera", []File{ben, ana, file("t3-1", "cem", mic, 0, 200)}, nil, "0 ana ben"},
		{"nobody has a camera", []File{file("t1-1", "ben", mic, 0, 200), file("t2-1", "ana", mic, 0, 200)}, nil, "0 ana* ben*"},
		{"four at most, the ones who came first", []File{file("t1-1", "a", cam, 4, 200), file("t2-1", "b", cam, 3, 200), file("t3-1", "c", cam, 2, 200), file("t4-1", "d", cam, 1, 200), file("t5-1", "e", cam, 0, 200)},
			nil, "0 e | 4 e d c b"},
		{"who spoke in the last minute", []File{ben, ana}, map[string][]turn{"ben": talks(0, 10), "ana": talks(20, 90)}, "0 ben | 20 ben ana | 70 ana"},
		{"the last one who spoke stays", []File{ben, ana}, map[string][]turn{"ben": talks(0, 10)}, "0 ben"},
		{"nobody changes place", []File{ben, ana}, map[string][]turn{"ben": talks(10, 15, 30, 35), "ana": talks(0, 5, 20, 25)}, "0 ana | 10 ana ben | 85 ben"},
		{"a picture stays four seconds", []File{ben, ana, file("t3-1", "cem", cam, 0, 200)}, map[string][]turn{"ben": talks(0, 200), "ana": talks(10, 12), "cem": talks(11, 13)}, "0 ben | 10 ben ana | 14 ben ana cem | 72 ben cem | 76 ben"},
		{"a person who goes changes it at once", []File{ben, file("t2-1", "ana", cam, 0, 11)}, map[string][]turn{"ben": talks(0, 200), "ana": talks(10, 11)}, "0 ben | 10 ben ana | 11 ben"},
		{"a no, and a yes again", []File{ben, file("t2-1", "ana", mic, 0, 20), file("t3-1", "ana", mic, 30, 200)}, map[string][]turn{"ben": talks(0, 200), "ana": talks(5, 20)}, "0 ben | 5 ben ana* | 20 ben | 30 ben ana* | 80 ben"},
		{"a camera that is off", []File{file("t1-1", "ben", cam, 0, 200, []int64{50000, 60000}), file("t2-1", "ben", mic, 0, 200)}, nil, "0 ben | 50 ben* | 60 ben"},
		{"a camera that begins in a moment", []File{file("t1-1", "ben", mic, 1, 200), file("t2-1", "ben", cam, 1.9, 200)}, nil, "0 | 1 ben"},
		{"a camera that begins later", []File{file("t1-1", "ben", mic, 0, 200), file("t2-1", "ben", cam, 6, 200)}, nil, "0 ben* | 5 ben"},
		{"another size of the camera", []File{file("t1-1", "ben", cam, 0, 20), file("t1-2", "ben", cam, 20.2, 200)}, nil, "0 ben | 20 ben"},
		{"no pictures between two files of a camera", []File{file("t1-1", "ben", cam, 0, 20, []int64{20000, 38000}), file("t1-2", "ben", cam, 38, 200, []int64{20000, 38000}), file("t2-1", "ben", mic, 0, 200)}, nil,
			"0 ben | 20 ben* | 38 ben"},
		{"a shared screen, with the one who shares it", []File{ben, ana, file("t3-1", "ana", screen, 10, 30)}, map[string][]turn{"ben": talks(0, 200)}, "0 ben | 10 [ana] ben ana | 30 ben"},
		{"who shares without a camera and without a word", []File{ben, file("t3-1", "ana", screen, 10, 30)}, nil, "0 ben | 10 [ana] ana* | 30 ben"},
		{"two screens: the one that began last", []File{ben, ana, file("t3-1", "ben", screen, 10, 50), file("t4-1", "ana", screen, 20, 40)}, map[string][]turn{"ben": talks(0, 200)},
			"0 ben | 10 [ben] ben | 20 [ana] ben ana | 40 [ben] ben | 50 ben"},
		{"a screen of another size goes on", []File{ben, file("t3-1", "ben", screen, 10, 20), file("t3-2", "ben", screen, 20.2, 40)}, nil, "0 ben | 10 [ben] ben | 20.2 [ben] ben | 40 ben"},
		{"the last picture of a screen stays until its next size", []File{ben, file("t3-1", "ben", screen, 10, 20), file("t3-3", "ben", screen, 33, 50)}, nil, "0 ben | 10 [ben] ben | 33 [ben] ben | 50 ben"},
		{"a screen that is off before its next size", []File{ben, file("t3-1", "ben", screen, 10, 20, []int64{25000, 30000}), file("t3-2", "ben", screen, 33, 50)}, nil, "0 ben | 10 [ben] ben | 25 ben | 33 [ben] ben | 50 ben"},
		{"a screen that is off", []File{ben, file("t3-1", "ben", screen, 10, 40, []int64{20000, 30000})}, nil, "0 ben | 10 [ben] ben | 20 ben | 30 [ben] ben | 40 ben"},
	} {
		r := Recording{Folder: folder, End: 90000, Files: c.files}
		if got := tell(newStage(1600, 900, r, c.turns).shots(0, 90*fps)); got != c.want {
			t.Errorf("%s:\n got %s\nwant %s", c.what, got, c.want)
		}
	}
}

func TestThePlaces(t *testing.T) {
	for _, size := range [][2]int{{1600, 900}, {640, 360}} {
		for people := 1; people <= 4; people++ {
			for _, screen := range [][2]int{{}, {1920, 1080}, {1440, 900}, {400, 900}, {3000, 200}} {
				r := Recording{Folder: folder, End: 60000}
				for i := range people {
					r.Files = append(r.Files, file(fmt.Sprintf("t%d-1", i+1), fmt.Sprintf("p%d", i), track.Camera, 0, 60))
				}
				if screen[0] > 0 {
					shared := file("t9-1", "p0", track.Screen, 0, 60)
					shared.Width, shared.Height = screen[0], screen[1]
					r.Files = append(r.Files, shared)
				}
				turns := map[string][]turn{}
				for i := range people {
					turns[fmt.Sprintf("p%d", i)] = talks(0, 60)
				}
				boxes := newStage(size[0], size[1], r, turns).shots(0, 60)[0].Boxes
				what := fmt.Sprintf("%v with %d people and the screen %v", size, people, screen)
				if n := len(boxes); n != people && screen[0] == 0 || screen[0] > 0 && n != people+1 {
					t.Errorf("%s: %d boxes", what, n)
				}
				inFrame(t, what, boxes, size[0], size[1])
				if screen == [2]int{1920, 1080} && size[0] == 1600 && (boxes[0].W != 1328 || boxes[0].H != 746 || boxes[0].Y != 76) {
					t.Errorf("%s: the screen is %+v", what, boxes[0])
				}
				if screen[0] > 0 { // together they are in the middle
					top, end, left, right := size[1], 0, size[0], 0
					for _, b := range boxes {
						top, end, left, right = min(top, b.Y), max(end, b.Y+b.H), min(left, b.X), max(right, b.X+b.W)
					}
					if d := top - (size[1] - end); d < -6 || d > 6 {
						t.Errorf("%s: %d above and %d below", what, top, size[1]-end)
					}
					if d := left - (size[0] - right); d < -6 || d > 6 {
						t.Errorf("%s: %d left and %d right", what, left, size[0]-right)
					}
				}
			}
		}
	}
}

func inFrame(t *testing.T, what string, boxes []box, w, h int) {
	t.Helper()
	for i, b := range boxes {
		if b.X < 0 || b.Y < 0 || b.X+b.W > w || b.Y+b.H > h || b.W < 2 || b.H < 2 || (b.X|b.Y|b.W|b.H)&1 != 0 {
			t.Errorf("%s: %+v is outside", what, b)
		}
		for _, o := range boxes[:i] {
			if b.X < o.X+o.W && o.X < b.X+b.W && b.Y < o.Y+o.H && o.Y < b.Y+b.H {
				t.Errorf("%s: %+v covers %+v", what, b, o)
			}
		}
	}
}

// A thousand sessions by chance. Whatever happens in them, no box, no card and no name is there for a moment in which its person has no
// file, and no file is asked for a time that the order does not give.
func TestNoBoxOutsideAYes(t *testing.T) {
	for seed := range uint64(1000) {
		dice := rand.New(rand.NewPCG(seed, 1))
		r := Recording{Folder: folder, End: 60000}
		turns := map[string][]turn{}
		allowed := map[string][]span{} // when each person may be there
		for n := range 2 + dice.IntN(12) {
			person := fmt.Sprintf("p%d", dice.IntN(6))
			kind := []track.Kind{track.Camera, track.Microphone, track.Screen}[dice.IntN(3)]
			from := dice.Int64N(50000)
			to := from + 70 + dice.Int64N(60000-from-70)
			var off [][]int64
			if dice.IntN(3) == 0 {
				off = [][]int64{{from + dice.Int64N(5000), from + 5000 + dice.Int64N(5000)}}
			}
			f := file(fmt.Sprintf("t%d-1", n), person, kind, 0, 0, off...)
			f.From, f.To = from, to
			r.Files = append(r.Files, f)
			if dice.IntN(3) == 0 && to < 55000 { // another size of the same track, after a while
				f.Name, f.From, f.To = fmt.Sprintf("t%d-2.mkv", n), to+dice.Int64N(3000), 60000
				r.Files, to = append(r.Files, f), f.To
			}
			a, b := frames(from, to)
			allowed[person] = append(allowed[person], span{a, b})
			if at := dice.Int64N(55000); dice.IntN(2) == 0 {
				turns[person] = append(turns[person], turn{at, at + 1500 + dice.Int64N(9000)})
			}
		}
		stage := newStage(1600, 900, r, turns)
		shots, end := stage.shots(0, 900), 0
		for i, s := range shots {
			if s.From != end || s.To <= s.From {
				t.Fatalf("seed %d: a shot from %d to %d after %d", seed, s.From, s.To, end)
			}
			end = s.To
			inFrame(t, fmt.Sprintf("seed %d", seed), s.Boxes, 1600, 900)
			for _, b := range s.Boxes {
				for f := s.From; f < s.To; f++ {
					if !slices.ContainsFunc(allowed[b.Person], func(a span) bool { return a.has(f) }) {
						t.Fatalf("seed %d: %s is there at %d", seed, b.Person, f)
					}
					if b.File == "" {
						continue
					}
					own := stage.files[slices.IndexFunc(stage.files, func(o *seen) bool { return o.Name == b.File })]
					if own.Person != b.Person || f >= own.at.To && !(b.Screen && own.whole.has(f)) || f < own.at.From-soon && !own.whole.has(f) || b.Screen && f < own.at.From || own.isOff(f) {
						t.Fatalf("seed %d: %s shows %s at %d", seed, b.Person, b.File, f)
					}
				}
			}
			if i > 0 && s.From-shots[i-1].From < holdFor && !stage.goes(shots[i-1].Boxes, s.From) {
				t.Fatalf("seed %d: the picture of %d stays only to %d", seed, shots[i-1].From, s.From)
			}
		}
		if end != 900 {
			t.Fatalf("seed %d: the shots end at %d", seed, end)
		}
	}
}

// When a camera sends no picture for more than two seconds, its person is a card, and nothing comes and goes.
func TestACameraWithoutPictures(t *testing.T) {
	for _, c := range []struct {
		what string
		seen []turn
		want [][]int64
	}{
		{"all the time", talks(0, 60), nil},
		{"two seconds are nothing", talks(0, 20, 22, 60), nil},
		{"more than two seconds", talks(0, 20, 22.1, 60), [][]int64{{20000, 24000}}},
		{"two times, in any order", talks(23, 40, 0, 20, 58, 90), [][]int64{{20000, 24000}, {40000, 58000}}},
		{"pictures for a moment between two times", talks(0, 20, 25, 28.9, 40, 60), [][]int64{{20000, 40000}}},
		{"pictures for four seconds", talks(0, 20, 25, 29, 40, 60), [][]int64{{20000, 25000}, {29000, 40000}}},
		{"pictures for a moment after the card", talks(0, 20, 22.5, 27, 40, 60), [][]int64{{20000, 40000}}},
		{"half of the time around them", talks(0, 20, 22.5, 27.5, 40, 60), [][]int64{{20000, 24000}, {28000, 40000}}},
		{"less than half, by a moment", talks(0, 20, 22.5, 27.4, 40, 60), [][]int64{{20000, 40000}}},
		{"a moment in a camera that works before and after it", talks(0, 60, 63.5, 66, 69.5, 120), [][]int64{{60000, 64000}}},
		{"the last picture stays until the next one", talks(0, 20, 22.5, 27, 29.5, 60), [][]int64{{20000, 24000}}},
		{"and for four seconds at most", talks(0, 20, 22.5, 27.5, 31.5, 60), [][]int64{{20000, 24000}}},
		{"then the card comes once its time is over", talks(0, 20, 22.5, 27.5, 31.6, 60), [][]int64{{20000, 24000}, {28000, 32000}}},
		{"pictures that are over before the card", talks(0, 20, 22.1, 23.9, 26.1, 60), [][]int64{{20000, 26100}}},
		{"pictures for a moment at the start", talks(5, 6, 10, 60), [][]int64{{0, 10000}}},
		{"pictures for a moment at the end", talks(0, 20, 30, 31), [][]int64{{20000, 32000}}},
		{"the last card has its time", talks(0, 20, 22.1, 22.5), [][]int64{{20000, 24000}}},
		{"the first card has its time", talks(0, 1, 3.5, 60), [][]int64{{0, 4000}}},
		{"the first card counts before what follows it", talks(0, 1, 3.5, 7.5, 14, 60), [][]int64{{0, 14000}}},
		{"and it is over when enough follows", talks(0, 1, 3.5, 7.5, 10, 60), [][]int64{{0, 4000}}},
		{"a camera that is on for a moment", talks(5, 6), nil},
	} {
		if got := quiet(c.seen); !slices.EqualFunc(got, c.want, slices.Equal) {
			t.Errorf("%s: %v, want %v", c.what, got, c.want)
		}
	}
}

// A camera that comes and goes is seen about as long as it sends pictures, and neither its picture nor its card is there for a moment only.
func TestACameraThatComesAndGoes(t *testing.T) {
	for _, c := range []struct {
		what         string
		with, none   float64
		least, atAll float64 // of its time, in percent
	}{
		{"65 percent of the time", 3.9, 2.1, 60, 75},
		{"70 percent of the time", 5, 2.1, 65, 80},
		{"more than half of the time", 2.6, 2.2, 50, 75},
		{"40 percent of the time", 2, 3, 0, 0},
		{"each three seconds", 3, 3, 0, 0},
	} {
		var times []float64
		end := 0.0
		for at := 0.0; at < 600; at += c.with + c.none {
			end = at + c.with
			times = append(times, at, end)
		}
		off := quiet(talks(times...))
		seen, last := int64(0), int64(0)
		for i, o := range off {
			if picture := o[0] - last; i > 0 && picture < 4000 || o[1]-o[0] < 4000 {
				t.Errorf("%s: %d ms with the picture, then %d ms with the card", c.what, picture, o[1]-o[0])
			}
			seen, last = seen+o[0]-last, o[1]
		}
		seen += max(0, int64(end*1000)-last)
		if got := float64(seen) / end / 10; got < c.least || got > c.atAll {
			t.Errorf("%s: seen %.0f percent of the time", c.what, got)
		} else {
			t.Logf("%s: seen %.0f percent of the time, %d cards", c.what, got, len(off))
		}
	}
}

// The card of a camera without pictures has its four seconds also when something else changes the picture in that time.
func TestTheCardHasItsTime(t *testing.T) {
	cameras := []File{file("t1-1", "ben", track.Camera, 0, 200, quiet(talks(0, 20, 22.1, 200))...), file("t2-1", "ana", track.Camera, 0, 200, quiet(talks(0, 22.5, 40, 200))...)}
	both := map[string][]turn{"ben": talks(0, 200), "ana": talks(0, 200)}
	got := tell(newStage(640, 360, Recording{Folder: folder, End: 200000, Files: cameras}, both).shots(0, 60*fps))
	if want := "0 ana ben | 20 ana ben* | 22.47 ana* ben* | 26.47 ana* ben | 40 ana ben"; got != want {
		t.Errorf("%s, want %s", got, want)
	}
}

// A screen that begins just after a picture began waits until that one had its time.
func TestAScreenWaitsForItsTurn(t *testing.T) {
	files := []File{file("t1-1", "ben", track.Camera, 0, 200), file("t2-1", "ben", track.Screen, 10, 50), file("t3-1", "ana", track.Screen, 12, 40)}
	got := tell(newStage(640, 360, Recording{Folder: folder, End: 60000, Files: files}, nil).shots(0, 30*fps))
	if want := "0 ben | 10 [ben] ben | 14 [ana] ana*"; got != want {
		t.Errorf("%s, want %s", got, want)
	}
}

// A person with two cameras at one time is seen with the one that began last.
func TestTheCameraThatBeganLast(t *testing.T) {
	files := []File{file("t1-1", "ben", track.Camera, 0, 200), file("t2-1", "ben", track.Camera, 20, 200)}
	s := newStage(640, 360, Recording{Folder: folder, End: 200000, Files: files}, nil)
	if got := s.camera("ben", 30*fps); got != "t2-1.mkv" {
		t.Errorf("ben is seen with %s", got)
	}
}

func TestStretches(t *testing.T) {
	files := func(times ...float64) (all []File) {
		for i := 0; i < len(times); i += 2 {
			all = append(all, file(fmt.Sprintf("t%d-1", i+1), "ben", track.Microphone, times[i], times[i+1]))
		}
		return all
	}
	for _, c := range []struct {
		what   string
		all    []Recording
		want   []stretch
		length int
	}{
		{"one", []Recording{{End: 60000, Files: files(0, 60)}}, []stretch{{0, 0, 900, 0}}, 900},
		{"a short hole stays", []Recording{{End: 60000, Files: files(0, 20, 25, 60)}}, []stretch{{0, 0, 900, 0}}, 900},
		{"a long hole takes two seconds", []Recording{{End: 60000, Files: files(0, 20, 30, 60)}}, []stretch{{0, 0, 330, 0}, {0, 450, 900, 330}}, 780},
		{"at the start and at the end", []Recording{{End: 60000, Files: files(10, 20)}}, []stretch{{0, 0, 30, 0}, {0, 150, 330, 30}}, 210},
		{"two recordings, a second between them", []Recording{{End: 60000, Files: files(0, 60)}, {End: 10000, Files: files(0, 10)}}, []stretch{{0, 0, 900, 0}, {1, 0, 150, 915}}, 1065},
		{"nobody at all", []Recording{{End: 60000}}, []stretch{{0, 0, 30, 0}}, 30},
	} {
		if got, length := stretches(c.all); !slices.Equal(got, c.want) || length != c.length {
			t.Errorf("%s: %v and %d, want %v and %d", c.what, got, length, c.want, c.length)
		}
	}
}
