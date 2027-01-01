package film

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"math"
	"math/rand/v2"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/knowii-oss/knowii/media/internal/codec"
	"github.com/knowii-oss/knowii/media/internal/matroska"
	"github.com/knowii-oss/knowii/media/internal/track"
)

// watched is an FFmpeg that writes down what it was asked, and what is in the folder at this moment.
func (s *session) watched(m *Maker) (calls func() []string) {
	log := filepath.Join(s.root, "calls")
	m.FFmpeg = filepath.Join(s.root, "ffmpeg.sh")
	folder := filepath.Join(s.root, "films", name)
	s.make(os.WriteFile(m.FFmpeg, []byte("#!/bin/bash\n{ echo \"$*\" | tr '\\n' ' '; echo FOLDER $(ls "+folder+"); } >>"+log+"\nexec "+program+" \"$@\"\n"), 0o700))
	return func() []string {
		b, _ := os.ReadFile(log)
		s.make(os.WriteFile(log, nil, 0o600))
		return slices.DeleteFunc(strings.Split(string(b), "\n"), func(line string) bool { return line == "" })
	}
}

func pictures(calls []string) (n int) {
	for _, call := range calls {
		if strings.Contains(call, "libx264") {
			n++
		}
	}
	return n
}

func (s *session) folder() (names []string) {
	all, _ := os.ReadDir(filepath.Join(s.root, "films", name))
	for _, one := range all {
		names = append(names, one.Name())
	}
	return names
}

func TestWhatFFmpegReads(t *testing.T) {
	list := func(what string) (names []string) {
		_, after, _ := strings.Cut(string(tool(t, "-"+what)), "--\n")
		for line := range strings.Lines(after) {
			if words := strings.Fields(line); len(words) > 1 {
				names = append(names, words[1])
			}
		}
		slices.Sort(names)
		return names
	}
	if got := strings.Fields(string(tool(t, "-protocols"))); !slices.Equal(got, []string{"Supported", "file", "protocols:", "Input:", "file", "Output:", "file"}) {
		t.Errorf("it has the protocols %v", got)
	}
	if got := list("demuxers"); !slices.Equal(got, []string{"concat", "f32le", "flac", "matroska,webm", "mov,mp4,m4a,3gp,3g2,mj2", "rawvideo"}) {
		t.Errorf("it reads the files %v", got)
	}
	if got := list("decoders"); !slices.Equal(got, []string{"aac", "flac", "h264", "opus", "pcm_f32le", "rawvideo", "vp8"}) {
		t.Errorf("it reads %v", got)
	}
}

// The white square and the beep come together at each full second, and stay together over a cut of the line and a hole that is made shorter.
func TestTheSoundStaysWithThePicture(t *testing.T) {
	t.Parallel()
	s := newSession(t, 40000)
	for i, times := range [][2]int64{{370, 12000}, {14210, 20000}, {29250, 40000}} {
		f := File{Kind: track.Camera, Codec: codec.H264, Width: 320, Height: 180, From: times[0], To: times[1], Name: fmt.Sprintf("t%d-1.mkv", 2*i+1)}
		s.picture(f.Name, 215, 320, 180, f.From, f.To)
		s.add("ben", f)
		f = File{Kind: track.Microphone, Codec: codec.Opus, From: times[0] + 90, To: times[1], Name: fmt.Sprintf("t%d-1.mkv", 2*i+2)}
		s.sound(f.Name, f.From, f.To, func(at float64) float64 {
			if math.Mod(at, 1) < 0.2 {
				return 0.4 * math.Sin(2*math.Pi*900*at)
			}
			return 0
		})
		s.add("ben", f)
	}
	if got := s.makes(s.maker()); got.LengthMs != 32800 { // the hole of 9.2 seconds takes 2
		t.Errorf("the film is %d ms long", got.LengthMs)
	}
	raw := tool(t, "-i", s.film(), "-filter_complex", "[0:v]crop=80:40:280:160,scale=2:2:flags=area,format=rgb24[v]", "-map", "[v]", "-f", "rawvideo", "/dev/stdout")
	pcm := tool(t, "-i", s.film(), "-filter_complex", "[0:a]aresample=16000,aformat=sample_fmts=flt:channel_layouts=mono[a]", "-map", "[a]", "-f", "f32le", "/dev/stdout")
	rises := func(n int, on func(i int) bool) (all []int) {
		last, quiet := false, 1000
		for i := range n {
			if on(i) {
				if !last && quiet > 0 {
					all = append(all, i)
				}
				last, quiet = true, 0
			} else if last = false; true {
				quiet++
			}
		}
		return all
	}
	flashes := rises(len(raw)/12, func(i int) bool { return raw[12*i] > 160 }) // the red of white
	beeps := rises(len(pcm)/4/160, func(i int) bool {                          // steps of 10 ms
		loudest := float32(0)
		for j := 160 * i; j < 160*(i+1); j++ {
			loudest = max(loudest, math.Float32frombits(uint32(pcm[4*j])|uint32(pcm[4*j+1])<<8|uint32(pcm[4*j+2])<<16|uint32(pcm[4*j+3])<<24))
		}
		return loudest > 0.05
	})
	if len(flashes) < 25 || len(flashes) != len(beeps) {
		t.Fatalf("%d flashes and %d beeps", len(flashes), len(beeps))
	}
	for i, flash := range flashes {
		if apart := flash*second/fps - beeps[i]*10; apart < -100 || apart > 100 {
			t.Errorf("the flash %d comes %d ms after its beep", i, apart)
		}
	}
}

