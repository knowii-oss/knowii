// Package track stores what one microphone, camera or shared screen sends: it puts the packets in order, waits for the ones that are
// late, asks for a full picture after a loss, places everything on the clock of the recording, and writes the files.
//
// It has no clock and no network of its own. Each call says the time, in nanoseconds since the start of the recording, so a test
// can play an hour in a moment.
package track

import (
	"fmt"
	"path/filepath"
	"sync"

	"github.com/knowii-oss/knowii/media/internal/clock"
	"github.com/knowii-oss/knowii/media/internal/codec"
	"github.com/knowii-oss/knowii/media/internal/matroska"
)

const (
	ms = clock.Millisecond

	waitForPacket  = 1500 * ms         // a lost packet can still come so long. Nobody watches live, so it can be long
	fullPicture    = 60 * clock.Second // a full picture at least so often: the film maker can only start at one
	hold           = 800 * ms          // a sound waits so long before it is written, so that a pause of the microphone is known
	askAgain       = 500 * ms
	hiddenHole     = 150 * ms // a jump of the pictures, while packets come late
	lateLasts      = 3 * clock.Second
	stillOpen      = clock.Second // a cluster that gets no new picture for so long goes to the disk
	notYet         = 100 * ms     // at the end, a sound that belongs so much later never was
	smallestSide   = 16           // the media server sends a black point of 8 by 8 when a camera goes off
	mostWaiting    = 4 << 20      // bytes that wait in the memory. A sender that sends more loses them
	bytesForPacket = 100          // what a packet costs beside its content
)

// Kind says where a track comes from. The values are those of the list.
type Kind string

const (
	Microphone  Kind = "microphone"
	Camera      Kind = "camera"
	Screen      Kind = "screen"
	ScreenSound Kind = "screen_sound"
)

// Sound is true for the two kinds without pictures.
func (k Kind) Sound() bool { return k == Microphone || k == ScreenSound }

// Packet is one RTP packet, without the things that nobody here needs.
type Packet struct {
	Sequence  uint16
	Timestamp uint32
	Marker    bool // the last one of a picture
	Payload   []byte
}

// File is what the list says about a file. Times are in milliseconds.
type File struct {
	Name     string
	Format   codec.Format
	From, To int64
	Bytes    int64
}

// Listener hears what happens to the files. The calls come while the track is busy: they must not call it back.
type Listener interface {
	FileBegins(File)
	FileEnds(File)
	Fails(error)
}

// Options say what to store and where.
type Options struct {
	Name       string // of the files: "t3" gives "t3-1.mkv"
	Folder     string
	Kind       Kind
	MIME       string
	Rate       uint32 // samples in a second
	Person     *clock.Person
	Listener   Listener
	AskPicture func() // asks the sender for a full picture
}

// Stats is what the end of a track tells.
type Stats struct {
	Lost         int `json:"lost"`                // packets
	Dropped      int `json:"dropped"`             // pictures that would not decode
	Asked        int `json:"full_pictures_asked"` //
	Reports      int `json:"reports"`
	ClockChanges int `json:"clock_changes"`
}

type waiting struct {
	at     int64
	rtp    int64
	marker bool
	data   []byte
}

// unit is a picture or a packet of sound that waits for the clock.
type unit struct {
	rtp     int64
	picture codec.Picture
	came    int64
	at      int64
	placed  bool
}

// Track stores one track. It is safe for several goroutines.
type Track struct {
	Options
	video codec.Video // nil for a sound

	mu    sync.Mutex
	ended bool
	line  *clock.Timeline
	bytes int // that wait in the memory

	started  bool
	next     int64 // the number of the packet that must come next
	newest   int64
	newestAt int64 // its RTP time
	early    map[int64]waiting
	gapSince int64
	inGap    bool
	lateAt   int64
	wasLate  bool

	parts      [][]byte // of the open picture
	partsRTP   int64
	partsBegin bool // the first packet of the picture is here
	anyPicture bool
	needFull   bool
	number     int // of the last picture
	numbers    int
	asked      bool
	askedAt    int64
	fullAt     int64

	units    []unit
	file     *matroska.Writer
	now      File
	failed   bool // the disk did not take something: nothing more is written
	files    int
	storedAt int64
	stats    Stats
}

// New makes a track. It is false for a codec that the recorder cannot store.
func New(o Options) (*Track, bool) {
	t := &Track{Options: o, early: map[int64]waiting{}, line: clock.NewTimeline(o.Name, o.Kind.Sound(), o.Rate, o.Person)}
	if o.Kind.Sound() {
		return t, codec.IsOpus(o.MIME) && o.Rate > 0
	}
	video, ok := codec.ForVideo(o.MIME)
	t.video, t.needFull = video, true
	return t, ok && o.Rate > 0
}

