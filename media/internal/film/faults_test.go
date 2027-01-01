package film

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"math"
	"math/bits"
	"math/rand/v2"
	"os"
	"path/filepath"
	"runtime"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/knowii-oss/knowii/media/internal/codec"
	"github.com/knowii-oss/knowii/media/internal/matroska"
	"github.com/knowii-oss/knowii/media/internal/track"
)

// pausing writes a sound that is there two times, with nothing between them, as a microphone that is off. It is a tone, loud in the first
// second of each time.
func (s *session) pausing(file string, tone float64, times ...turn) {
	var list strings.Builder
	for i, one := range times {
		part := fmt.Sprintf("part-%d-%s", i, file)
		s.sound(part, 0, one.To-one.From, func(at float64) float64 {
			return map[bool]float64{true: 0.3, false: 0.02}[at < 1] * math.Sin(2*math.Pi*tone*at)
		})
		next := one.To
		if i+1 < len(times) {
			next = times[i+1].From
		}
		fmt.Fprintf(&list, "file '%s'\nduration %s\n", s.path(part), sec(next-one.From))
	}
	s.make(os.WriteFile(s.path(file)+".list", []byte(list.String()), 0o600))
	tool(s.t, "-f", "concat", "-safe", "0", "-i", s.path(file)+".list", "-c", "copy", "-output_ts_offset", sec(times[0].From), "-f", "matroska", s.path(file))
}

// A microphone is off for most of an hour. FFmpeg would hold the whole pause in its memory, and lose the time after 46 minutes of it.
func TestAMicrophoneThatIsOffForLong(t *testing.T) {
	t.Parallel()
	const end = 3010000
	s := newSession(t, end)
	f := File{Kind: track.Microphone, Codec: codec.Opus, From: 1000, To: 3009000, Name: s.newTrack()}
	s.pausing(f.Name, 1000, turn{1000, 4000}, turn{3005000, 3009000})
	s.add("ben", f)
	m := s.maker()
	most := s.memories(m)
	r := &run{Maker: m, order: s.order}
	s.make(r.look())
	h, err := r.listen(context.Background())
	s.make(err)
	s.make(r.look())
	l, err := r.whole(context.Background(), s.path(f.Name), f, r.missing[0])
	s.make(err)
	if len(l) < 30070 || len(l) > 30085 || decibel(l[30045]) < -20 || decibel(l[30035]) > -100 || decibel(l[1000]) > -100 || decibel(l[5]) < -20 {
		t.Errorf("%d steps, %.0f, %.0f and %.0f dB", len(l), decibel(l[5]), decibel(l[30035]), decibel(l[30045]))
	}
	voices := r.voices([]stretch{{From: 0, To: end * fps / second}}, h)
	if len(voices) != 2 || voices[1].at < 3004900 || voices[1].at > 3005100 || voices[1].at != voices[1].from || r.missingMs() != 0 {
		t.Errorf("%+v, and %d ms are missing", voices, r.missingMs())
	}
	if n := most(); n < 1 || n > 100 {
		t.Errorf("FFmpeg takes %d MB for the pause", n)
	}
}

// A person who comes late speaks when they speak, and not later.
func TestTheTurnsOfAPersonWhoComesLate(t *testing.T) {
	t.Parallel()
	s := newSession(t, 60000)
	s.stays([]stay{{person: "ana", yes: 29900, no: 60000, level: 0.4, talk: []turn{{36000, 44000}}}}, tail)
	r := &run{Maker: s.maker(), order: s.order}
	s.make(r.look())
	h, err := r.listen(context.Background())
	s.make(err)
	if got := h.turns[0]["ana"]; len(got) != 1 || got[0].From < 35500 || got[0].From > 35900 || got[0].To < 43500 || got[0].To > 44100 {
		t.Errorf("ana speaks from 36 to 44 seconds, and is heard at %v", got)
	}
}

func TestTheSoundAfterAPause(t *testing.T) {
	t.Parallel()
	s := newSession(t, 22000)
	f := File{Kind: track.Microphone, Codec: codec.Opus, From: 1000, To: 21500, Name: s.newTrack()}
	s.pausing(f.Name, guests["ben"].tone, turn{1000, 4000}, turn{17000, 22000})
	s.add("ben", f)
	if got := s.makes(s.maker()); got.MissingMs != 0 {
		t.Errorf("%d ms are missing", got.MissingMs)
	}
	heard := heart(t, s.film()).heard["ben"]
	want := func(i int) bool { return i >= 10 && i < 40 || i >= 170 && i < 215 }
	for i := range 220 {
		if edge := i < 0 || want(i) != want(i-1) || want(i) != want(i+1); !edge && slices.Contains(heard, i) != want(i) {
			t.Errorf("the tenth %d: heard %v", i, !want(i))
		}
	}
}