// Somebody changes what they share: the picture comes in new sizes, in more files of the same track, and one of them is empty.
func TestAChangeOfTheSharedTab(t *testing.T) {
	t.Parallel()
	s := newSession(t, 12000)
	s.is("ana", 0, 12000)
	for i, f := range []File{{From: 2000, To: 5000, Width: 640, Height: 360}, {From: 5040, To: 5040, Width: 480, Height: 360}, {From: 6900, To: 10000, Width: 400, Height: 360}} {
		f.Kind, f.Codec, f.Name = track.Screen, codec.H264, fmt.Sprintf("t9-%d.mkv", i+1)
		s.picture(f.Name, guests["ben"].screen, f.Width, f.Height, f.From, max(f.To, f.From+50))
		s.add("ben", f)
	}
	calls := func() []string { return nil }
	m := s.maker()
	calls = s.watched(m)
	if got := s.makes(m); got.MissingMs != 0 {
		t.Errorf("%d ms are missing", got.MissingMs)
	}
	for _, call := range calls() {
		if strings.Contains(call, "t9-2.mkv") {
			t.Error("the empty file is opened")
		}
	}
	seen := heart(t, s.film()).seen["ben screen"]
	if len(seen) == 0 || seen[0] > 61 || seen[len(seen)-1] != 149 || seen[len(seen)-1]-seen[0] != len(seen)-1 {
		t.Errorf("the screen is there in the pictures %v", seen)
	}
}

func TestADamagedFile(t *testing.T) {
	t.Parallel()
	noise := rand.New(rand.NewPCG(1, 2))
	garbage := func(b []byte) {
		for i := range b {
			b[i] = byte(noise.Uint32())
		}
	}
	for _, c := range []struct {
		what   string
		file   int // of Ana: 2 is the camera, 3 the microphone
		damage func([]byte) []byte
		least  int64 // that is missing
		most   int64
	}{
		{"a picture that is cut", 2, func(b []byte) []byte { return b[:len(b)/2] }, 3000, 8000},
		{"a sound that is cut", 3, func(b []byte) []byte { return b[:len(b)/2] }, 3000, 7000},
		{"a picture of random bytes", 2, func(b []byte) []byte { garbage(b); return b }, 9500, 9500},
		{"a sound of random bytes", 3, func(b []byte) []byte { garbage(b); return b }, 9500, 9500},
		{"an empty picture", 2, func([]byte) []byte { return nil }, 9500, 9500},
		{"an empty sound", 3, func([]byte) []byte { return nil }, 9500, 9500},
	} {
		t.Run(c.what, func(t *testing.T) {
			t.Parallel()
			s := newSession(t, 10000)
			s.is("ben", 0, 10000)
			s.is("ana", 0, 10000)
			path := s.path(s.last().Files[c.file].Name)
			b, _ := os.ReadFile(path)
			s.make(os.WriteFile(path, c.damage(b), 0o600))
			got := s.makes(s.maker())
			if got.MissingMs < c.least || got.MissingMs > c.most || got.LengthMs != 10000 {
				t.Errorf("%+v", got)
			}
			f := heart(t, s.film())
			if len(f.seen["ben"]) < 140 || len(f.heard["ben"]) < 90 {
				t.Errorf("ben is in %d pictures and %d tenths", len(f.seen["ben"]), len(f.heard["ben"]))
			}
			if c.file == 2 && len(f.heard["ana"]) < 90 {
				t.Errorf("the voice of ana is good, and is there for %d tenths", len(f.heard["ana"]))
			}
		})
	}
}

