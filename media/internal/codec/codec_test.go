package codec

import (
	"bytes"
	"encoding/hex"
	"fmt"
	"math/bits"
	"math/rand/v2"
	"strconv"
	"strings"
	"testing"

	"github.com/pion/rtp/codecs"
)

func hexed(t *testing.T, text string) []byte {
	t.Helper()
	b, err := hex.DecodeString(text)
	if err != nil {
		t.Fatal(err)
	}
	return b
}

// vp8Packets cuts a picture as a browser does, with a number of 15 bits.
func vp8Packets(picture []byte, number int, size int) (packets [][]byte) {
	for first := true; len(picture) > 0; first = false {
		n := min(size, len(picture))
		head := []byte{0x80, 0x80, 0x80 | byte(number>>8), byte(number)}
		if first {
			head[0] |= 0x10
		}
		packets = append(packets, append(head, picture[:n]...))
		picture = picture[n:]
	}
	return packets
}

func full(width, height int) []byte {
	return append([]byte{0x10, 0, 0, 0x9D, 1, 0x2A, byte(width), byte(width >> 8), byte(height), byte(height >> 8)}, bytes.Repeat([]byte{7}, 3000)...)
}

func TestVP8(t *testing.T) {
	c, ok := ForVideo("video/VP8")
	if !ok {
		t.Fatal("VP8 is not known")
	}
	data := full(640, 360)
	packets := vp8Packets(data, 32767, 1100)
	if len(packets) != 3 || !c.Begins(packets[0]) || c.Begins(packets[1]) || c.Begins(nil) {
		t.Error("the first packet of a picture is not the one that begins it")
	}
	p, ok := c.Picture(packets)
	if !ok || !p.Key || !bytes.Equal(p.Data, data) || p.Number != 32767 || p.Numbers != 1<<15 || !p.Format.Same(Format{Codec: VP8, Width: 640, Height: 360}) {
		t.Errorf("a full picture: %v %+v %d %d", ok, p.Format, p.Number, p.Numbers)
	}
	short := append([]byte{0x90, 0x80, 0x05}, 0x11, 1, 2)
	if p, ok = c.Picture([][]byte{short}); !ok || p.Key || p.Number != 5 || p.Numbers != 128 || !bytes.Equal(p.Data, []byte{0x11, 1, 2}) {
		t.Errorf("a small picture: %v %+v", ok, p)
	}
	broken := full(640, 360)
	broken[3] = 0
	for name, packets := range map[string][][]byte{
		"nothing":              nil,
		"no content":           {{0x10}},
		"a broken full one":    vp8Packets(broken, 1, 1100),
		"a full one, cut":      {{0x10, 0x10, 0, 0, 0x9D}},
		"a full one, no width": vp8Packets(full(0, 360), 1, 1100),
		"a full one, too wide": vp8Packets(full(16383, 360), 1, 1100),
	} {
		if _, ok := c.Picture(packets); ok {
			t.Errorf("%s is taken for a picture", name)
		}
	}
}

func TestH264(t *testing.T) {
	c, ok := ForVideo("video/H264")
	if !ok {
		t.Fatal("H.264 is not known")
	}
	sequence, picture := hexed(t, "6742c01f8c8d402802dd80a040000003004000000c03c60ca8"), hexed(t, "68ce3c80")
	full := append([]byte{0x65}, bytes.Repeat([]byte{9}, 3000)...)
	payloader := codecs.H264Payloader{}
	var stream []byte
	for _, unit := range [][]byte{sequence, picture, full} {
		stream = append(append(stream, 0, 0, 0, 1), unit...)
	}
	packets := payloader.Payload(1100, stream)
	if len(packets) < 4 || !c.Begins(packets[0]) || c.Begins(packets[2]) || c.Begins(nil) {
		t.Error("the first packet of a picture is not the one that begins it")
	}
	p, ok := c.Picture(packets)
	if !ok || !p.Key || p.Format.Codec != H264 || p.Format.Width != 1280 || p.Format.Height != 720 {
		t.Fatalf("a full picture: %v %+v", ok, p.Format)
	}
	want := append([]byte{1, 0x42, 0xC0, 0x1F, 0xFF, 0xE1, 0, byte(len(sequence))}, sequence...)
	want = append(append(want, 1, 0, byte(len(picture))), picture...)
	if !bytes.Equal(p.Format.Config, want) {
		t.Errorf("the head of the file: %x", p.Format.Config)
	}
	if !bytes.Equal(p.Data, append([]byte{0, 0, 0x0B, 0xB9}, full...)) {
		t.Errorf("the picture holds %d bytes", len(p.Data))
	}
	if p, ok = c.Picture([][]byte{{0x41, 1, 2, 3}}); !ok || p.Key || p.Numbers != 0 || len(p.Data) != 8 {
		t.Errorf("a small picture: %v %+v", ok, p)
	}
	for name, packets := range map[string][][]byte{
		"nothing":                       nil,
		"the head alone":                {sequence, picture},
		"a full one without its head":   {{0x65, 1, 2, 3}},
		"a kind of packet for no use":   {{0x7F, 1, 2, 3}},
		"a full one with a broken head": {{0x67, 1}, picture, {0x65, 1, 2}},
	} {
		if _, ok := c.Picture(packets); ok {
			t.Errorf("%s is taken for a picture", name)
		}
	}
}

