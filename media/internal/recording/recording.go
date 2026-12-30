// Package recording is one recording of a live room: who is stored, what the list says, and when it ends.
//
// The rule that comes first: a person is stored only while the last list of our server has that connection. Nothing turns this off,
// and nobody else has a file, a line in the list or a packet in the memory.
package recording

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"sync"
	"sync/atomic"
	"time"

	"github.com/knowii-oss/knowii/media/internal/clock"
	"github.com/knowii-oss/knowii/media/internal/track"
)

const (
	tickEvery    = 100 * time.Millisecond
	saveEvery    = 5 * time.Second  // what is stored goes to the disk, and the free space is looked at
	waitForStore = time.Minute      // a recorder that is in the room and is not told to store leaves
	waitForAsk   = 10 * time.Minute // so long without a question of the application. An update of it takes less
	waitForRoom  = 30 * time.Second // so long without the media server
	waitForDisk  = 5 * time.Second  // at the end. Docker ends the program 15 seconds after it asked
)

// ErrEnded says that a recording does not begin again.
var ErrEnded = errors.New("ended")

// Phase is where a recording is.
type Phase string

const (
	Ready     Phase = "ready" // in the room, and nothing is stored
	Running   Phase = "recording"
	stopping  Phase = "stopping"
	Stopped   Phase = "stopped"
	notInRoom Phase = ""
)

// State is what the application sees. It has no name of a person.
type State struct {
	State     Phase `json:"state"`
	Why       Why   `json:"why,omitempty"`
	At        int64 `json:"at_ms"`
	Bytes     int64 `json:"bytes"`
	FreeBytes int64 `json:"free_bytes"`
	People    int   `json:"people"` // who are stored now
	Away      bool  `json:"away"`   // the media server: nobody is stored until it is back
	LeftOut   bool  `json:"left_out"`
}

// Options say what a recording needs.
type Options struct {
	ID      string
	Folder  string // that is not there yet
	MinFree int64  // bytes
	Longest time.Duration
	Free    func() (int64, error)   // the free space of the disk, in bytes
	Log     func(act, cause string) // never gets a name, a room or a token
}

// Recording is one recording. It is safe for several goroutines.
type Recording struct {
	Options

	choosing sync.Mutex // one look at the people at a time. It comes before the lock of a source, and nobody takes it for a packet
	bytes    atomic.Int64
	tracks   atomic.Int64
	failOnce sync.Once
	done     chan struct{} // closed when everything is written

	mu       sync.Mutex // for the fields below. Nobody calls anything while it is held
	phase    Phase
	why      Why
	room     Room
	allowed  Allowed // who may be stored. Empty at the start
	start    time.Time
	list     *list
	sources  map[*source]struct{}
	clocks   map[string]*clock.Person // for each session
	speakers []string                 // the sessions that speak
	told     []string                 // the people whom the last line of the list names
	ended    []string                 // files that are closed, and that the disk does not have for sure yet
	leftOut  bool
	refused  map[string]bool
	askedAt  time.Time
	lostAt   time.Time
	free     int64
	length   int64 // at the end, in ms
}

// New makes the folder of a recording. It gives an error when the folder is there: no recording is ever written over.
func New(o Options) (*Recording, error) {
	if err := os.Mkdir(o.Folder, 0o750); err != nil {
		return nil, err
	}
	r := &Recording{
		Options: o, done: make(chan struct{}), sources: map[*source]struct{}{}, clocks: map[string]*clock.Person{},
		refused: map[string]bool{}, askedAt: time.Now(),
	}
	r.free, _ = o.Free()
	return r, nil
}

// Enter goes into the room. Nothing is stored before Store. When it cannot enter, nothing stays of the recording.
func (r *Recording) Enter(ctx context.Context, connect Connect, token string) error {
	room, err := connect(ctx, token, r)
	r.mu.Lock()
	ended := r.phase != notInRoom // the room can end while the recorder comes in
	if err == nil && !ended {
		r.room, r.phase, r.askedAt = room, Ready, time.Now()
	}
	r.mu.Unlock()
	if err == nil && ended {
		room.Leave()
		err = ErrUnreachable
	}
	if err != nil {
		os.Remove(r.Folder)
		return err
	}
	r.Log("start", "")
	go r.beat()
	return nil
}