// Push takes a packet that came at the moment now.
func (t *Track) Push(p Packet, now int64) {
	t.mu.Lock()
	defer t.mu.Unlock()
	if t.ended {
		return
	}
	if !t.started {
		t.started = true
		t.next, t.newest, t.newestAt = int64(p.Sequence), int64(p.Sequence), int64(p.Timestamp)
		if t.video != nil {
			t.ask(now)
		}
	}
	number := clock.Unwrap(t.newest, uint64(p.Sequence), 16)
	rtp := clock.Unwrap(t.newestAt, uint64(p.Timestamp), 32)
	t.shift(t.line.Packet(rtp, now, number >= t.newest, len(p.Payload) == 0))
	if number > t.newest {
		t.newest, t.newestAt = number, rtp
	}
	if number < t.next {
		return
	}
	if number < t.newest {
		t.lateAt, t.wasLate = now, true
	}
	if _, twice := t.early[number]; !twice {
		t.early[number] = waiting{now, rtp, p.Marker, append([]byte(nil), p.Payload...)}
		t.bytes += len(p.Payload) + bytesForPacket
	}
	t.drain(now, false)
	if t.bytes > mostWaiting {
		t.throwAway(now)
	}
	t.release(now, false)
}

// Report takes a report of the sender: the sample rtp belongs to the moment sent on the clock of the person.
func (t *Track) Report(rtp uint32, sent, now int64) {
	t.mu.Lock()
	defer t.mu.Unlock()
	if t.ended || !t.started {
		return
	}
	t.line.Report(clock.Unwrap(t.newestAt, uint64(rtp), 32), sent, now)
	t.release(now, false)
}

// Tick lets the time go on when nothing comes.
func (t *Track) Tick(now int64) {
	t.mu.Lock()
	defer t.mu.Unlock()
	if t.ended {
		return
	}
	t.shift(t.line.Tick(now))
	t.drain(now, false)
	t.release(now, false)
	if t.file != nil && now-t.storedAt > stillOpen {
		if err := t.file.Flush(); err != nil {
			t.fail(err)
		}
	}
}

// End writes what is here and closes the file. Later packets are thrown away.
func (t *Track) End(now int64) Stats {
	t.mu.Lock()
	defer t.mu.Unlock()
	if t.ended {
		return t.stats
	}
	t.drain(now, true)
	if t.video != nil {
		t.finish(now)
	}
	t.release(now, true)
	t.closeFile()
	t.ended = true
	t.line.End()
	t.early, t.parts, t.units = nil, nil, nil
	t.stats.Reports, t.stats.ClockChanges = t.line.Reports(), t.line.Changes()
	return t.stats
}

// Saved gives the open file as it is on the disk now, and the way to be sure that the disk has it. The second one takes time, and the
// packets do not wait for it.
func (t *Track) Saved() (f File, sync func() error, open bool) {
	t.mu.Lock()
	defer t.mu.Unlock()
	if t.file == nil {
		return File{}, nil, false
	}
	f = t.now
	f.To, f.Bytes = t.file.Saved(), t.file.Size()
	return f, t.file.Sync, true
}

func (t *Track) shift(shifts []clock.Shift) {
	for _, s := range shifts {
		for i := range t.units {
			if u := &t.units[i]; u.placed && u.rtp >= s.From {
				u.at += s.By
			}
		}
	}
}

// drain takes the packets in their order. After the time for a lost one, or at the end, it goes on behind the hole.
func (t *Track) drain(now int64, end bool) {
	for len(t.early) > 0 {
		if p, ok := t.early[t.next]; ok {
			delete(t.early, t.next)
			t.bytes -= len(p.data) + bytesForPacket
			t.next++
			t.inGap = false
			t.take(p, now)
			continue
		}
		if !t.inGap {
			t.inGap, t.gapSince = true, now
		}
		if now-t.gapSince < waitForPacket && !end {
			return
		}
		for {
			if _, ok := t.early[t.next]; ok {
				break
			}
			t.next++
			t.stats.Lost++
		}
		t.inGap = false
		if t.video != nil {
			t.loss(now)
		}
	}
}

// loss throws the open picture away. The next one that can be stored is a full one.
func (t *Track) loss(now int64) {
	t.dropParts()
	t.partsBegin, t.needFull = false, true
	t.ask(now)
}

func (t *Track) throwAway(now int64) {
	t.stats.Lost += len(t.early)
	clear(t.early)
	if t.video != nil {
		t.loss(now)
	}
	t.units, t.next, t.inGap, t.bytes = nil, t.newest+1, false, 0
}