// The file is whole, and its pictures are none: its person gets a card, and everything else stays.
func TestPicturesThatSayNothing(t *testing.T) {
	t.Parallel()
	s := newSession(t, 10000)
	s.is("ben", 0, 10000)
	s.is("ana", 0, 10000)
	f := &s.last().Files[2]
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
	if got := s.makes(s.maker()); got.MissingMs < 9000 || got.MissingMs > 10000 || got.LengthMs != 10000 {
		t.Errorf("%+v", got)
	}
	if seen := heart(t, s.film()); len(seen.seen["ana"]) != 0 || len(seen.heard["ana"]) < 90 || len(seen.seen["ben"]) < 140 {
		t.Errorf("ana is in %d pictures and %d tenths, ben in %d pictures", len(seen.seen["ana"]), len(seen.heard["ana"]), len(seen.seen["ben"]))
	}
}

// done is said of a film that has each of its pictures, and never of another one.
func TestTheCount(t *testing.T) {
	t.Parallel()
	s := newSession(t, 6000)
	s.is("ben", 0, 6000)
	m := s.maker()
	ctx, stop := context.WithCancel(context.Background())
	_, _ = m.make(ctx, name, s.order, func(int64, int64) { stop() })
	left := s.folder()
	if len(left) == 0 {
		t.Fatal("no piece stays after the stop")
	}
	// A piece with other pictures under the name of this one is made again
	piece := filepath.Join(s.root, "films", name, left[0])
	tool(t, "-f", "mov", "-i", piece, "-c", "copy", "-frames:v", "2", "-f", "mp4", piece+".x")
	s.make(os.Rename(piece+".x", piece))
	s.makes(m)
	if all, err := strips(s.film()); err != nil || all[0].Count != 90 {
		t.Errorf("%v %v", all, err)
	}
	r := &run{Maker: m, folder: filepath.Join(s.root, "films", name)}
	if r.count(filmName, 90) != nil || r.count(filmName, 91) == nil || r.count(filmName, 89) == nil {
		t.Error("a film with a picture more or less counts as whole")
	}

	// An FFmpeg that leaves pictures out, and says that all is well
	s.make(os.RemoveAll(r.folder))
	m.FFmpeg = filepath.Join(s.root, "short.sh")
	s.make(os.WriteFile(m.FFmpeg, []byte("#!/bin/bash\na=(\"$@\")\nfor i in \"${!a[@]}\"; do [ \"${a[i]}\" != -frames:v ] || a[i+1]=2; done\nexec "+program+" \"${a[@]}\"\n"), 0o700))
	if _, err := m.make(context.Background(), name, s.order, func(int64, int64) {}); cause(err) != "broken" || len(s.folder()) != 0 {
		t.Errorf("with pictures that are not there: %v, and %v stays", err, s.folder())
	}
}

func TestAStopLosesOnePieceAtMost(t *testing.T) {
	t.Parallel()
	s, _, _ := theSession(t, tail)
	m := s.maker()
	calls := s.watched(m)
	ctx, stop := context.WithCancel(context.Background())
	made := 0
	_, err := m.make(ctx, name, s.order, func(done, _ int64) {
		if made++; made == 5 {
			stop()
		}
	})
	if !errors.Is(err, context.Canceled) || pictures(calls()) != 5 {
		t.Fatalf("after the stop: %v", err)
	}
	for _, left := range s.folder() {
		if !isPiece(left) {
			t.Errorf("after the stop stays %s", left)
		}
	}
	s.makes(m)
	second := calls()
	s.make(os.RemoveAll(filepath.Join(s.root, "films", name)))
	s.makes(m)
	if all := pictures(calls()); pictures(second) != all-5 {
		t.Errorf("the second run makes %d pieces of %d", pictures(second), all)
	}
}

