package track

import (
	"bytes"
	"encoding/binary"
	"errors"
	"math/rand/v2"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"github.com/knowii-oss/knowii/media/internal/clock"
	"github.com/knowii-oss/knowii/media/internal/matroska/matroskatest"
)

const second = clock.Second

// heard keeps what the track tells.
type heard struct {
	begins, ends []File
	errors       []error
}

func (h *heard) FileBegins(f File) { h.begins = append(h.begins, f) }
func (h *heard) FileEnds(f File)   { h.ends = append(h.ends, f) }
func (h *heard) Fails(err error)   { h.errors = append(h.errors, err) }

// arrival is one packet on its way. The media server decides the number.
type arrival struct {
	at int64
	Packet
}

// sender makes pictures of three packets, or sounds. Each picture holds the moment at which it was taken and says which one it needs.
type sender struct {
	kind      Kind
	mime      string
	sequence  uint16
	timestamp uint32
	picture   int
	width     int
	wantFull  bool
	asked     int
	noNumbers bool
	random    *rand.Rand
}

func newSender(kind Kind) *sender {
	s := &sender{kind: kind, mime: "video/VP8", sequence: 65000, timestamp: 1<<32 - 900_000, width: 640, wantFull: true, random: rand.New(rand.NewPCG(5, 6))}
	if kind.Sound() {
		s.mime = "audio/opus"
	}
	return s
}

func (s *sender) rate() uint32 {
	if s.kind.Sound() {
		return 48000
	}
	return 90000
}

func (s *sender) stamp(taken int64) uint32 {
	return s.timestamp + uint32(taken/ms*int64(s.rate())/1000)
}

// content is what a test finds again in the file: the moment, the number of the picture, and whether it needs the one before.
func content(taken int64, picture int, full bool, width int) []byte {
	var b []byte
	if full {
		b = append([]byte{0x10, 0, 0, 0x9D, 1, 0x2A}, byte(width), byte(width>>8), 0x68, 1)
	} else {
		b = []byte{0x11, 0, 0, 0, 0, 0, 0, 0, 0, 0}
	}
	b = binary.BigEndian.AppendUint64(b, uint64(taken))
	b = binary.BigEndian.AppendUint32(b, uint32(picture))
	return append(b, bytes.Repeat([]byte{1}, 2500)...)
}

// take makes the packets of what the sender has at a moment.
func (s *sender) take(taken int64) (packets []Packet) {
	if s.kind.Sound() {
		s.sequence++
		return []Packet{{s.sequence, s.stamp(taken), true, binary.BigEndian.AppendUint64([]byte{0xFC}, uint64(taken))}}
	}
	data := content(taken, s.picture, s.wantFull, s.width)
	head := []byte{0x80, 0x80, 0x80 | byte(s.picture>>8)&0x7F, byte(s.picture)}
	if s.noNumbers {
		head = []byte{0x80, 0x20, 0}
	}
	s.wantFull = false
	s.picture++
	for first := true; len(data) > 0; first = false {
		n := min(len(data), 1000)
		h := slices.Clone(head)
		if first {
			h[0] |= 0x10
		}
		s.sequence++
		packets = append(packets, Packet{s.sequence, s.stamp(taken), n == len(data), append(h, data[:n]...)})
		data = data[n:]
	}
	return packets
}

type stage struct {
	t      *testing.T
	folder string
	heard  heard
	person *clock.Person
	sender *sender
	track  *Track
	now    int64
	queue  []arrival
}

func newStage(t *testing.T, s *sender) *stage {
	t.Helper()
	g := &stage{t: t, folder: t.TempDir(), person: clock.NewPerson(), sender: s}
	var ok bool
	g.track, ok = New(Options{Name: "t1", Folder: g.folder, Kind: s.kind, MIME: s.mime, Rate: s.rate(), Person: g.person, Listener: &g.heard, AskPicture: func() {
		s.asked++
		s.wantFull = true
	}})
	if !ok {
		t.Fatalf("%s cannot be stored", s.mime)
	}
	return g
}

// way decides when a packet comes, or that it never does (below zero).
type way func(taken int64, p Packet) int64