// Store begins to store, when the recorder has the list with this number or a newer one. Now is the start of the recording. The second
// call does nothing.
func (r *Recording) Store(number int64) error {
	r.mu.Lock()
	switch r.phase {
	case Running:
		r.askedAt = time.Now()
		r.mu.Unlock()
		return nil
	case Ready:
	default:
		r.mu.Unlock()
		return ErrEnded
	}
	if r.allowed.Number < number {
		r.mu.Unlock()
		return ErrOld
	}
	start := time.Now()
	list, err := newList(r.Folder, r.ID, start, func(error) { r.writeFailed() })
	if err != nil {
		r.mu.Unlock()
		r.Stop(WriteError)
		return ErrEnded
	}
	r.list, r.start, r.askedAt, r.phase = list, start, start, Running
	r.mu.Unlock()
	r.Log("store", "")
	go r.save()
	r.Changed()
	return nil
}

// State says how the recording is. It counts as a question of the application.
func (r *Recording) State() State {
	people := map[string]bool{}
	bytes := r.bytes.Load()
	for _, s := range r.all() {
		if s.stored() {
			people[s.person.ID] = true
		}
		if f, _, open := s.saved(); open {
			bytes += f.Bytes
		}
	}
	r.mu.Lock()
	defer r.mu.Unlock()
	r.askedAt = time.Now()
	s := State{State: r.phase, Why: r.why, Bytes: bytes, FreeBytes: r.free, People: len(people), LeftOut: r.leftOut, At: r.length}
	s.Away = !r.lostAt.IsZero() && (r.phase == Ready || r.phase == Running)
	switch s.State {
	case Running:
		s.At = time.Since(r.start).Milliseconds()
	case stopping, notInRoom:
		s.State = Stopped
	}
	return s
}

// Stop ends the recording and waits until every file is closed. Only the first reason counts.
func (r *Recording) Stop(why Why) State {
	r.mu.Lock()
	if r.phase == stopping || r.phase == Stopped {
		r.mu.Unlock()
		<-r.done
		return r.State()
	}
	before, room := r.phase, r.room
	r.phase, r.why = stopping, why
	r.mu.Unlock()

	r.Changed() // nobody may be stored now, so every track ends
	r.mu.Lock()
	if before == Running {
		r.length = time.Since(r.start).Milliseconds()
	}
	lost, length := r.lostAt, r.length
	r.mu.Unlock()
	if room != nil {
		room.Leave()
	}
	if before == Running {
		if !lost.IsZero() {
			r.list.add(gapLine{"gap", max(0, lost.Sub(r.start).Milliseconds()), length})
		}
		r.list.add(stopLine{"stop", length, why})
		r.lastSync()
	} else {
		os.Remove(r.Folder) // nothing is in it
	}
	r.mu.Lock()
	// Its last state is kept for a long time, and the room behind it is large
	r.phase, r.room, r.clocks = Stopped, nil, map[string]*clock.Person{}
	r.mu.Unlock()
	r.Log("stop", string(why))
	close(r.done)
	return r.State()
}

// Done is closed when the recording has ended and everything is written.
func (r *Recording) Done() <-chan struct{} { return r.done }

// Changed looks again at everybody in the room: who may be stored, and what is on or off.
func (r *Recording) Changed() {
	r.choosing.Lock()
	defer r.choosing.Unlock()
	r.mu.Lock()
	// Without the media server nobody knows who is in the room, and the packets can still come.
	running, lost, room, leftOut, allowed := r.phase == Running, !r.lostAt.IsZero(), r.room, r.leftOut, r.allowed
	r.mu.Unlock()

	people := map[string]Person{}
	if running && !lost {
		for _, p := range room.People() {
			people[p.Session] = p
		}
	}
	offer := func(s *source) (o Offer, may bool) {
		person := people[s.media.Session]
		if i := slices.IndexFunc(person.Offers, func(o Offer) bool { return o.ID == s.media.Offer }); i >= 0 {
			o = person.Offers[i]
			may = allowed.may(person, o)
		}
		return o, may
	}
	sources := r.all()
	for _, s := range sources { // first, so that the list counts before anything else happens
		if _, may := offer(s); !may {
			s.forbid()
		}
	}
	for _, s := range sources {
		o, may := offer(s)
		s.choose(may, o.Muted, allowed.Number)
	}
	for _, p := range people {
		for _, o := range p.Offers {
			may := allowed.may(p, o)
			room.Want(p.Session, o.ID, may)
			if !may && o.Kind == track.Microphone && !o.Muted && !leftOut {
				leftOut = true
				r.mu.Lock()
				r.leftOut = true
				r.mu.Unlock()
				r.list.add(leftOutLine{"left_out", r.nowMs()})
			}
		}
	}
	if lost { // the same people come back, and their clocks stay
		return
	}
	r.mu.Lock()
	for session := range r.clocks {
		if _, here := people[session]; !here {
			delete(r.clocks, session)
		}
	}
	r.mu.Unlock()
}