func TestAPieceThatIsGoneIsMadeAgain(t *testing.T) {
	t.Parallel()
	s := newSession(t, 10000)
	s.is("ben", 0, 10000)
	s.is("ana", 3000, 7000)
	gone := 0
	_, err := s.maker().make(context.Background(), name, s.order, func(done, length int64) {
		if done == length && gone == 0 { // the last one is made: before they are joined
			pieces, _ := filepath.Glob(filepath.Join(s.root, "films", name, "p*.mp4"))
			gone = len(pieces)
			s.make(os.Remove(pieces[0]))
		}
	})
	if err != nil || gone < 3 {
		t.Fatalf("%v, with %d pieces", err, gone)
	}
	if all, err := strips(s.film()); err != nil || all[0].Count != 150 {
		t.Errorf("%v %v", all, err)
	}
}

// Somebody takes themselves out while the film is made. Nothing of them stays, before the first new piece is made.
func TestAnotherOrderLeavesNothingOfThePersonWhoIsOut(t *testing.T) {
	t.Parallel()
	s, stays, sharing := theSession(t, tail)
	m := s.maker()
	calls := s.watched(m)
	ctx, stop := context.WithCancel(context.Background())
	_, _ = m.make(ctx, name, s.order, func(done, length int64) {
		if done == length {
			stop()
		}
	})
	calls()
	before := s.folder()
	for _, old := range []string{"list.txt", "film.mp4", "card-10x10.rgb", "n" + digest("Name of eli") + ".txt"} { // of a program that was stopped by force
		s.make(os.WriteFile(filepath.Join(s.root, "films", name, old), []byte("old"), 0o600))
	}
	s.order.People = slices.DeleteFunc(s.order.People, func(p Person) bool { return p.Key == "eli" })
	files := &s.last().Files
	*files = slices.DeleteFunc(*files, func(f File) bool { return f.Person == "eli" })
	s.makes(m)

	var first string
	all := calls()
	_, listens, _ := strings.Cut(all[0], "FOLDER")
	for _, file := range strings.Fields(listens) {
		if !isPiece(file) {
			t.Errorf("%s is there while the film maker listens", file)
		}
	}
	for _, call := range all {
		if strings.Contains(call, "libx264") {
			_, first, _ = strings.Cut(call, "FOLDER ")
			break
		}
	}
	kept := 0
	for _, file := range strings.Fields(first) {
		switch {
		case isPiece(file):
			if kept++; !slices.Contains(before, file) {
				t.Errorf("%s is new", file)
			}
		case file == "n"+digest("Name of eli")+".txt" || strings.HasPrefix(file, "film") || strings.HasPrefix(file, "s") || file == "list.txt" || file == "card-10x10.rgb":
			t.Errorf("%s is there", file)
		}
	}
	if kept == 0 || kept+pictures(all) >= len(before)+3 {
		t.Errorf("%d pieces stay of %d", kept, len(before))
	}
	f := heart(t, s.film())
	if len(f.seen["eli"])+len(f.heard["eli"]) != 0 {
		t.Errorf("eli is in %d pictures and %d tenths", len(f.seen["eli"]), len(f.heard["eli"]))
	}
	if p, q := f.without(stays, sharing); p+q != 0 {
		t.Errorf("%d pictures and %d tenths without a yes", p, q)
	}
}

func TestNames(t *testing.T) {
	t.Parallel()
	f, err := openFonts(fontsAt)
	if err != nil {
		t.Fatal(err)
	}
	for text, want := range map[string][2]string{
		"Zoë Łukasz O’Brien":       {"Zoë Łukasz O’Brien", "NotoSans-SemiBold.ttf"},
		"Дмитрий Ιωάννα":           {"Дмитрий Ιωάννα", "NotoSans-SemiBold.ttf"},
		"محمد الأحمد":              {"محمد الأحمد", "NotoSansArabic-SemiBold.ttf"},
		"יעל (Bob) כהן":            {"יעל (Bob) כהן", "NotoSansHebrew-SemiBold.ttf"},
		"यश पटेल":                  {"यश पटेल", "NotoSansDevanagari-SemiBold.ttf"},
		"สมชาย":                    {"สมชาย", "NotoSansThai-SemiBold.ttf"},
		"李小龍 さくら":                  {"李小龍 さくら", "NotoSansCJKjp-Medium.otf"},
		"김철수":                      {"김철수", "NotoSansCJKjp-Medium.otf"},
		"Ana 🙂 Moreau":             {"Ana Moreau", "NotoSans-SemiBold.ttf"},
		"🙂🙂":                       {"", "NotoSans-SemiBold.ttf"},
		" two\nlines\t\u202eback ": {"two lines back", "NotoSans-SemiBold.ttf"},
		"%{pts} it's: a\\,[x];":    {"%{pts} it's: a\\,[x];", "NotoSans-SemiBold.ttf"},
	} {
		if got, font := f.fit(text, 25, 1000); got != want[0] || filepath.Base(font) != want[1] {
			t.Errorf("%q becomes %q in %s", text, got, font)
		}
	}
	long, _ := f.fit(strings.Repeat("Wide name ", 20), 25, 300)
	if n := len(long); !strings.HasSuffix(long, "…") || n < 15 || n > 30 {
		t.Errorf("a long name becomes %q", long)
	}
}