func direct(taken int64, _ Packet) int64 { return taken + 5*ms }

// run sends from one moment to another, with a report each 3 seconds.
func (g *stage) run(from, till int64, w way) {
	every := 40 * ms
	if g.sender.kind.Sound() {
		every = 20 * ms
	}
	for g.now = from; g.now < till; g.now += 10 * ms {
		for len(g.queue) > 0 && g.queue[0].at <= g.now {
			p := g.queue[0].Packet
			p.Payload = slices.Clone(p.Payload)
			g.track.Push(p, g.queue[0].at)
			clear(p.Payload) // the network uses its memory again
			g.queue = g.queue[1:]
		}
		if g.now%every == 0 && w != nil {
			for _, p := range g.sender.take(g.now) {
				if at := w(g.now, p); at >= 0 {
					g.queue = append(g.queue, arrival{at, p})
				}
			}
			slices.SortStableFunc(g.queue, func(a, b arrival) int { return int((a.at - b.at) / ms) })
		}
		if g.now%(3*second) == second {
			g.track.Report(g.sender.stamp(g.now), g.now+1000*second, g.now+5*ms)
		}
		if g.now%(100*ms) == 0 {
			g.track.Tick(g.now)
		}
	}
}

// end closes the track and reads its files. Each picture must have the one that it needs, and lie at its moment.
func (g *stage) end() (stats Stats, pictures int) {
	g.t.Helper()
	stats = g.track.End(g.now)
	if len(g.heard.errors) > 0 {
		g.t.Fatal(g.heard.errors)
	}
	if len(g.heard.begins) != len(g.heard.ends) {
		g.t.Errorf("%d files began and %d ended", len(g.heard.begins), len(g.heard.ends))
	}
	for _, f := range g.heard.ends {
		file, err := matroskatest.Read(filepath.Join(g.folder, f.Name))
		if err != nil || !file.Complete {
			g.t.Fatalf("%s: %v", f.Name, err)
		}
		first, last := file.Blocks[0].At, file.Blocks[len(file.Blocks)-1].At
		info, _ := os.Stat(filepath.Join(g.folder, f.Name))
		if f.From != first || f.To != last || f.Bytes != info.Size() || f.Format.Width != file.Width {
			g.t.Errorf("the list says %+v, the file goes from %d to %d", f, first, last)
		}
		before := -1
		for i, b := range file.Blocks {
			data := b.Data[1:]
			if !g.sender.kind.Sound() {
				data = b.Data[10:]
				picture := int(binary.BigEndian.Uint32(data[8:]))
				if i == 0 && !b.Key || !b.Key && picture != before+1 {
					g.t.Errorf("%s: the picture %d comes after %d and is not a full one", f.Name, picture, before)
				}
				before = picture
			}
			if taken := int64(binary.BigEndian.Uint64(data)) / ms; b.At-taken > 100 || taken-b.At > 100 {
				g.t.Errorf("%s: taken at %d ms, stored at %d ms", f.Name, taken, b.At)
			}
			pictures++
		}
	}
	return stats, pictures
}

func TestAQuietTrack(t *testing.T) {
	for _, kind := range []Kind{Microphone, Camera, Screen, ScreenSound} {
		t.Run(string(kind), func(t *testing.T) {
			g := newStage(t, newSender(kind))
			g.run(0, 30*second, direct) // the numbers of 16 bits and of 32 bits begin again in it
			stats, pictures := g.end()
			want := 1500
			if !kind.Sound() {
				want = 750
			}
			if pictures != want || stats.Lost != 0 || stats.Dropped != 0 || stats.Reports != 10 || len(g.heard.begins) != 1 {
				t.Errorf("%d pictures, %+v, %d files", pictures, stats, len(g.heard.begins))
			}
		})
	}
}

