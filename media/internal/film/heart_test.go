package film

import (
	"bytes"
	"encoding/binary"
	"math"
	"os"
	"path/filepath"
	"testing"

	"github.com/knowii-oss/knowii/media/internal/codec"
	"github.com/knowii-oss/knowii/media/internal/track"
)

// found says in which pictures (15 in a second) and in which tenths of a second of a film each person is.
type found struct {
	seen, heard map[string][]int
	pictures    int
	tenths      int
}

const (
	viewW, viewH = 320, 180
	fewPoints    = 6
)

// heart looks at each picture and listens to each tenth of a second of a finished film. It knows the color and the tone of each guest,
// and nothing of what the film maker did.
func heart(t *testing.T, film string) found {
	t.Helper()
	f := found{seen: map[string][]int{}, heard: map[string][]int{}}
	colors := map[string]float64{}
	for who, g := range guests {
		colors[who] = g.hue
		if g.screen != 0 {
			colors[who+" screen"] = g.screen
		}
	}
	raw := tool(t, "-i", film, "-filter_complex", "[0:v]scale=320:180:flags=area,format=rgb24[v]", "-map", "[v]", "-f", "rawvideo", "/dev/stdout")
	for size := viewW * viewH * 3; len(raw) >= size; raw = raw[size:] {
		count := map[string]int{}
		for i := 0; i < size; i += 3 {
			r, g, b := float64(raw[i]), float64(raw[i+1]), float64(raw[i+2])
			high, low := max(r, g, b), min(r, g, b)
			d := high - low
			if d <= 60 || d/high <= 0.45 {
				continue
			}
			hue := 60 * ((r-g)/d + 4)
			if high == r {
				hue = 60 * math.Mod((g-b)/d+6, 6)
			} else if high == g {
				hue = 60 * ((b-r)/d + 2)
			}
			for who, own := range colors {
				if math.Abs(math.Mod(hue-own+540, 360)-180) < 12 {
					count[who]++
				}
			}
		}
		for who, n := range count {
			if n >= fewPoints {
				f.seen[who] = append(f.seen[who], f.pictures)
			}
		}
		f.pictures++
	}

	const rate, step = 16000, 1600
	pcm := tool(t, "-i", film, "-filter_complex", "[0:a]aresample=16000,aformat=sample_fmts=flt:channel_layouts=mono[a]", "-map", "[a]", "-f", "f32le", "/dev/stdout")
	samples := make([]float32, len(pcm)/4)
	if _, err := binary.Decode(pcm, binary.LittleEndian, samples); err != nil {
		t.Fatal(err)
	}
	for ; len(samples) >= step; samples = samples[step:] {
		tone := func(hz float64) float64 {
			var re, im, sum float64
			for i, x := range samples[:step] {
				window := 0.5 - 0.5*math.Cos(2*math.Pi*float64(i)/step)
				sin, cos := math.Sincos(2 * math.Pi * hz * float64(i) / rate)
				re, im, sum = re+window*float64(x)*cos, im+window*float64(x)*sin, sum+window
			}
			return 2 * math.Hypot(re, im) / sum
		}
		for who, g := range guests {
			if v := tone(g.tone); v > 0.0012 && v > 5*max(tone(g.tone-90), tone(g.tone+90)) {
				f.heard[who] = append(f.heard[who], f.tenths)
			}
		}
		f.tenths++
	}
	return f
}

// without counts the pictures and the tenths in which somebody is there without a yes. After a no nothing is tolerated: not one picture that
// lasts longer than their yes.
func (f found) without(all []stay, sharing map[string][]stay) (pictures, tenths int) {
	inside := func(all []stay, who string, from, to float64) bool {
		for _, s := range all {
			if s.person == who && float64(s.yes) <= from && to <= float64(s.no) {
				return true
			}
		}
		return false
	}
	for who, seen := range f.seen {
		stays := all
		if sharing[who] != nil {
			stays = sharing[who]
		}
		for _, i := range seen {
			if !inside(stays, who, float64(i)*second/fps, float64(i+1)*second/fps) {
				pictures++
			}
		}
	}
	for who, heard := range f.heard {
		for _, i := range heard {
			if !inside(all, who, float64(i)*100, float64(i+1)*100) {
				tenths++
			}
		}
	}
	return pictures, tenths
}