// failing is an FFmpeg that is killed at the first calls that have a word.
func (s *session) failing(m *Maker, word string, times int) {
	count := filepath.Join(s.root, "count")
	m.FFmpeg = filepath.Join(s.root, "failing.sh")
	s.make(os.WriteFile(m.FFmpeg, []byte(fmt.Sprintf("#!/bin/bash\nif [[ \"$*\" == *%q* ]] && [ \"$(cat %s 2>/dev/null | wc -l)\" -lt %d ]; then echo >>%s; kill -KILL $$; fi\nexec %s \"$@\"\n", word, count, times, count, program)), 0o700))
}

// FFmpeg can be killed for a reason that is not in a file, for example when the memory of the machine is full. Nobody is left out for that,
// also when a piece fails two times and each file of it is good.
func TestARunThatIsKilled(t *testing.T) {
	t.Parallel()
	for word, times := range map[string]int{"f32le": 1, "libx264": 2} {
		s := newSession(t, 5000)
		s.is("ben", 0, 5000)
		s.is("ana", 0, 5000)
		m := s.maker()
		s.failing(m, word, times)
		got := s.makes(m)
		f := heart(t, s.film())
		if got.MissingMs != 0 || len(f.seen["ben"]) < 65 || len(f.seen["ana"]) < 65 || len(f.heard["ben"]) < 40 || len(f.heard["ana"]) < 40 {
			t.Errorf("killed at %s: %+v, ben is in %d pictures and %d tenths, ana in %d and %d", word, got, len(f.seen["ben"]), len(f.heard["ben"]), len(f.seen["ana"]), len(f.heard["ana"]))
		}
	}
}

// Nobody of several people can be shown: that is the machine and no damaged file, so no film of cards is made. One person alone gets a card.
func TestNobodyCanBeShown(t *testing.T) {
	t.Parallel()
	for people, want := range map[string]string{"ben": "", "ben ana": "broken"} {
		s := newSession(t, 5000)
		for _, who := range strings.Fields(people) {
			s.is(who, 0, 5000)
		}
		m := s.maker()
		m.FFmpeg = filepath.Join(s.root, "blind.sh")
		s.make(os.WriteFile(m.FFmpeg, []byte("#!/bin/bash\nif [[ \"$*\" == *.mkv*libx264* ]]; then exit 1; fi\nexec "+program+" \"$@\"\n"), 0o700))
		got, err := m.make(context.Background(), name, s.order, func(int64, int64) {})
		if (err != nil) != (want != "") || err != nil && cause(err) != want || err == nil && got.MissingMs < 4000 {
			t.Errorf("%s: %+v %v", people, got, err)
		}
	}
}

// The end of the file holds after a no too, when its last picture stays for long: nothing from after that end is held.
func TestTheHeldPictureIsFromBeforeTheEnd(t *testing.T) {
	t.Parallel()
	s := newSession(t, 16000)
	s.is("ana", 0, 16000)
	screen := File{Kind: track.Screen, Codec: codec.H264, Width: 640, Height: 360, From: 0, To: 6000, Name: "t7-1.mkv"}
	// From the end that the order gives on, the pictures have the color of somebody else
	tool(t, "-filter_complex", fmt.Sprintf("color=c=%s:s=640x360:r=100:d=8,drawbox=x=0:y=0:w=iw:h=ih:t=fill:color=%s:enable='gt(t,6.005)'[v]", hexOf(paint(guests["ben"].screen)), hexOf(paint(guests["cem"].hue))),
		"-map", "[v]", "-c:v", "libx264", "-preset", "ultrafast", "-pix_fmt", "yuv420p", "-bf", "0", "-f", "matroska", s.path(screen.Name))
	s.add("ben", screen)
	screen.Name, screen.From, screen.To = "t7-2.mkv", 12000, 15500
	s.picture(screen.Name, guests["ben"].screen, 640, 360, 12000, 16000)
	s.add("ben", screen)
	s.makes(s.maker())
	if seen := heart(t, s.film()).seen; len(seen["cem"]) != 0 || len(seen["ben screen"]) < 225 {
		t.Errorf("a picture from after the end is in %d pictures, and the screen in %d", len(seen["cem"]), len(seen["ben screen"]))
	}
}