func TestPacketsThatComeLateOrTwiceOrInAnotherOrder(t *testing.T) {
	for _, kind := range []Kind{Microphone, Camera} {
		g := newStage(t, newSender(kind))
		g.run(0, 60*second, func(taken int64, p Packet) int64 {
			if g.sender.random.IntN(50) == 0 { // lost, and sent again
				return taken + 5*ms + g.sender.random.Int64N(1300)*ms
			}
			at := taken + 5*ms + g.sender.random.Int64N(60)*ms
			if g.sender.random.IntN(20) == 0 {
				g.queue = append(g.queue, arrival{at + 30*ms, p})
			}
			return at
		})
		g.run(60*second, 62*second, nil)
		stats, pictures := g.end()
		if want := map[Kind]int{Microphone: 3000, Camera: 1500}[kind]; pictures != want || stats.Lost != 0 {
			t.Errorf("%s: %d of %d, %+v", kind, pictures, want, stats)
		}
	}
}

func TestALossAsksForAFullPicture(t *testing.T) {
	t.Run("a codec that counts its pictures", func(t *testing.T) { loss(t, false) })
	t.Run("a codec that does not", func(t *testing.T) { loss(t, true) })
}

func loss(t *testing.T, noNumbers bool) {
	s := newSender(Camera)
	s.noNumbers = noNumbers
	g := newStage(t, s)
	lost := 0
	g.run(0, 60*second, func(taken int64, p Packet) int64 {
		if taken > second && g.sender.random.IntN(300) == 0 {
			lost++
			return -1
		}
		return taken + 5*ms
	})
	g.run(60*second, 62*second, nil)
	stats, pictures := g.end()
	// Each loss costs the 1.5 s of the wait at most: the pictures that wait behind it need the one that is lost.
	if stats.Lost != lost || lost < 5 || stats.Dropped == 0 || pictures < 1500-lost*42 || g.sender.asked < 5 {
		t.Errorf("%d of 1500 pictures, %d packets lost, %+v, asked %d times", pictures, lost, stats, g.sender.asked)
	}
}

func TestTheQuestionForAFullPictureHasALimit(t *testing.T) {
	s := newSender(Camera)
	g := newStage(t, s)
	g.run(0, 5*second, direct)
	s.take(g.now) // one picture is lost, and the sender answers after 5 s
	s.asked = 0
	for ; g.now < 10*second; g.now += 40 * ms {
		s.wantFull = false
		for _, p := range s.take(g.now) {
			g.track.Push(p, g.now)
		}
	}
	if s.asked < 5 || s.asked > 11 {
		t.Errorf("asked %d times in 5 s", s.asked)
	}
}

func TestWhatWaitsBehindALossAtTheEnd(t *testing.T) {
	g := newStage(t, newSender(Microphone))
	g.run(0, 10*second, func(taken int64, _ Packet) int64 {
		if taken == 9500*ms {
			return -1
		}
		return taken + 5*ms
	})
	if stats, sounds := g.end(); sounds != 499 || stats.Lost != 1 {
		t.Errorf("%d sounds, %+v", sounds, stats)
	}
}

func TestALostSoundCostsNothingElse(t *testing.T) {
	g := newStage(t, newSender(Microphone))
	g.run(0, 20*second, func(taken int64, p Packet) int64 {
		if taken > 5*second && taken < 5500*ms {
			return -1
		}
		return taken + 5*ms
	})
	if stats, sounds := g.end(); stats.Lost != 24 || sounds != 1000-24 {
		t.Errorf("%d sounds, %+v", sounds, stats)
	}
}

// After an outage the media server can give the packets new numbers, so that no hole is left in them.
func TestALossThatTheNumbersDoNotShow(t *testing.T) {
	for name, byTime := range map[string]bool{"by the number of the picture": false, "by the time of the pictures": true} {
		t.Run(name, func(t *testing.T) {
			s := newSender(Camera)
			s.noNumbers = byTime
			g := newStage(t, s)
			hide := func(taken int64, p Packet) int64 {
				if byTime && taken == 10*second-200*ms && !p.Marker { // the outage begins: some packets come late
					return taken + 400*ms
				}
				return taken + 5*ms
			}
			g.run(0, 10*second, hide)
			sequence := s.sequence
			for at := 10 * second; at < 11*second; at += 40 * ms {
				s.take(at)
			}
			s.sequence, s.wantFull = sequence, false
			g.run(11*second, 20*second, hide)
			stats, pictures := g.end()
			if stats.Lost != 0 || stats.Dropped == 0 || stats.Dropped > 5 || pictures < 465 {
				t.Errorf("%d pictures, %+v", pictures, stats)
			}
		})
	}
}