func (t *Track) dropParts() {
	for _, part := range t.parts {
		t.bytes -= len(part)
	}
	t.parts = nil
}

func (t *Track) ask(now int64) {
	if t.asked && now-t.askedAt < askAgain {
		return
	}
	t.asked, t.askedAt = true, now
	t.stats.Asked++
	t.AskPicture()
}

func (t *Track) take(p waiting, now int64) {
	if len(p.data) == 0 { // the media server fills with empty packets
		return
	}
	if t.video == nil {
		t.add(unit{rtp: p.rtp, picture: codec.Picture{Data: p.data, Key: true, Format: codec.Format{Codec: codec.Opus}}, came: now})
		return
	}
	if len(t.parts) == 0 || p.rtp != t.partsRTP {
		t.finish(now)
		// The media server can close a hole in the numbers of the packets. What stays is a hole in the time of the pictures while
		// packets come late. The next pictures then need one that is not here.
		hole := t.line.Duration(p.rtp - t.partsRTP)
		if t.anyPicture && hole > hiddenHole && t.wasLate && now-t.lateAt < lateLasts && !t.needFull {
			t.needFull = true
			t.ask(now)
		}
		t.partsRTP, t.partsBegin, t.anyPicture = p.rtp, t.video.Begins(p.data), true
	}
	t.parts = append(t.parts, p.data)
	t.bytes += len(p.data)
	if p.marker {
		t.finish(now)
	}
}

// finish closes the open picture. One that needs another picture that is not here is not stored.
func (t *Track) finish(now int64) {
	if len(t.parts) == 0 {
		return
	}
	picture, ok := t.video.Picture(t.parts)
	ok = ok && t.partsBegin
	t.dropParts()
	if ok && picture.Numbers > 0 {
		if t.numbers == picture.Numbers && (t.number+1)%picture.Numbers != picture.Number {
			t.needFull = true
		}
		t.number, t.numbers = picture.Number, picture.Numbers
	}
	if !ok || t.needFull && !picture.Key {
		t.stats.Dropped++
		t.needFull = true
		t.ask(now)
		return
	}
	if picture.Key && (picture.Format.Width < smallestSide || picture.Format.Height < smallestSide) {
		t.needFull = true
		return
	}
	t.needFull = false
	if picture.Key {
		t.fullAt = now
	} else if now-t.fullAt > fullPicture {
		t.ask(now)
	}
	t.add(unit{rtp: t.partsRTP, picture: picture, came: now})
}

func (t *Track) add(u unit) {
	t.units = append(t.units, u)
	t.bytes += len(u.picture.Data) + bytesForPacket
}

// release writes what waited, as soon as the clock of the track is known.
func (t *Track) release(now int64, end bool) {
	if len(t.units) == 0 || !t.line.Known(now, end) {
		return
	}
	for i := range t.units {
		if u := &t.units[i]; !u.placed {
			u.at, u.placed = t.line.Moment(u.rtp, now), true
		}
	}
	done := 0
	for _, u := range t.units {
		if !end && t.video == nil && now-u.came <= hold {
			break
		}
		done++
		t.bytes -= len(u.picture.Data) + bytesForPacket
		if !end || u.at < now+notYet {
			t.store(u.at/ms, u.picture, now)
		}
	}
	t.units = append(t.units[:0], t.units[done:]...)
}

func (t *Track) store(at int64, p codec.Picture, now int64) {
	if t.failed {
		return
	}
	if at < 0 {
		if t.video == nil {
			return
		}
		at = 0 // the others need this picture
	}
	if p.Key && (t.file == nil || !p.Format.Same(t.now.Format)) {
		t.closeFile()
		t.files++
		t.now = File{Name: fmt.Sprintf("%s-%d.mkv", t.Name, t.files), Format: p.Format, From: at}
		file, err := matroska.Create(filepath.Join(t.Folder, t.now.Name), p.Format)
		if err != nil {
			t.fail(err)
			return
		}
		t.file = file
		t.Listener.FileBegins(t.now)
	}
	if t.file == nil {
		return
	}
	t.storedAt = now
	if err := t.file.Add(at, p.Key, p.Data); err != nil {
		t.fail(err)
	}
}

func (t *Track) fail(err error) {
	t.failed = true
	t.Listener.Fails(err)
}

func (t *Track) closeFile() {
	if t.file == nil {
		return
	}
	if err := t.file.Close(); err != nil && !t.failed {
		t.fail(err)
	}
	t.now.To, t.now.Bytes = t.file.Saved(), t.file.Size()
	t.file = nil
	t.Listener.FileEnds(t.now)
}