// A camera that is higher than wide is there as a whole, with the ground at its sides.
func TestAHighCameraIsNotCut(t *testing.T) {
	t.Parallel()
	s := newSession(t, 4000)
	camera := File{Kind: track.Camera, Codec: codec.H264, Width: 180, Height: 320, From: 0, To: 4000, Name: s.newTrack()}
	s.picture(camera.Name, guests["ben"].hue, 180, 320, 0, 4000)
	s.add("ben", camera)
	s.makes(s.maker())
	points := tool(t, "-i", s.film(), "-filter_complex", "[0:v]crop=2:2:20:100,format=rgb24[v]", "-map", "[v]", "-frames:v", "1", "-f", "rawvideo", "/dev/stdout")
	if blue := int(points[2]); blue > 100 {
		t.Errorf("the side of the film has the color of the camera: %v", points[:3])
	}
}

// What was off stays off, also for a camera whose pictures did not come at another time.
func TestOffAndNoPicturesAreBothKept(t *testing.T) {
	t.Parallel()
	s := newSession(t, 60000)
	w, err := matroska.Create(s.path("t1-1.mkv"), codec.Format{Codec: codec.VP8, Width: 320, Height: 180})
	s.make(err)
	for at := int64(0); at <= 60000; at += 500 {
		if at <= 20000 || at >= 30000 {
			s.make(w.Add(at, false, []byte{1}))
		}
	}
	s.make(w.Close())
	s.add("ben", File{Kind: track.Camera, Codec: codec.VP8, Width: 320, Height: 180, From: 0, To: 59500, Name: "t1-1.mkv", Off: [][]int64{{5000, 6000}}})
	r := &run{Maker: s.maker(), order: s.order}
	s.make(r.look())
	if got, want := r.order.Recordings[0].Files[0].Off, [][]int64{{5000, 6000}, {20000, 30000}}; !slices.EqualFunc(got, want, slices.Equal) {
		t.Errorf("off %v, want %v", got, want)
	}
}

// A moment that misses two things counts once.
func TestWhatIsMissingCountsOnce(t *testing.T) {
	r := &run{missing: []map[string]turn{{"t1-1.mkv": {1000, 5000}, "t2-1.mkv": {3000, 7000}, "t3-1.mkv": {4000, 4500}}, {"t1-1.mkv": {0, 1000}}}}
	if got := r.missingMs(); got != 7000 {
		t.Errorf("%d ms are missing", got)
	}
}

// A machine that has no time for FFmpeg is no damaged file: there is no film, and nobody gets a card.
func TestAMachineWithoutTime(t *testing.T) {
	t.Parallel()
	for _, word := range []string{"f32le", "libx264"} {
		s := newSession(t, 5000)
		s.is("ben", 0, 5000)
		m := s.maker()
		m.Longest = time.Second
		m.FFmpeg = filepath.Join(s.root, "waits.sh")
		s.make(os.WriteFile(m.FFmpeg, []byte("#!/bin/bash\nif [[ \"$*\" == *"+word+"* ]] && [ ! -e "+s.root+"/waited ]; then echo >"+s.root+"/waited; exec sleep 60; fi\nexec "+program+" \"$@\"\n"), 0o700))
		_, err := m.make(context.Background(), name, s.order, func(int64, int64) {})
		if cause(err) != "broken" || slices.ContainsFunc(s.folder(), func(one string) bool { return strings.HasPrefix(one, "x") }) {
			t.Errorf("no time at %s: %v, and %v stays", word, err, s.folder())
		}
	}
}

// The same when a piece fails first, and the look for the file that spoils it gets no time: no file is found guilty for that.
func TestAMachineWithoutTimeForTheSecondLook(t *testing.T) {
	t.Parallel()
	s := newSession(t, 5000)
	s.is("ben", 0, 5000)
	m := s.maker()
	m.Longest = time.Second
	m.FFmpeg = filepath.Join(s.root, "waits.sh")
	s.make(os.WriteFile(m.FFmpeg, []byte("#!/bin/bash\ncase \"$*\" in *alone.mp4*) exec sleep 60;; *libx264*' xp'*) ;; *libx264*) exit 1;; esac\nexec "+program+" \"$@\"\n"), 0o700))
	if _, err := m.make(context.Background(), name, s.order, func(int64, int64) {}); cause(err) != "broken" || len(s.folder()) != 0 {
		t.Errorf("no time for the second look: %v, and %v stays", err, s.folder())
	}
}