func TestAScreenThatStandsStillIsNoLoss(t *testing.T) {
	s := newSender(Screen)
	s.noNumbers = true
	g := newStage(t, s)
	g.run(0, 10*second, direct)
	g.run(10*second, 15*second, nil)
	g.run(15*second, 20*second, direct)
	if stats, pictures := g.end(); stats.Dropped != 0 || pictures != 375 || s.asked != 1 {
		t.Errorf("%d pictures, %+v, asked %d times", pictures, stats, s.asked)
	}
}

func TestAFullPictureEachMinute(t *testing.T) {
	g := newStage(t, newSender(Camera))
	g.run(0, 310*second, direct)
	g.end()
	file, err := matroskatest.Read(filepath.Join(g.folder, "t1-1.mkv"))
	if err != nil {
		t.Fatal(err)
	}
	var full []int64
	for _, b := range file.Blocks {
		if b.Key {
			full = append(full, b.At/1000)
		}
	}
	for i := 2; i < len(full); i++ { // the first two are at the start: the sender began with one, and the recorder asked for one
		if full[i]-full[i-1] < 60 || full[i]-full[i-1] > 61 {
			t.Errorf("full pictures at %v s", full)
		}
	}
	if len(full) != 7 {
		t.Errorf("full pictures at %v s", full)
	}
}

func TestANewSizeIsANewFile(t *testing.T) {
	g := newStage(t, newSender(Camera))
	g.run(0, 5*second, direct)
	g.sender.width, g.sender.wantFull = 360, true
	g.run(5*second, 10*second, direct)
	g.sender.wantFull = true // the same size again: the file goes on
	g.run(10*second, 15*second, direct)
	if _, pictures := g.end(); pictures != 375 || len(g.heard.ends) != 2 || g.heard.ends[1].Name != "t1-2.mkv" || g.heard.ends[1].Format.Width != 360 || g.heard.ends[1].From != 5005 {
		t.Errorf("%d pictures in %+v", pictures, g.heard.ends)
	}
}

// The media server sends small black pictures when a camera goes off.
func TestTheBlackPicturesOfACameraThatIsOff(t *testing.T) {
	g := newStage(t, newSender(Camera))
	g.run(0, 5*second, direct)
	g.sender.width, g.sender.wantFull = 8, true
	g.run(5*second, 5200*ms, direct)
	g.run(5200*ms, 20*second, nil)
	g.sender.width = 640
	g.run(20*second, 25*second, direct)
	stats, pictures := g.end()
	if len(g.heard.ends) != 1 || pictures < 245 || pictures > 250 || stats.Dropped > 8 {
		t.Errorf("%d pictures in %+v, %+v", pictures, g.heard.ends, stats)
	}
}

func TestAPictureWithoutItsFirstPacketIsNotStored(t *testing.T) {
	g := newStage(t, newSender(Camera))
	first := true
	g.run(0, 5*second, func(taken int64, p Packet) int64 {
		if first {
			first = false
			return -1
		}
		return taken + 5*ms
	})
	if stats, pictures := g.end(); stats.Dropped != 1 || pictures != 124 {
		t.Errorf("%d pictures, %+v", pictures, stats)
	}

	g = newStage(t, newSender(Camera))
	g.run(0, 5*second, direct)
	sequence := g.sender.sequence
	packets := g.sender.take(g.now)[1:]
	for i := range packets { // the media server closed the hole
		packets[i].Sequence = sequence + uint16(i) + 1
		g.track.Push(packets[i], g.now+5*ms)
	}
	g.sender.sequence--
	g.run(5040*ms, 10*second, direct)
	if stats, pictures := g.end(); stats.Lost != 0 || stats.Dropped < 1 || stats.Dropped > 3 || pictures < 246 {
		t.Errorf("%d pictures, %+v", pictures, stats)
	}
}

