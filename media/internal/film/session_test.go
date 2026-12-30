package film

import (
	"context"
	"encoding/binary"
	"fmt"
	"image/color"
	"math"
	"os"
	"os/exec"
	"path/filepath"
	"testing"
	"time"

	"github.com/knowii-oss/knowii/media/internal/codec"
	"github.com/knowii-oss/knowii/media/internal/track"
)

const (
	program = "/ffmpeg" // of the image in which tools/test/recorder.sh runs the tests
	fontsAt = "/fonts"
	name    = "film000000000000000a"
)

// guest is somebody of a session that a test makes. Each one has a color and a height of tone of their own, and the tone never pauses:
// so the heart finds them in the finished film.
type guest struct {
	hue, screen float64 // degrees. Two of them are 45 apart
	tone        float64 // Hz
}

var guests = map[string]guest{
	"ben": {hue: 215, screen: 170, tone: 6000},
	"ana": {hue: 45, tone: 6350},
	"cem": {hue: 125, tone: 6700},
	"eli": {hue: 290, tone: 7050},
	"nia": {hue: 0, tone: 7400},
}

func paint(hue float64) color.RGBA {
	in := func(n float64) uint8 {
		k := math.Mod(n+hue/60, 6)
		return uint8(255 * (0.85 - 0.75*max(0, min(k, 4-k, 1))))
	}
	return color.RGBA{in(5), in(3), in(1), 255}
}

func hexOf(c color.RGBA) string { return fmt.Sprintf("0x%02x%02x%02x", c.R, c.G, c.B) }

// session is a folder of the recorder, and the order that the application makes of it.
type session struct {
	t      *testing.T
	root   string
	order  Order
	tracks int
}

func newSession(t *testing.T, end int64) *session {
	t.Helper()
	s := &session{t: t, root: t.TempDir()}
	s.order = Order{Version: OrderVersion, Width: 640, Height: 360, Recordings: []Recording{{Folder: folder, End: end}}}
	s.make(os.MkdirAll(filepath.Join(s.root, "recordings", folder), 0o750))
	s.make(os.MkdirAll(filepath.Join(s.root, "films"), 0o750))
	return s
}

func (s *session) make(err error) {
	s.t.Helper()
	if err != nil {
		s.t.Fatal(err)
	}
}

func (s *session) path(file string) string {
	return filepath.Join(s.root, "recordings", s.last().Folder, file)
}
func (s *session) last() *Recording { return &s.order.Recordings[len(s.order.Recordings)-1] }

// another begins a second recording.
func (s *session) another(folder string, end int64) {
	s.order.Recordings = append(s.order.Recordings, Recording{Folder: folder, End: end})
	s.make(os.MkdirAll(filepath.Join(s.root, "recordings", folder), 0o750))
}

func (s *session) maker() *Maker {
	return &Maker{Version: "test", FFmpeg: program, Fonts: fontsAt, Recordings: filepath.Join(s.root, "recordings"), Films: filepath.Join(s.root, "films"), Longest: time.Minute,
		Free: func() (int64, error) { return 1 << 40, nil }, said: s.t.Output()}
}

func (s *session) film() string { return filepath.Join(s.root, "films", name, filmName) }

// makes the film, and says what the application learns about it.
func (s *session) makes(m *Maker) Result {
	s.t.Helper()
	s.make(s.order.Check())
	result, err := m.make(context.Background(), name, s.order, func(int64, int64) {})
	if err != nil {
		s.t.Fatalf("no film: %v", err)
	}
	return result
}

func tool(t *testing.T, args ...string) []byte {
	t.Helper()
	run := exec.Command(program, append([]string{"-v", "error", "-nostdin", "-y"}, args...)...)
	var said []byte
	out, err := run.Output()
	if failed, ok := err.(*exec.ExitError); ok {
		said = failed.Stderr
	}
	if err != nil {
		t.Fatalf("ffmpeg: %v %s", err, said)
	}
	return out
}

func sec(ms int64) string { return fmt.Sprintf("%.3f", float64(ms)/second) }

// newTrack gives the name of the first file of a track.
func (s *session) newTrack() string {
	s.tracks++
	return fmt.Sprintf("t%d-1.mkv", s.tracks)
}