// sequence writes the head of H.264 from its specification: each entry is a number and its bits, or -1 for one without a fixed length.
func sequence(entries ...[2]int) []byte {
	var text string
	for _, e := range entries {
		value, length := e[0], e[1]
		if length < 0 {
			value++
			length = 2*bits.Len(uint(value)) - 1
		}
		text += fmt.Sprintf("%0*b", length, value)
	}
	text += "1" + strings.Repeat("0", 7-len(text)%8)
	unit := []byte{0x67}
	for ; len(text) > 0; text = text[8:] {
		value, _ := strconv.ParseUint(text[:8], 2, 8)
		if value <= 3 && bytes.HasSuffix(unit, []byte{0, 0}) {
			unit = append(unit, 3)
		}
		unit = append(unit, byte(value))
	}
	return unit
}

func TestTheSizeOfH264(t *testing.T) {
	const free = -1
	start := func(profile int) [][2]int { return [][2]int{{profile, 8}, {0, 8}, {31, 8}, {0, free}} }
	for _, c := range []struct {
		name          string
		sequence      []byte
		width, height int
	}{
		{"a camera on its side", sequence(append(start(66), [][2]int{{4, free}, {2, free}, {1, free}, {0, 1}, {22, free}, {39, free}, {1, 1}, {1, 1}, {1, 1}, {0, free}, {4, free}, {0, free}, {0, free}, {0, 1}}...)...), 360, 640},
		{"1920 by 1080, cut from 1088", sequence(append(start(77), [][2]int{{4, free}, {0, free}, {6, free}, {1, free}, {0, 1}, {119, free}, {67, free}, {1, 1}, {1, 1}, {1, 1}, {0, free}, {0, free}, {0, free}, {4, free}, {0, 1}}...)...), 1920, 1080},
		{"the high profile", sequence(append(start(100), [][2]int{{1, free}, {0, free}, {0, free}, {0, 1}, {0, 1}, {4, free}, {2, free}, {1, free}, {0, 1}, {39, free}, {22, free}, {1, 1}, {1, 1}, {1, 1}, {0, free}, {0, free}, {0, free}, {4, free}, {0, 1}}...)...), 640, 360},
		{"a byte that is not of the content", sequence([][2]int{{66, 8}, {0, 8}, {0, 8}, {63, free}, {4, free}, {2, free}, {1, free}, {0, 1}, {39, free}, {29, free}, {1, 1}, {1, 1}, {0, 1}, {0, 1}}...), 640, 480},
		{"another way to count, and lines in two halves", sequence(append(start(77), [][2]int{{4, free}, {1, free}, {0, 1}, {0, free}, {0, free}, {2, free}, {3, free}, {3, free}, {1, free}, {0, 1}, {39, free}, {14, free}, {0, 1}, {0, 1}, {1, 1}, {0, 1}, {0, 1}}...)...), 640, 480},
		{"lists of the high profile", sequence(append(start(100), [][2]int{{1, free}, {0, free}, {0, free}, {0, 1}, {1, 1}}...)...), 0, 0},
	} {
		if width, height := size(c.sequence); width != c.width || height != c.height {
			t.Errorf("%s: %d by %d, want %d by %d", c.name, width, height, c.width, c.height)
		}
	}
}

func TestOthersAreNotKnown(t *testing.T) {
	for _, mime := range []string{"video/vp9", "video/av1", "video/h265", "audio/opus", ""} {
		if _, ok := ForVideo(mime); ok {
			t.Errorf("%q is taken for pictures that can be stored", mime)
		}
	}
	if !IsOpus("audio/OPUS") || IsOpus("audio/red") || IsOpus("audio/PCMU") {
		t.Error("only Opus is a sound that can be stored")
	}
}

// A sender can send what it likes. Nothing of it may stop the recorder.
func TestStrangePacketsDoNoHarm(t *testing.T) {
	random := rand.New(rand.NewPCG(3, 4))
	starts := [][]byte{nil, {0x90, 0x80, 0x80}, {0x10}, {0x67, 0x64}, {0x67, 0x42}, {0x7C, 0x85}, {0x78, 0, 4}, {0x65}}
	for range 60000 {
		var packets [][]byte
		for range 1 + random.IntN(3) {
			b := append([]byte(nil), starts[random.IntN(len(starts))]...)
			for range random.IntN(40) {
				b = append(b, byte(random.Uint32()>>random.IntN(30)))
			}
			packets = append(packets, b)
		}
		for _, c := range []Video{vp8{}, h264{}} {
			c.Begins(packets[0])
			if p, ok := c.Picture(packets); ok && p.Key && !fits(p.Format.Width, p.Format.Height) {
				t.Fatalf("a size of %d by %d", p.Format.Width, p.Format.Height)
			}
		}
	}
}