// Every name is in the picture as it is, inside its box, and never in a command.
func TestANameIsShownAsItIs(t *testing.T) {
	t.Parallel()
	for _, text := range []string{"%{pts} it's: a\\,[x];'", strings.Repeat("Ben Carter ", 18), "محمد الأحمد", "🙂"} {
		s := newSession(t, 4000)
		s.is("ana", 0, 4000)
		s.order.People[0].Name = text
		s.order.People[0].Letters = "%{"
		s.last().Files = s.last().Files[1:] // no camera
		m := s.maker()
		calls := s.watched(m)
		s.makes(m)
		for _, call := range calls() {
			if strings.Contains(call, text) || strings.Contains(call, "%{") {
				t.Errorf("a command holds the name %q", text)
			}
		}
		raw := tool(t, "-i", s.film(), "-filter_complex", "[0:v]trim=start_frame=30:end_frame=31,format=rgb24[v]", "-map", "[v]", "-f", "rawvideo", "/dev/stdout")
		white := func(x0, y0, x1, y1 int) (n int) {
			for y := y0; y < y1; y++ {
				for x := x0; x < x1; x++ {
					if i := 3 * (y*640 + x); raw[i] > 200 && raw[i+1] > 200 && raw[i+2] > 200 {
						n++
					}
				}
			}
			return n
		}
		if n := white(0, 335, 630, 360); (n > 20) != (text != "🙂") {
			t.Errorf("%q: %d white points where the name is", text, n)
		}
		if n := white(270, 120, 370, 220); n < 100 {
			t.Errorf("%q: %d white points where the letters are", text, n)
		}
		if n := white(0, 0, 640, 100) + white(632, 0, 640, 360); n != 0 {
			t.Errorf("%q: %d white points outside", text, n)
		}
	}
}

func TestTwoRecordings(t *testing.T) {
	t.Parallel()
	s := newSession(t, 5000)
	s.is("ben", 0, 5000)
	s.another("bbcdefghij0123456789", 30000)
	s.is("ana", 20000, 30000)
	got := s.makes(s.maker())
	// 5 s, 1 s of the ground, 20 s without anybody that take 2, and 10 s
	if got.LengthMs != 18000 || !slices.Equal(got.Recordings, []Begin{{folder, 0}, {"bbcdefghij0123456789", 6000}}) {
		t.Errorf("%+v", got)
	}
	f := heart(t, s.film())
	first, last := func(all []int) int { return all[0] }, func(all []int) int { return all[len(all)-1] }
	if last(f.seen["ben"]) != 66 || first(f.seen["ana"]) != 120 || last(f.heard["ben"]) > 45 || first(f.heard["ana"]) < 80 || first(f.heard["ana"]) > 81 {
		t.Errorf("ben is seen until %d and heard until %d, ana is seen from %d and heard from %d on", last(f.seen["ben"]), last(f.heard["ben"]), first(f.seen["ana"]), first(f.heard["ana"]))
	}
}