// The person of all pieces takes themselves out, and what is left makes no film. Or there is no room for the new order.
func TestAnOrderWithoutAFilmLeavesNothing(t *testing.T) {
	t.Parallel()
	for _, full := range []bool{false, true} {
		s := newSession(t, 5000)
		s.is("ben", 0, 5000)
		m := s.maker()
		ctx, stop := context.WithCancel(context.Background())
		_, _ = m.make(ctx, name, s.order, func(int64, int64) { stop() })
		if len(s.folder()) == 0 {
			t.Fatal("no piece")
		}
		s.order.People, s.last().Files = nil, nil
		s.is("ana", 0, 2000)
		s.last().End = 2000
		s.last().Files[0].To, s.last().Files[1].To = 1900, 1900
		if full {
			s.order.MinFree = 1 << 50
			f, _ := s.films(m)
			if _, _, err := f.Start(name, s.order); !errors.Is(err, ErrNoSpace) {
				t.Errorf("too little space: %v", err)
			}
		} else if _, err := m.make(context.Background(), name, s.order, func(int64, int64) {}); cause(err) != "empty" {
			t.Errorf("two seconds: %v", err)
		}
		if left := s.folder(); len(left) != 0 {
			t.Errorf("of the first order stays %v", left)
		}
	}
}

// A disk that does not answer is not a recording without anybody.
func TestAFolderThatCannotBeRead(t *testing.T) {
	t.Parallel()
	s := newSession(t, 5000)
	s.is("ben", 0, 5000)
	s.make(os.RemoveAll(filepath.Join(s.root, "recordings", folder)))
	s.make(os.WriteFile(filepath.Join(s.root, "recordings", folder), nil, 0o600))
	if _, err := s.maker().make(context.Background(), name, s.order, func(int64, int64) {}); cause(err) != "broken" {
		t.Errorf("a folder that is none: %v", err)
	}
}

// Each piece with a file that cannot be shown costs some tries. After some pieces the file is not tried any more.
func TestAFileThatSpoilsEveryPiece(t *testing.T) {
	t.Parallel()
	s := newSession(t, 40000)
	s.is("ben", 0, 40000)
	for i := range 8 { // Eli comes and goes: a new piece each time
		s.is("eli", int64(i)*5000, int64(i)*5000+4500)
	}
	s.is("ana", 0, 40000)
	f := &s.last().Files[len(s.last().Files)-2]
	f.Codec = codec.VP8
	s.make(os.Remove(s.path(f.Name)))
	w, err := matroska.Create(s.path(f.Name), codec.Format{Codec: f.Codec, Width: f.Width, Height: f.Height})
	s.make(err)
	noise := rand.New(rand.NewPCG(1, 2))
	for at := f.From; at < f.To+tail; at += 40 {
		b := make([]byte, 500)
		for i := range b {
			b[i] = byte(noise.Uint32())
		}
		s.make(w.Add(at, at == f.From, b))
	}
	s.make(w.Close())
	m := s.maker()
	calls := s.watched(m)
	s.makes(m)
	alone, pieces := 0, map[string]bool{}
	for _, call := range calls() {
		if strings.Contains(call, "-f mp4 alone.mp4") && strings.Contains(call, f.Name) {
			alone++
		}
		if _, after, ok := strings.Cut(call, "-f mp4 xp"); ok {
			pieces[after[:40]] = true
		}
	}
	if alone != mostSpoiled || len(pieces) < 2*mostSpoiled {
		t.Errorf("the file is tried %d times alone, for %d pieces", alone, len(pieces))
	}
	if seen := heart(t, s.film()); len(seen.seen["ana"]) != 0 || len(seen.seen["ben"]) < 550 || len(seen.seen["eli"]) < 100 {
		t.Errorf("ana is in %d pictures, ben in %d, eli in %d", len(seen.seen["ana"]), len(seen.seen["ben"]), len(seen.seen["eli"]))
	}
}

// What FFmpeg gets for a file of a recording: its reader, its decoder and the limit of its size by name, and nothing of the settings.
func TestWhatFFmpegGets(t *testing.T) {
	t.Setenv("FILMS_SECRET", "the-secret-of-the-film-maker-itself")
	s := newSession(t, 5000)
	s.is("ben", 0, 5000)
	m := s.maker()
	calls := s.watched(m)
	program, _ := os.ReadFile(m.FFmpeg)
	seen := filepath.Join(s.root, "settings")
	s.make(os.WriteFile(m.FFmpeg, []byte(strings.Replace(string(program), "exec ", "cat /proc/$$/environ >>"+seen+"\nexec ", 1)), 0o700))
	s.makes(m)
	files := 0
	for _, call := range calls() {
		words := strings.Fields(call)
		for i, word := range words {
			if !strings.HasPrefix(word, m.Recordings) {
				continue
			}
			files++
			before := strings.Join(words[max(0, i-5):i], " ")
			if want := map[bool]string{true: "-f matroska -c:a opus -i", false: "-f matroska -c:v h264 -i"}[strings.Contains(word, "t2-")]; before != want {
				t.Errorf("before %s stands %q", filepath.Base(word), before)
			}
		}
	}
	if files < 3 {
		t.Errorf("%d files", files)
	}
	if b, err := os.ReadFile(seen); err != nil || strings.Contains(string(b), "the-secret") {
		t.Errorf("FFmpeg has the settings of the film maker: %v", err)
	}
}