func TestATrackWithoutAReport(t *testing.T) {
	g := newStage(t, newSender(Camera))
	for g.now = 0; g.now < 20*second; g.now += 40 * ms {
		for _, p := range g.sender.take(g.now) {
			g.track.Push(p, g.now+5*ms)
		}
		if begun := len(g.heard.begins) > 0; begun != (g.now >= 10*second) {
			t.Fatalf("a file began: %v, at %d ms", begun, g.now/ms)
		}
	}
	if _, pictures := g.end(); pictures != 500 {
		t.Errorf("%d pictures", pictures)
	}
}

func TestTheMicrophoneStandsStill(t *testing.T) {
	g := newStage(t, newSender(Microphone))
	g.run(0, 10*second, direct)
	g.sender.timestamp -= 400 * 48 // no sample for 0.4 s, and the count goes on where it was
	g.run(10400*ms, 20*second, direct)
	if stats, sounds := g.end(); stats.ClockChanges != 1 || sounds != 980 {
		t.Errorf("%d sounds, %+v", sounds, stats)
	}
}

// A quiet microphone sends one word and then nothing for a while. The word must not be written before its place is known.
func TestTheMicrophoneStandsStillBeforeOneWord(t *testing.T) {
	g := newStage(t, newSender(Microphone))
	g.run(0, 10*second, direct)
	g.sender.timestamp -= 400 * 48
	g.run(10400*ms, 10500*ms, direct)
	g.run(10500*ms, 11400*ms, nil)
	g.run(11400*ms, 20*second, direct)
	if stats, sounds := g.end(); stats.ClockChanges != 1 || sounds != 935 {
		t.Errorf("%d sounds, %+v", sounds, stats)
	}
}

func TestSoundsThatNeverWereAreNotStored(t *testing.T) {
	g := newStage(t, newSender(Microphone))
	g.run(0, 10*second, direct)
	g.track.Push(Packet{g.sender.sequence + 1, g.sender.stamp(13 * second), true, []byte{1}}, g.now)
	if _, sounds := g.end(); sounds != 500 || g.heard.ends[0].To > 10000 {
		t.Errorf("%d sounds, to %d ms", sounds, g.heard.ends[0].To)
	}
}

func TestAfterTheEndNothingIsStored(t *testing.T) {
	g := newStage(t, newSender(Camera))
	g.run(0, 5*second, direct)
	_, before := g.end()
	folder, _ := os.ReadDir(g.folder)
	g.run(5*second, 10*second, direct)
	if after, _ := os.ReadDir(g.folder); len(after) != len(folder) || len(g.track.early)+len(g.track.units)+len(g.track.parts) != 0 {
		t.Error("something came after the end")
	}
	if g.track.End(g.now); len(g.heard.ends) != 1 || before != 125 {
		t.Errorf("%d files ended, %d pictures", len(g.heard.ends), before)
	}
}

// A sender that sends more than the memory allows loses it, and the recorder goes on.
func TestTheMemoryHasALimit(t *testing.T) {
	g := newStage(t, newSender(Camera))
	g.run(0, 5*second, direct)
	most := 0
	for i := range 20000 { // one packet is missing before these
		g.track.Push(Packet{g.sender.sequence + 2 + uint16(i), g.sender.stamp(g.now), false, make([]byte, 1200)}, g.now)
		most = max(most, g.track.bytes)
	}
	if most > mostWaiting || most < mostWaiting/2 {
		t.Errorf("%d bytes waited", most)
	}
	g.sender.sequence += 2 + 20000
	g.run(5*second, 15*second, direct)
	stats, pictures := g.end()
	if pictures < 125+200 || stats.Lost < 3000 || g.track.bytes < 0 {
		t.Errorf("%d pictures after it, %+v, %d bytes", pictures, stats, g.track.bytes)
	}
}