// Begin takes the packets of an offer.
func (r *Recording) Begin(m Media) Sink {
	r.mu.Lock()
	running, room := r.phase == Running, r.room
	r.mu.Unlock()
	s := &source{recording: r, media: m, closed: true}
	if !running {
		return s
	}
	people := room.People()
	i := slices.IndexFunc(people, func(p Person) bool { return p.Session == m.Session })
	if i < 0 {
		return s
	}
	s.person = people[i]
	o := slices.IndexFunc(s.person.Offers, func(o Offer) bool { return o.ID == m.Offer })
	if o < 0 {
		return s
	}
	s.kind, s.closed = s.person.Offers[o].Kind, false

	r.mu.Lock()
	open, may := 0, r.allowed.may(s.person, s.person.Offers[o])
	for other := range r.sources {
		if other.person.ID == s.person.ID && other.kind == s.kind {
			open++
		}
	}
	if open < tracksOfOneKind {
		if s.clock = r.clocks[m.Session]; s.clock == nil {
			s.clock = clock.NewPerson()
			r.clocks[m.Session] = s.clock
		}
		r.sources[s] = struct{}{}
	}
	r.mu.Unlock()
	if open >= tracksOfOneKind {
		s.closed = true
		if may {
			r.refuse(s.person.ID, s.kind, "too_many")
		}
		return s
	}
	r.Changed() // it reads the list as it is now
	return s
}

// Speaking keeps who speaks. The next beat puts it in the list.
func (r *Recording) Speaking(sessions []string) {
	r.mu.Lock()
	defer r.mu.Unlock()
	r.speakers = slices.Clone(sessions)
}

// Lost says that the media server does not answer. Nobody is stored until the people are known again.
func (r *Recording) Lost() {
	r.mu.Lock()
	if r.lostAt.IsZero() {
		r.lostAt = time.Now()
	}
	r.mu.Unlock()
	r.Changed()
}

// Back says that they are.
func (r *Recording) Back() {
	r.mu.Lock()
	lost, running := r.lostAt, r.phase == Running
	r.lostAt = time.Time{}
	r.mu.Unlock()
	if running && !lost.IsZero() {
		r.list.add(gapLine{"gap", max(0, lost.Sub(r.start).Milliseconds()), r.nowMs()})
	}
	r.Changed()
}

// Ended says that the recorder is out of the room.
func (r *Recording) Ended(why Why) {
	r.mu.Lock()
	if r.phase == notInRoom {
		r.phase, r.why = Stopped, why
		close(r.done)
	}
	r.mu.Unlock()
	go r.Stop(why)
}

// beat lets the time go on for the tracks, and ends a recording that nobody needs.
func (r *Recording) beat() {
	every := time.NewTicker(tickEvery)
	defer every.Stop()
	for {
		select {
		case <-r.done:
			return
		case <-every.C:
		}
		for _, s := range r.all() {
			s.tick()
		}
		r.tellSpeaking()
		if why := r.over(); why != "" {
			r.Stop(why)
			return
		}
	}
}

func (r *Recording) over() Why {
	r.mu.Lock()
	defer r.mu.Unlock()
	switch now := time.Now(); {
	case r.phase == Ready && now.Sub(r.askedAt) > waitForStore, now.Sub(r.askedAt) > waitForAsk:
		return NotAsked
	case !r.lostAt.IsZero() && now.Sub(r.lostAt) > waitForRoom:
		return Connection
	case r.phase == Running && now.Sub(r.start) >= r.Longest:
		return TooLong
	}
	return ""
}