// The head of a file says 320 by 180, and its pictures are larger than the limit: its person gets a card.
func TestAPictureThatIsTooLarge(t *testing.T) {
	t.Parallel()
	s := newSession(t, 5000)
	s.is("ben", 0, 5000)
	s.is("ana", 0, 5000)
	f := s.last().Files[2]
	s.picture(f.Name, guests["ana"].hue, 5120, 2880, f.From, f.From+100)
	b, _ := os.ReadFile(s.path(f.Name))
	s.make(os.WriteFile(s.path(f.Name), b, 0o600))
	s.last().Files[2].To = f.From + 100
	s.makes(s.maker())
	if seen := heart(t, s.film()).seen; len(seen["ana"]) != 0 || len(seen["ben"]) < 65 {
		t.Errorf("ana is in %d pictures and ben in %d", len(seen["ana"]), len(seen["ben"]))
	}
}

// Two pictures under the limit are too much for the memory together, and each one alone is not. The order says that all are small. Only one
// of the two gets a card, and nobody with a picture of a usual size, whether they are the first or the last one in the piece.
func TestPicturesThatAreTooMuchTogether(t *testing.T) {
	t.Parallel()
	full := make([]byte, 400<<20) // the film maker itself can be larger than FFmpeg, and that changes nothing
	for i := range full {
		full[i] = 1
	}
	defer runtime.KeepAlive(full)
	for _, usual := range []string{"ana", "eli"} {
		s := newSession(t, 5000)
		var large []string
		both := `"$*" == *libx264*`
		for _, who := range []string{"ana", "ben", "eli"} {
			s.is(who, 0, 5000)
			if f := s.last().Files[len(s.last().Files)-2]; who != usual {
				large = append(large, who)
				both += ` && "$*" == */` + f.Name + "*"
				s.picture(f.Name, guests[who].hue, 3840, 2160, f.From, f.To+tail)
			}
		}
		m := s.maker()
		m.FFmpeg = filepath.Join(s.root, "full.sh")
		s.make(os.WriteFile(m.FFmpeg, []byte("#!/bin/bash\nif [[ "+both+" ]]; then kill -KILL $$; fi\nexec "+program+" \"$@\"\n"), 0o700))
		got := s.makes(m)
		seen := heart(t, s.film()).seen
		one, two := len(seen[large[0]]), len(seen[large[1]])
		if got.MissingMs == 0 || len(seen[usual]) < 65 || max(one, two) < 65 || min(one, two) > 5 {
			t.Errorf("%d ms are missing, %s is in %d pictures, %s in %d and %s in %d", got.MissingMs, usual, len(seen[usual]), large[0], one, large[1], two)
		}
	}
}

// A stop loses a minute of work at most, however long nobody changes place.
func TestAPieceIsAMinuteAtMost(t *testing.T) {
	t.Parallel()
	r := &run{Maker: &Maker{}, order: Order{Width: 1600, Height: 900, People: []Person{{Key: "ben", Name: "Ben"}}, Recordings: []Recording{{Folder: folder, End: 150000}}}}
	f := file("t1-1", "ben", track.Camera, 0, 150)
	f.Codec = codec.H264
	r.order.Recordings[0].Files = []File{f}
	fonts, err := openFonts(fontsAt)
	if err != nil {
		t.Fatal(err)
	}
	parts, length := stretches(r.order.Recordings)
	var got []int
	for _, p := range r.plan(&studio{order: r.order, fonts: fonts}, parts, length, heard{turns: []map[string][]turn{nil}}) {
		got = append(got, p.frames)
	}
	if !slices.Equal(got, []int{60 * fps, 60 * fps, 30 * fps}) {
		t.Errorf("the pieces have %v pictures", got)
	}
}