// add puts a person into the order, with a file that the application lets them have until to.
func (s *session) add(person string, f File) *File {
	known := false
	for _, p := range s.order.People {
		known = known || p.Key == person
	}
	if !known {
		s.order.People = append(s.order.People, Person{Key: person, Name: "Name of " + person, Letters: "N" + person[:1]})
	}
	f.Person = person
	r := s.last()
	r.Files = append(r.Files, f)
	return &r.Files[len(r.Files)-1]
}

// picture writes a file of one color, with a white square in the first fifth of each second. It is from the first moment to the last one,
// whatever the order says.
func (s *session) picture(file string, hue float64, w, h int, from, to int64) {
	flash := fmt.Sprintf("drawbox=x=iw*0.35:y=ih*0.3:w=iw*0.3:h=ih*0.4:t=fill:color=white:enable='lt(mod(t+%s,1),0.2)'", sec(from))
	tool(s.t, "-filter_complex", fmt.Sprintf("color=c=%s:s=%dx%d:r=24:d=%s,%s[v]", hexOf(paint(hue)), w, h, sec(to-from), flash), "-map", "[v]",
		"-c:v", "libx264", "-preset", "ultrafast", "-pix_fmt", "yuv420p", "-g", "240", "-bf", "0", "-output_ts_offset", sec(from), "-f", "matroska", s.path(file))
}

// voice writes a file with the tone of a person, and their speech in the times of talk: a sound that comes and goes as syllables do.
func (s *session) voice(file string, tone, level float64, from, to int64, talk ...turn) {
	s.sound(file, from, to, func(at float64) float64 {
		x := 0.006 * math.Sin(2*math.Pi*tone*at)
		for _, one := range talk {
			if ms := int64(at * second); one.From <= ms && ms < one.To {
				x += level * math.Sin(2*math.Pi*400*at) * max(0, math.Sin(2*math.Pi*2*at))
			}
		}
		return x
	})
}

// sound writes a file with any sound. at is the time of the recording, in seconds.
func (s *session) sound(file string, from, to int64, sound func(at float64) float64) {
	n := (to - from) * 48
	b := make([]byte, 0, 4*n)
	for i := range n {
		b = binary.LittleEndian.AppendUint32(b, math.Float32bits(float32(sound(float64(i)/48000+float64(from)/second))))
	}
	raw := s.path(file) + ".raw"
	s.make(os.WriteFile(raw, b, 0o600))
	tool(s.t, "-f", "f32le", "-ar", "48000", "-ac", "1", "-i", raw, "-c:a", "opus", "-strict", "-2", "-b:a", "64k", "-output_ts_offset", sec(from), "-f", "matroska", s.path(file))
	s.make(os.Remove(raw))
}

// tail is what the application leaves out at the end of each track. See the page of the film maker.
const tail = 500

// stay is a time in which a person is in the recording, as it happens with a real one: they say yes, and at the end the recorder learns of
// their no a moment later. The files go on until then, and the application takes the tail of each track away.
type stay struct {
	person  string
	yes, no int64
	level   float64
	talk    []turn
}

const (
	learnsYes = 100
	learnsNo  = 450
)

func (s *session) stays(all []stay, tail int64) {
	for _, one := range all {
		g := guests[one.person]
		from, to := one.yes+learnsYes, min(one.no+learnsNo, s.last().End)
		f := File{Kind: track.Camera, Codec: codec.H264, Width: 320, Height: 180, From: from, To: to - tail, Name: s.newTrack()}
		s.picture(f.Name, g.hue, 320, 180, from, to)
		s.add(one.person, f)
		f = File{Kind: track.Microphone, Codec: codec.Opus, From: from, To: to - tail, Name: s.newTrack()}
		s.voice(f.Name, g.tone, one.level, from, to, one.talk...)
		s.add(one.person, f)
	}
}

// is puts somebody into the session with a camera and a microphone, from one moment to another, and lets them talk all the time.
func (s *session) is(person string, from, to int64) {
	s.stays([]stay{{person: person, yes: from - learnsYes, no: to - learnsNo + tail, level: 0.4, talk: []turn{{from, to}}}}, tail)
}
