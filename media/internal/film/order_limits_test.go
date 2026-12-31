package film

import (
	"bytes"
	"encoding/binary"
	"errors"
	"fmt"
	"math"
	"slices"
	"strings"
	"testing"

	"github.com/knowii-oss/knowii/media/internal/codec"
	"github.com/knowii-oss/knowii/media/internal/track"
)

// largest is an order that has as much of something as an order may have.
func largest(people, recordings, files int) (o Order) {
	o = Order{Version: OrderVersion, Width: 1600, Height: 900}
	for i := range people {
		o.People = append(o.People, Person{Key: fmt.Sprintf("p%d", i), Name: "Ben", Letters: "B"})
	}
	n := 0
	for i := range recordings {
		r := Recording{Folder: fmt.Sprintf("abcdefghij%d", i), End: 1000}
		for range max(1, files/recordings) {
			r.Files = append(r.Files, File{Name: fmt.Sprintf("t%d-1.mkv", n), Person: fmt.Sprintf("p%d", n%people), Kind: track.Microphone, Codec: codec.Opus, To: 1000})
			n++
		}
		o.Recordings = append(o.Recordings, r)
	}
	return o
}

func TestTheLimitsOfAnOrder(t *testing.T) {
	change := func(do func(o *Order)) Order {
		o := largest(1, 1, 1)
		do(&o)
		return o
	}
	camera := func(w, h int) Order {
		return change(func(o *Order) {
			f := &o.Recordings[0].Files[0]
			f.Kind, f.Codec, f.Width, f.Height = track.Camera, codec.VP8, w, h
		})
	}
	name := func(name, letters string) Order {
		return change(func(o *Order) { o.People[0].Name, o.People[0].Letters = name, letters })
	}
	size := func(w int) Order { return change(func(o *Order) { o.Width, o.Height = w, w*9/16 }) }
	end := func(ms int64) Order { return change(func(o *Order) { o.Recordings[0].End = ms }) }
	for _, c := range []struct {
		what       string
		good, more Order
	}{
		{"people", largest(mostPeople, 1, mostPeople), largest(mostPeople+1, 1, mostPeople+1)},
		{"recordings", largest(1, mostRecordings, 1), largest(1, mostRecordings+1, 1)},
		{"files", largest(1, 1, mostFiles), largest(1, 1, mostFiles+1)},
		{"the length of a recording", end(longestRecording), end(longestRecording + 1)},
		{"the length of a name", name(strings.Repeat("n", longestName), "N"), name(strings.Repeat("n", longestName+1), "N")},
		{"the length of the letters", name("Ben", strings.Repeat("n", longestLetters)), name("Ben", strings.Repeat("n", longestLetters+1))},
		{"the width of a camera", camera(largestSide, 10), camera(largestSide+1, 10)},
		{"the height of a camera", camera(10, largestSide), camera(10, largestSide+1)},
		{"the size of the film", size(1920), size(1952)},
		{"a small film", size(640), size(608)},
		{"a size that is not whole boxes", size(1600), size(1616)},
	} {
		if err := c.good.Check(); err != nil {
			t.Errorf("%s, as much as there may be: %v", c.what, err)
		}
		if err := c.more.Check(); !errors.Is(err, ErrField) {
			t.Errorf("%s, more than there may be: %v", c.what, err)
		}
	}
}

// A value that no sound has counts as silence, and what comes after it is measured as before.
func TestASampleThatIsNoSound(t *testing.T) {
	sound := func(first float32) []byte {
		b := make([]byte, 4*stepSize*20)
		for i := range len(b) / 4 {
			x := float32(0.1 * math.Sin(2*math.Pi*1000*float64(i)/hearRate))
			if i == 0 {
				x = first
			}
			binary.LittleEndian.PutUint32(b[4*i:], math.Float32bits(x))
		}
		return b
	}
	want, err := listen(bytes.NewReader(sound(0)))
	if err != nil {
		t.Fatal(err)
	}
	for _, bad := range []float32{float32(math.NaN()), float32(math.Inf(1)), float32(math.Inf(-1)), 1e30} {
		if got, err := listen(bytes.NewReader(sound(bad))); err != nil || !slices.Equal(got, want) {
			t.Errorf("after %v the loudness is another one: %v", bad, err)
		}
	}
}