// A film with a sound that ends before its pictures is not done.
func TestAFilmWithAShortSound(t *testing.T) {
	t.Parallel()
	s := newSession(t, 5000)
	s.is("ben", 0, 5000)
	s.makes(s.maker())
	short := filepath.Join(filepath.Dir(s.film()), "short.mp4")
	tool(t, "-i", s.film(), "-filter_complex", "[0:a]atrim=end=4.5[a]", "-map", "0:v", "-map", "[a]", "-c:v", "copy", "-c:a", "aac", "-f", "mp4", short)
	r := &run{folder: filepath.Dir(short)}
	if r.count(filmName, 75) != nil || r.count("short.mp4", 75) == nil {
		t.Error("a sound of 4.5 seconds is enough for 5 seconds of pictures")
	}
}

// memories is an FFmpeg that writes down the most memory that each run took, in MB.
func (s *session) memories(m *Maker) (most func() int) {
	log := filepath.Join(s.root, "memories")
	m.FFmpeg = filepath.Join(s.root, "memories.sh")
	s.make(os.WriteFile(m.FFmpeg, []byte("#!/bin/bash\n"+program+" \"$@\" &\np=$!\nwhile now=$(grep VmHWM /proc/$p/status 2>/dev/null); do last=$now; read -t 0.02 <> <(:); done\necho $last >>"+log+"\nwait $p\n"), 0o700))
	return func() (most int) {
		b, err := os.ReadFile(log)
		s.make(err)
		for line := range strings.Lines(string(b)) {
			var kb int
			if _, err := fmt.Sscanf(line, "VmHWM: %d kB", &kb); err == nil {
				most = max(most, kb>>10)
			}
		}
		return most
	}
}

// A shared screen that is on can send nothing for a while. The film shows its last picture, and a long silence takes no more memory than a
// short one.
func TestASilenceTakesNoMemory(t *testing.T) {
	t.Parallel()
	for _, quiet := range []int64{1000, 88000} {
		s := newSession(t, quiet+12000)
		s.order.Width, s.order.Height = 1600, 900
		f := File{Kind: track.Screen, Codec: codec.H264, Width: 320, Height: 180, From: 0, To: quiet + 12000, Name: s.newTrack()}
		var list string
		for i, one := range []turn{{0, 5000}, {quiet + 5000, quiet + 12000}} {
			part := fmt.Sprintf("part-%d-%s", i, f.Name)
			s.picture(part, guests["ben"].screen, 320, 180, 0, one.To-one.From)
			list += fmt.Sprintf("file '%s'\nduration %s\n", s.path(part), sec(quiet+5000))
		}
		s.make(os.WriteFile(s.path("list"), []byte(list), 0o600))
		tool(t, "-f", "concat", "-safe", "0", "-i", s.path("list"), "-c", "copy", "-f", "matroska", s.path(f.Name))
		s.add("ben", f)
		m := s.maker()
		most := s.memories(m)
		got := s.makes(m)
		seen := heart(t, s.film()).seen
		all := int(quiet+12000) * fps / second
		if got.MissingMs != 0 || len(seen["ben screen"]) < all-1 {
			t.Errorf("%d ms of silence: %d ms are missing, and the screen is in %d pictures of %d", quiet, got.MissingMs, len(seen["ben screen"]), all)
		}
		if n := most(); n < 50 || n > 250 {
			t.Errorf("%d ms of silence: FFmpeg takes %d MB", quiet, n)
		} else {
			t.Logf("%d ms of silence: FFmpeg takes %d MB", quiet, n)
		}
	}
}

// broken writes the pictures of a file that come and go: they are there in these times only, as on a line without room for them.
func (s *session) broken(file string, hues []float64, w, h int, times ...turn) {
	var list strings.Builder
	for i, one := range times {
		part, next := fmt.Sprintf("part-%d-%s", i, file), one.To
		s.picture(part, hues[min(i, len(hues)-1)], w, h, 0, one.To-one.From)
		if i+1 < len(times) {
			next = times[i+1].From
		}
		fmt.Fprintf(&list, "file '%s'\nduration %s\n", s.path(part), sec(next-one.From))
	}
	s.make(os.WriteFile(s.path(file)+".list", []byte(list.String()), 0o600))
	tool(s.t, "-f", "concat", "-safe", "0", "-i", s.path(file)+".list", "-c", "copy", "-output_ts_offset", sec(times[0].From), "-f", "matroska", s.path(file))
}

