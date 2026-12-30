package film

import (
	"bytes"
	"encoding/binary"
	"math"
	"math/rand/v2"
	"slices"
	"testing"
)

// hears gives what the ears take from a sound of so many seconds.
func hears(t *testing.T, seconds float64, sound func(at float64) float64) loudness {
	t.Helper()
	var b bytes.Buffer
	for i := range int(seconds * hearRate) {
		_ = binary.Write(&b, binary.LittleEndian, float32(sound(float64(i)/hearRate)))
	}
	l, err := listen(&b)
	if err != nil {
		t.Fatal(err)
	}
	return l
}

func sine(hz, level float64) func(float64) float64 {
	return func(at float64) float64 { return level * math.Sin(2*math.Pi*hz*at) }
}

// speech is a sound that comes and goes like syllables, in the times that are given (in seconds), over a very quiet noise.
func speech(level float64, times ...[2]float64) func(float64) float64 {
	return func(at float64) float64 {
		x := 0.0003 * (rand.Float64() - 0.5)
		for _, t := range times {
			if t[0] <= at && at < t[1] {
				x += level * math.Sin(2*math.Pi*300*at) * max(0, math.Sin(2*math.Pi*2*at))
			}
		}
		return x
	}
}

func TestLoudness(t *testing.T) {
	// The standard says it: a tone of 997 Hz at full level in one channel has -3.01 LUFS
	for _, c := range []struct{ hz, level, want float64 }{{997, 1, -3.01}, {997, 0.1, -23.01}, {20, 1, -16.6}, {4000, 0.1, -19.7}} {
		if got := hears(t, 5, sine(c.hz, c.level)).lufs(); math.Abs(got-c.want) > 0.3 {
			t.Errorf("%.0f Hz at %.1f: %.2f LUFS, want %.2f", c.hz, c.level, got, c.want)
		}
	}
	// A pause does not make a person quieter
	pause := func(at float64) float64 { return map[bool]float64{true: sine(997, 0.1)(at)}[at < 5] }
	if got := hears(t, 30, pause).lufs(); math.Abs(got+23.01) > 0.5 {
		t.Errorf("with a pause: %.2f LUFS", got)
	}
}

func TestGain(t *testing.T) {
	for _, c := range []struct {
		what  string
		level float64
		want  float64
	}{{"as loud as the film", 0.178, 0}, {"loud", 1, -15}, {"quiet", 0.05, 11}, {"very quiet", 0.005, 15}, {"nothing", 0, 0}} {
		if got := hears(t, 3, sine(997, c.level)).gain(); math.Abs(got-c.want) > 0.3 {
			t.Errorf("%s: %.1f dB, want %.1f", c.what, got, c.want)
		}
	}
	if got := hears(t, 1, func(float64) float64 { return math.Inf(1) }).gain(); got != 0 {
		t.Errorf("a sound that cannot be: %.1f dB", got)
	}
}

func TestTurns(t *testing.T) {
	for _, c := range []struct {
		what  string
		sound func(float64) float64
		want  []turn
	}{
		{"a turn begins a moment before its first word", speech(0.3, [2]float64{5, 10}), []turn{{4700, 9800}}},
		{"at the start", speech(0.3, [2]float64{0, 4}), []turn{{0, 3800}}},
		{"a quiet microphone", speech(0.02, [2]float64{5, 10}), []turn{{4700, 9800}}},
		{"a short word is no turn", speech(0.3, [2]float64{5, 6}, [2]float64{12, 16}), []turn{{11700, 15800}}},
		{"a pause of a breath", speech(0.3, [2]float64{5, 8}, [2]float64{8.5, 12}), []turn{{4700, 11800}}},
		{"a long pause", speech(0.3, [2]float64{5, 8}, [2]float64{11, 14}), []turn{{4700, 7800}, {10700, 13800}}},
		{"a tone that never pauses", sine(400, 0.3), nil},
		{"nothing", func(float64) float64 { return 0 }, nil},
		{"a very quiet noise", speech(0), nil},
	} {
		got := hears(t, 20, c.sound).turns()
		if !slices.EqualFunc(got, c.want, func(a, b turn) bool { return max(a.From-b.From, b.From-a.From, a.To-b.To, b.To-a.To) <= 100 }) {
			t.Errorf("%s: %v, want %v", c.what, got, c.want)
		}
	}
}

// A fan runs for an hour, and somebody speaks over it for ten seconds.
func TestAnHourOfNoise(t *testing.T) {
	noise := func(at float64) float64 { return 0.05 * (rand.Float64() - 0.5) }
	l := hears(t, 60, noise)
	hour := slices.Repeat(l, 60)
	if got := hour.turns(); len(got) != 0 {
		t.Errorf("a fan speaks: %v", got)
	}
	over := hears(t, 10, func(at float64) float64 { return noise(at) + speech(0.3, [2]float64{0, 10})(at) })
	copy(hour[6000:], over)
	if got := hour.turns(); len(got) != 1 || got[0].From != 599700 || got[0].To < 609500 || got[0].To > 610000 {
		t.Errorf("over the fan: %v", got)
	}
}