func (r *Recording) tellSpeaking() {
	stored := map[string]string{}
	for _, s := range r.all() {
		if s.kind == track.Microphone && s.stored() {
			stored[s.media.Session] = s.person.ID
		}
	}
	r.mu.Lock()
	people := []string{}
	for _, session := range r.speakers {
		if id, ok := stored[session]; ok && !slices.Contains(people, id) {
			people = append(people, id)
		}
	}
	changed := r.phase == Running && !slices.Equal(people, r.told)
	r.told = people
	r.mu.Unlock()
	if changed {
		r.list.add(speakingLine{"speaking", r.nowMs(), people})
	}
}

// save brings what is stored to the disk, says in the list what is safe, and looks at the free space. It is not in the way of a packet.
func (r *Recording) save() {
	every := time.NewTicker(saveEvery)
	defer every.Stop()
	for {
		select {
		case <-r.done:
			return
		case <-every.C:
		}
		if why := r.saveOnce(); why != "" {
			r.Stop(why)
			return
		}
	}
}

func (r *Recording) saveOnce() Why {
	line := storedLine{"stored", r.nowMs(), []storedFile{}}
	if r.syncEnded() != nil {
		return WriteError
	}
	for _, s := range r.all() {
		f, sync, open := s.saved()
		if !open {
			continue
		}
		if err := sync(); errors.Is(err, os.ErrClosed) {
			continue // it ended a moment ago, and its own line says it
		} else if err != nil {
			return WriteError
		}
		line.Files = append(line.Files, storedFile{f.Name, f.To, f.Bytes})
	}
	slices.SortFunc(line.Files, func(a, b storedFile) int {
		if a.File < b.File {
			return -1
		}
		return 1
	})
	r.list.add(line)
	if err := r.list.sync(); err != nil && !errors.Is(err, os.ErrClosed) {
		return WriteError
	}
	free, err := r.Free()
	if err != nil {
		return WriteError
	}
	r.mu.Lock()
	r.free = free
	r.mu.Unlock()
	if free < r.MinFree {
		return DiskFull
	}
	return ""
}

func (r *Recording) closed(f track.File) {
	r.bytes.Add(f.Bytes)
	r.mu.Lock()
	defer r.mu.Unlock()
	r.ended = append(r.ended, f.Name)
}

// syncEnded waits until the disk has the files that are closed, all at the same time.
func (r *Recording) syncEnded() error {
	r.mu.Lock()
	names := r.ended
	r.ended = nil
	r.mu.Unlock()
	failed := make(chan error, len(names))
	for _, name := range names {
		go func() {
			file, err := os.Open(filepath.Join(r.Folder, name))
			if err == nil {
				err = errors.Join(file.Sync(), file.Close())
			}
			failed <- err
		}()
	}
	var err error
	for range names {
		err = errors.Join(err, <-failed)
	}
	return err
}

// lastSync does the same at the end. A slow disk does not hold the end back for ever: the files are written, and only a server that
// loses its power now can lose something.
func (r *Recording) lastSync() {
	synced := make(chan error, 1)
	go func() { synced <- errors.Join(r.syncEnded(), r.list.close()) }()
	select {
	case err := <-synced:
		if err != nil {
			r.Log("write", "failed")
		}
	case <-time.After(waitForDisk):
		r.Log("write", "slow")
	}
}

func (r *Recording) writeFailed() {
	r.failOnce.Do(func() {
		r.Log("write", "failed")
		go r.Stop(WriteError)
	})
}

func (r *Recording) refuse(person string, kind track.Kind, cause string) {
	key := person + "/" + string(kind) + "/" + cause
	r.mu.Lock()
	before := r.refused[key]
	r.refused[key] = true
	r.mu.Unlock()
	if !before {
		r.list.add(refusedLine{"refused", person, kind, cause, r.nowMs()})
	}
}

func (r *Recording) all() []*source {
	r.mu.Lock()
	defer r.mu.Unlock()
	all := make([]*source, 0, len(r.sources))
	for s := range r.sources {
		all = append(all, s)
	}
	return all
}

func (r *Recording) forget(s *source) {
	r.mu.Lock()
	defer r.mu.Unlock()
	delete(r.sources, s)
}

func (r *Recording) trackName() string { return "t" + strconv.FormatInt(r.tracks.Add(1), 10) }
func (r *Recording) now() int64        { return int64(time.Since(r.start)) }
func (r *Recording) nowMs() int64      { return time.Since(r.start).Milliseconds() }