// The line of ben loses the picture for 1, 3 and 20 seconds, one time between two files, and for his shared screen too. The film holds the
// picture for the first time, and has his card for the others. The screen stays, with the picture that was there: never with a later one.
func TestPicturesThatDoNotCome(t *testing.T) {
	t.Parallel()
	s := newSession(t, 60000)
	camera := File{Kind: track.Camera, Codec: codec.H264, Width: 320, Height: 180, From: 0, To: 24000, Name: "t7-1.mkv"}
	s.broken(camera.Name, []float64{guests["ben"].hue}, 320, 180, turn{0, 6000}, turn{7000, 15000}, turn{18000, 24042})
	s.add("ben", camera)
	camera.Name, camera.Width, camera.Height, camera.From, camera.To = "t7-2.mkv", 640, 360, 44000, 59500
	s.picture(camera.Name, guests["ben"].hue, 640, 360, 44000, 52000) // this file was cut
	s.add("ben", camera)
	voice := File{Kind: track.Microphone, Codec: codec.Opus, From: 0, To: 59500, Name: "t8-1.mkv"}
	s.voice(voice.Name, guests["ben"].tone, 0.4, 0, 60000, turn{0, 60000})
	s.add("ben", voice)
	if got := s.makes(s.maker()); got.MissingMs < 7000 || got.LengthMs != 60000 {
		t.Errorf("%+v", got)
	}
	f := heart(t, s.film())
	// The card of three seconds stays four: nothing goes before. After the cut it is there until the end
	if got, want := gaps(append(f.seen["ben"], 900)), [][2]int{{225, 285}, {360, 660}, {780, 900}}; !slices.EqualFunc(got, want, func(a, b [2]int) bool { return near(a[0], b[0]) && near(a[1], b[1]) }) {
		t.Errorf("ben is away in the pictures %v, want %v", got, want)
	}
	if got := gaps(f.heard["ben"]); len(got) != 0 {
		t.Errorf("the sound of ben is away in the tenths %v", got)
	}

	s = newSession(t, 60000)
	s.is("ana", 0, 60000)
	s.is("eli", 30000, 60000) // a new piece begins while the last picture stays
	screen := File{Kind: track.Screen, Codec: codec.H264, Width: 640, Height: 360, From: 5000, To: 15000, Name: "t7-1.mkv"}
	// The second slide is one picture, the last one of its file
	s.broken(screen.Name, []float64{guests["ben"].screen, guests["ben"].hue}, 640, 360, turn{5000, 10000}, turn{15000, 15040})
	s.add("ben", screen)
	screen.Name, screen.Width, screen.From, screen.To = "t7-2.mkv", 480, 40000, 55000
	s.picture(screen.Name, guests["ben"].screen, 480, 360, 40000, 48000) // and nothing more until he stops it
	s.add("ben", screen)
	s.makes(s.maker())
	f = heart(t, s.film())
	one, two := f.seen["ben screen"], f.seen["ben"]
	if away := gaps(one); len(away) != 1 || !near(away[0][0], 225) || away[0][1] != 600 || !near(one[0], 75) || !near(one[len(one)-1], 824) || two[0] != away[0][0] || two[len(two)-1] != 599 || len(gaps(two)) != 0 {
		t.Errorf("the first slide is there from %d to %d and away in %v, the second one from %d to %d", one[0], one[len(one)-1], away, two[0], two[len(two)-1])
	}
}

// A camera that sends pictures most of the time, and never for long, is seen about as long as it sends them. Neither its picture nor its card is
// there for a moment only.
func TestACameraThatWorksMostOfTheTime(t *testing.T) {
	for name, c := range map[string]struct {
		with, every int64
		least, most int // percent of the film
	}{
		"3.9 seconds and 2.1 without": {3900, 6000, 50, 75},
		"5 seconds and 2.1 without":   {5000, 7100, 55, 80},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			s := newSession(t, 60000)
			var times []turn
			for at := int64(0); at+c.with <= 60000; at += c.every {
				times = append(times, turn{at, at + c.with})
			}
			camera := File{Kind: track.Camera, Codec: codec.H264, Width: 320, Height: 180, From: 0, To: 59500, Name: "t7-1.mkv"}
			s.broken(camera.Name, []float64{guests["ben"].hue}, 320, 180, times...)
			s.add("ben", camera)
			s.makes(s.maker())
			f := heart(t, s.film())
			seen, last := f.seen["ben"], 0
			if part := 100 * len(seen) / f.pictures; part < c.least || part > c.most {
				t.Errorf("ben is seen in %d percent of the film", part)
			} else {
				t.Logf("ben is seen in %d percent of the film", part)
			}
			for i, away := range gaps(seen) {
				if away[1]-away[0] < 4*fps-1 || i > 0 && away[0]-last < 4*fps-1 {
					t.Errorf("%d pictures with the camera, then %d with the card", away[0]-last, away[1]-away[0])
				}
				last = away[1]
			}
		})
	}
}