// theSession is one session with everything that can happen to a yes: a no while the person talks on, a no and a yes again, somebody who
// never says yes and is loud, a shared screen, and a quiet microphone.
func theSession(t *testing.T, tail int64) (*session, []stay, map[string][]stay) {
	const end = 36000
	s := newSession(t, end)
	stays := []stay{
		{person: "ben", yes: 0, no: end, level: 0.4, talk: []turn{{0, 5000}, {30000, 36000}}},
		{person: "ana", yes: 1000, no: 9000, level: 0.4, talk: []turn{{4000, 9500}}},
		{person: "ana", yes: 14000, no: 35000, level: 0.4, talk: []turn{{15000, 18000}}},
		{person: "eli", yes: 0, no: 22000, level: 0.4, talk: []turn{{8000, 23000}}},
		{person: "cem", yes: 2000, no: 34000, level: 0.06, talk: []turn{{25000, 30000}}},
	}
	s.stays(stays, tail)
	screen := File{Kind: track.Screen, Codec: codec.H264, Width: 640, Height: 360, From: 12100, To: 27000 - tail, Name: s.newTrack()}
	s.picture(screen.Name, guests["ben"].screen, 640, 360, screen.From, 27000)
	s.add("ben", screen)
	// Her files are beside the others, and no order names them
	s.picture("t90-1.mkv", guests["nia"].hue, 640, 360, 0, end)
	s.sound("t91-1.mkv", 0, end, func(at float64) float64 { return 0.1 * math.Sin(2*math.Pi*guests["nia"].tone*at) })
	return s, stays, map[string][]stay{"ben screen": {{person: "ben screen", yes: 12000, no: 27000}}}
}

func TestNobodyIsInTheFilmWithoutAYes(t *testing.T) {
	t.Parallel()
	s, stays, sharing := theSession(t, tail)
	result := s.makes(s.maker())
	f := heart(t, s.film())
	if pictures, tenths := f.without(stays, sharing); pictures != 0 || tenths != 0 {
		t.Errorf("%d pictures and %d tenths of a second without a yes", pictures, tenths)
	}
	if f.pictures != 540 || f.tenths != 360 || result.LengthMs != 36000 || result.MissingMs != 0 || !result.HasSound {
		t.Errorf("%d pictures, %d tenths, %+v", f.pictures, f.tenths, result)
	}
	// and everybody who said yes is there, also the quiet one
	for who, least := range map[string][2]int{"ben": {400, 350}, "ana": {250, 280}, "eli": {200, 210}, "cem": {60, 310}, "ben screen": {200, 0}} {
		if len(f.seen[who]) < least[0] || len(f.heard[who]) < least[1] {
			t.Errorf("%s is in %d pictures and %d tenths", who, len(f.seen[who]), len(f.heard[who]))
		}
	}
	if left, _ := os.ReadDir(filepath.Dir(s.film())); len(left) != 2 {
		t.Errorf("beside the film stays %v", left)
	}
}

func TestTheHeartFindsWhatIsLeftOfSomebody(t *testing.T) {
	t.Parallel()
	s, stays, sharing := theSession(t, 0) // the order of an application that does not take the tail away
	s.makes(s.maker())
	if pictures, tenths := heart(t, s.film()).without(stays, sharing); pictures == 0 || tenths == 0 {
		t.Errorf("without the tail, the heart finds %d pictures and %d tenths", pictures, tenths)
	}

	// One picture in a corner, and one tenth of a second, of somebody who never said yes
	s, stays, sharing = theSession(t, tail)
	s.makes(s.maker())
	c := paint(guests["nia"].hue)
	spoiled := filepath.Join(s.root, "spoiled.mp4")
	var beep bytes.Buffer
	for i := range 4800 {
		_ = binary.Write(&beep, binary.LittleEndian, float32(0.1*math.Sin(2*math.Pi*guests["nia"].tone*float64(i)/48000)))
	}
	s.make(os.WriteFile(filepath.Join(s.root, "beep"), beep.Bytes(), 0o600))
	box := "[0:v]drawbox=x=580:y=300:w=50:h=50:t=fill:color=" + hexOf(c) + ":enable='eq(n,200)'[v];[1:a]adelay=20000:all=1[b];[0:a][b]amix=2:normalize=0:duration=first[a]"
	tool(t, "-i", s.film(), "-f", "f32le", "-ar", "48000", "-ac", "1", "-i", filepath.Join(s.root, "beep"), "-filter_complex", box, "-map", "[v]", "-map", "[a]",
		"-c:v", "libx264", "-preset", "ultrafast", "-c:a", "aac", "-f", "mp4", spoiled)
	f := heart(t, spoiled)
	if pictures, tenths := f.without(stays, sharing); pictures != 1 || tenths < 1 || tenths > 2 || f.seen["nia"][0] != 200 {
		t.Errorf("one picture and one tenth of a second: the heart finds %d and %d", pictures, tenths)
	}
}