// A session stops its recording and starts it again, for its small groups: each part is there in its order, with one second of the ground and
// of silence before it, and says where it begins. Ana is in the first part and in the third one, and in no other.
func TestThePartsOfASession(t *testing.T) {
	t.Parallel()
	for _, n := range []int{3, 8} {
		s := newSession(t, 4000)
		people := []string{"ben", "ana", "eli"}
		isIn := func(who string, part int) bool {
			return who == "ben" || who == "ana" && (part == 0 || part == 2) || who == "eli" && part == n-1
		}
		var want []Begin
		for i := range n {
			if i > 0 {
				s.another(fmt.Sprintf("part%016d", i), 4000)
			}
			for _, who := range people {
				if isIn(who, i) {
					s.is(who, 0, 4000)
				}
			}
			want = append(want, Begin{s.last().Folder, int64(i) * 5000})
		}
		got := s.makes(s.maker())
		if got.LengthMs != int64(5*n-1)*second || got.MissingMs != 0 || !slices.Equal(got.Recordings, want) {
			t.Errorf("%d parts: %+v", n, got)
		}
		f := heart(t, s.film())
		for _, who := range people {
			for each, all := range map[int][]int{5 * fps: f.seen[who], 50: f.heard[who]} {
				times := make([]int, 5*n) // in each second of the film. The last one of five is between two parts
				for _, x := range all {
					times[x*5/each]++
				}
				for i, got := range times {
					if here := i%5 < 4 && isIn(who, i/5); here && got < each*2/25 || !here && got > 0 {
						t.Errorf("%d parts: %s is %d times of %d in the second %d", n, who, got, each/5, i)
					}
				}
			}
		}
	}
}

// Many people come and go for hours: more sounds than FFmpeg gets at once.
func TestManySounds(t *testing.T) {
	t.Parallel()
	for _, n := range []int{mostVoices, 2*mostVoices + 20} {
		s := newSession(t, 5000)
		s.is("ben", 0, 5000)
		one, _ := os.ReadFile(s.path("t2-1.mkv"))
		for i := range n - 1 {
			f := s.last().Files[1]
			f.Name = fmt.Sprintf("t%d-1.mkv", 10+i)
			s.make(os.WriteFile(s.path(f.Name), one, 0o600))
			s.add("ben", f)
		}
		got := s.makes(s.maker())
		if f := heart(t, s.film()); got.MissingMs != 0 || len(f.heard["ben"]) < 40 {
			t.Errorf("%d sounds: %+v, ben is heard for %d tenths", n, got, len(f.heard["ben"]))
		}
	}
}

// The sounds that are mixed before the last pass stay at their time and as loud as they are, whatever the order says first, and their files
// are gone before the film needs the room.
func TestTheSoundsThatAreMixedBefore(t *testing.T) {
	t.Parallel()
	loud := func(more int) float64 {
		s := newSession(t, 12000)
		// Ana comes last and is first in the order
		for _, who := range []struct {
			person   string
			from, to int64
		}{{"ana", 8000, 12000}, {"ben", 0, 5000}} {
			f := File{Kind: track.Microphone, Codec: codec.Opus, From: who.from, To: who.to, Name: s.newTrack()}
			s.sound(f.Name, f.From, f.To, func(at float64) float64 { return 0.0001 * math.Sin(2*math.Pi*300*at) }) // nobody hears it
			quiet, _ := os.ReadFile(s.path(f.Name))
			for range more {
				f.Name = s.newTrack()
				s.make(os.WriteFile(s.path(f.Name), quiet, 0o600))
				s.add(who.person, f)
			}
			f.Name = s.newTrack() // after all that say nothing, so it is in the last file that is mixed before
			s.sound(f.Name, f.From, f.To, func(at float64) float64 { return 0.03 * math.Sin(2*math.Pi*guests[who.person].tone*at) })
			s.add(who.person, f)
		}
		m := s.maker()
		calls := s.watched(m)
		s.makes(m)
		before := 0
		for _, call := range calls() {
			command, folder, _ := strings.Cut(call, "FOLDER")
			if strings.Contains(command, "-c:a flac") {
				before++
			}
			if strings.Contains(command, "-f concat") && strings.Contains(folder, ".flac") {
				t.Errorf("when the film is joined, there is %s", folder)
			}
		}
		if want := 2 * (more + 1) / mostVoices; before != want {
			t.Errorf("%d files are mixed before, want %d", before, want)
		}
		heard := heart(t, s.film()).heard
		if ana, ben := heard["ana"], heard["ben"]; len(ana) < 38 || ana[0] < 80 || len(ben) < 48 || ben[len(ben)-1] > 50 {
			t.Errorf("with %d sounds, ana is heard at %v and ben at %v", more, ana, ben)
		}
		l, err := listen(bytes.NewReader(tool(t, "-i", s.film(), "-filter_complex", fmt.Sprintf("[0:a]atrim=start=9:end=11,aresample=%d,aformat=sample_fmts=flt:channel_layouts=mono[a]", hearRate), "-map", "[a]", "-f", "f32le", "/dev/stdout")))
		s.make(err)
		return decibel(l[10])
	}
	few, many := loud(0), loud(mostVoices+10)
	t.Logf("%.1f dB, and with many sounds %.1f dB", few, many)
	if few < -40 || math.Abs(few-many) > 1 {
		t.Errorf("a voice has %.1f dB, and with many sounds %.1f dB", few, many)
	}
}