func near(a, b int) bool { return a-b <= 1 && b-a <= 1 }

// gaps gives the times between the first and the last of these numbers that are not there.
func gaps(all []int) (away [][2]int) {
	for i := 1; i < len(all); i++ {
		if all[i] != all[i-1]+1 {
			away = append(away, [2]int{all[i-1] + 1, all[i]})
		}
	}
	return away
}

// Each picture of the film shows the picture of the camera that is nearest to its time, and the first one is there from the start, also when
// it comes late.
func TestTheNearestPicture(t *testing.T) {
	t.Parallel()
	s := newSession(t, 4000)
	f := File{Kind: track.Camera, Codec: codec.H264, Width: 320, Height: 180, From: 0, To: 4000, Name: s.newTrack()}
	s.picture("one", guests["ben"].hue, 320, 180, 0, 1730)
	s.picture("two", guests["ana"].hue, 320, 180, 0, 2000)
	s.make(os.WriteFile(s.path("list"), []byte(fmt.Sprintf("file '%s'\nduration 1.730\nfile '%s'\n", s.path("one"), s.path("two"))), 0o600))
	tool(t, "-f", "concat", "-safe", "0", "-i", s.path("list"), "-c", "copy", "-output_ts_offset", "0.3", "-f", "matroska", s.path(f.Name))
	s.add("ben", f)
	s.makes(s.maker())
	// The second color comes at 2,030 ms: nearer to the picture 30 (2,000 ms) than to the next one (2,067 ms)
	if seen := heart(t, s.film()).seen; seen["ben"][0] != 0 || seen["ben"][len(seen["ben"])-1] != 29 || seen["ana"][0] != 30 {
		t.Errorf("the first color is seen from %d to %d, and the second one from %d on", seen["ben"][0], seen["ben"][len(seen["ben"])-1], seen["ana"][0])
	}
}

// The recording goes on after the end that the order gives, and the pictures before it are damaged. The next one that can be read is from
// after a no: nobody sees it.
func TestNoPictureFromAfterTheEnd(t *testing.T) {
	t.Parallel()
	s := newSession(t, 12000)
	s.is("ben", 0, 12000)
	f := File{Kind: track.Screen, Codec: codec.H264, Width: 640, Height: 360, From: 0, To: 6500, Name: s.newTrack()}
	s.picture("first.mkv", guests["ana"].hue, 640, 360, 0, 80)
	s.picture("after.mkv", guests["ana"].hue, 640, 360, 0, 1000)
	list := filepath.Join(s.root, "list.txt")
	s.make(os.WriteFile(list, []byte("file "+s.path("first.mkv")+"\nduration 10\nfile "+s.path("after.mkv")+"\n"), 0o600))
	tool(t, "-f", "concat", "-safe", "0", "-i", list, "-c", "copy", "-f", "matroska", s.path(f.Name))
	if at, last, err := matroska.Times(s.path(f.Name)); err != nil || at > 100 || last < 10500 {
		t.Fatalf("the file goes from %d to %d: %v", at, last, err)
	}
	s.add("ana", f)
	whole, _ := os.ReadFile(s.path(f.Name))
	s.make(os.WriteFile(s.path(f.Name), spoilFirst(t, slices.Clone(whole)), 0o600))
	s.makes(s.maker())
	if seen := heart(t, s.film()).seen; len(seen["ana"]) != 0 || len(seen["ben"]) < 170 {
		t.Errorf("a screen from after the end is in %d pictures, and ben in %d", len(seen["ana"]), len(seen["ben"]))
	}
}

// spoilFirst makes the pictures of the first cluster of a file unreadable. The frame of the file stays good.
func spoilFirst(t *testing.T, b []byte) []byte {
	t.Helper()
	size := func(at int) (n, next int) {
		long := bits.LeadingZeros8(b[at]) + 1
		n = int(b[at]) & (0xff >> long)
		for _, x := range b[at+1 : at+long] {
			n = n<<8 | int(x)
		}
		return n, at + long
	}
	at := bytes.Index(b, []byte{0x1f, 0x43, 0xb6, 0x75})
	n, next := size(at + 4)
	pictures := 0
	for end := next + n; next < end; {
		id := b[next]
		n, content := size(next + 1)
		if next = content + n; id == 0xa3 {
			clear(b[content+8 : next]) // the head of the block stays, and the length of the first part of the picture
			pictures++
		}
	}
	if pictures == 0 {
		t.Fatal("no picture in the first cluster")
	}
	return b
}