func TestTheCountOfTheMemoryIsRight(t *testing.T) {
	g := newStage(t, newSender(Camera))
	g.run(0, 60*second, func(taken int64, p Packet) int64 {
		if g.sender.random.IntN(200) == 0 {
			return -1
		}
		return taken + 5*ms + g.sender.random.Int64N(40)*ms
	})
	g.run(60*second, 63*second, nil)
	for range 2 { // one packet is missing before this one, and it comes twice
		g.track.Push(Packet{g.sender.sequence + 2, g.sender.stamp(g.now), false, make([]byte, 1000)}, g.now)
	}
	size := 0
	for _, p := range g.track.early {
		size += len(p.data) + bytesForPacket
	}
	for _, p := range g.track.parts {
		size += len(p)
	}
	for _, u := range g.track.units {
		size += len(u.picture.Data) + bytesForPacket
	}
	if g.track.bytes != size {
		t.Errorf("%d bytes are counted, %d wait", g.track.bytes, size)
	}
}

func TestWhatIsOnTheDiskWhileItRuns(t *testing.T) {
	g := newStage(t, newSender(Microphone))
	if _, _, open := g.track.Saved(); open {
		t.Error("a file is open before the first sound")
	}
	g.run(0, 10*second, direct)
	f, sync, open := g.track.Saved()
	if !open || f.Name != "t1-1.mkv" || f.To < 8500 || f.To > 9300 || f.Bytes == 0 || sync() != nil {
		t.Errorf("after 10 s: %+v", f)
	}
	g.run(10*second, 13*second, nil) // the microphone is off: what is open goes to the disk
	if f, _, _ = g.track.Saved(); f.To != 9985 {
		t.Errorf("3 s after the last sound the file plays to %d", f.To)
	}
	g.end()
	if _, _, open = g.track.Saved(); open {
		t.Error("a file is open after the end")
	}
}

func TestAnErrorOfTheDiskIsTold(t *testing.T) {
	g := newStage(t, newSender(Camera))
	if err := os.WriteFile(filepath.Join(g.folder, "t1-1.mkv"), nil, 0o600); err != nil {
		t.Fatal(err)
	}
	g.run(0, second+500*ms, direct)
	if len(g.heard.errors) == 0 || !errors.Is(g.heard.errors[0], os.ErrExist) || len(g.heard.begins) != 0 {
		t.Errorf("%v", g.heard.errors)
	}
}

func TestWhatCannotBeStored(t *testing.T) {
	for _, o := range []Options{
		{Kind: Camera, MIME: "video/VP9", Rate: 90000},
		{Kind: Camera, MIME: "audio/opus", Rate: 48000},
		{Kind: Microphone, MIME: "audio/red", Rate: 48000},
		{Kind: Microphone, MIME: "video/VP8", Rate: 90000},
		{Kind: Camera, MIME: "video/VP8"},
	} {
		if _, ok := New(o); ok {
			t.Errorf("%+v can be stored", o)
		}
	}
}

// Nothing that a sender sends may stop the recorder.
func TestStrangePacketsDoNoHarm(t *testing.T) {
	random := rand.New(rand.NewPCG(7, 8))
	for _, mime := range []string{"video/VP8", "video/H264", "audio/opus"} {
		s := newSender(Camera)
		if strings.HasPrefix(mime, "audio") {
			s = newSender(Microphone)
		}
		s.mime = mime
		g := newStage(t, s)
		sequence, stamp := uint16(0), uint32(0)
		for i := range int64(30000) {
			sequence += uint16(random.IntN(3))
			stamp += uint32(random.IntN(4000))
			if random.IntN(500) == 0 {
				sequence, stamp = uint16(random.Uint32()), random.Uint32()
			}
			b := make([]byte, random.IntN(30))
			for k := range b {
				b[k] = byte(random.Uint32() >> random.IntN(28))
			}
			g.track.Push(Packet{sequence, stamp, random.IntN(2) == 0, b}, i*10*ms)
			if random.IntN(300) == 0 {
				g.track.Report(random.Uint32(), int64(random.Uint64()>>2), i*10*ms)
			}
		}
		g.track.End(300 * second)
		if len(g.heard.errors) > 0 {
			t.Errorf("%s: %v", mime, g.heard.errors[0])
		}
		for _, f := range g.heard.ends {
			if _, err := matroskatest.Read(filepath.Join(g.folder, f.Name)); err != nil {
				t.Errorf("%s: %s: %v", mime, f.Name, err)
			}
		}
	}
}