// The files that are mixed before hold the shortest sounds, so they take little room.
func TestTheLongSoundsWaitForTheLastPass(t *testing.T) {
	var voices []voice
	for i := range int64(mostVoices + 50) {
		voices = append(voices, voice{path: fmt.Sprintf("short-%d", i), to: 1000, at: 1000 * i}, voice{path: fmt.Sprintf("long-%d", i), to: 3600000})
	}
	before, last, _ := sound(voices[:2*mostVoices], 3600000)
	all := ""
	for _, one := range before {
		all += strings.Join(one, " ")
	}
	if short, long := strings.Count(all, "short-"), strings.Count(all, "long-"); len(before) != 2 || short != mostVoices || long != 2 || strings.Count(strings.Join(last, " "), "long-") != mostVoices-2 {
		t.Errorf("in %d files: %d short sounds and %d long ones", len(before), short, long)
	}
}

func TestAFilmThatCannotBeMade(t *testing.T) {
	t.Parallel()
	makes := func(change func(s *session, m *Maker)) (*session, error) {
		s := newSession(t, 6000)
		s.is("ben", 0, 6000)
		m := s.maker()
		change(s, m)
		_, err := m.make(context.Background(), name, s.order, func(int64, int64) {})
		return s, err
	}
	if _, err := makes(func(_ *session, m *Maker) { m.Longest = time.Nanosecond }); cause(err) != "broken" {
		t.Errorf("no time: %v", err)
	}
	if _, err := makes(func(_ *session, m *Maker) { m.Fonts = "/nothing" }); cause(err) != "broken" {
		t.Errorf("no fonts: %v", err)
	}
	if _, err := makes(func(s *session, _ *Maker) {
		for _, f := range s.last().Files {
			s.make(os.Remove(s.path(f.Name)))
		}
	}); cause(err) != "empty" {
		t.Errorf("no file: %v", err)
	}
	if _, err := makes(func(s *session, _ *Maker) {
		s.last().End = 2900
		s.last().Files[0].To, s.last().Files[1].To = 2900, 2900
	}); cause(err) != "empty" {
		t.Errorf("less than three seconds: %v", err)
	}
	// The disk gets full in the middle: the pieces go, so that they do not hold the space
	looks := 0
	s, err := makes(func(s *session, m *Maker) {
		s.is("ana", 1000, 3000)
		s.order.MinFree = 100
		m.Free = func() (int64, error) { looks++; return map[bool]int64{true: 1000, false: 10}[looks < 3], nil }
	})
	if cause(err) != "disk" || looks != 3 || len(s.folder()) != 0 {
		t.Errorf("a full disk: %v after %d looks, and %v stays", err, looks, s.folder())
	}
}

func TestStrips(t *testing.T) {
	s := newSession(t, 4000)
	s.is("ben", 0, 4000)
	s.makes(s.maker())
	all, err := strips(s.film())
	if err != nil || len(all) != 2 || all[0] != (strip{"avc1", 60, 4000}) || all[1].Codec != "mp4a" {
		t.Fatalf("%v %v", all, err)
	}
	b, _ := os.ReadFile(s.film())
	for _, part := range []int{0, 7, 100, 1000, len(b) - 1} {
		s.make(os.WriteFile(s.film(), b[:part], 0o600))
		if all, err := strips(s.film()); err == nil {
			t.Errorf("a film of %d bytes: %v", part, all)
		}
	}
	if _, err := strips(s.root); err == nil {
		t.Error("a folder is a film")
	}
}

func TestASessionWithoutASound(t *testing.T) {
	t.Parallel()
	s := newSession(t, 4000)
	s.is("ben", 0, 4000)
	s.last().Files = s.last().Files[:1]
	if got := s.makes(s.maker()); got.HasSound || got.LengthMs != 4000 {
		t.Errorf("%+v", got)
	}
	if f := heart(t, s.film()); f.tenths != 40 || len(f.heard) != 0 || len(f.seen["ben"]) < 50 {
		t.Errorf("%d tenths, %v is heard, and ben is seen in %d pictures", f.tenths, f.heard, len(f.seen["ben"]))
	}
}
