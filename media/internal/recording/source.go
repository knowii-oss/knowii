package recording

import (
	"sync"

	"github.com/knowii-oss/knowii/media/internal/clock"
	"github.com/knowii-oss/knowii/media/internal/track"
)

const tracksOfOneKind = 2 // open ones for each person: an old one and the one after it

// source is one offer whose packets come. It stores nothing until the list has it, and nothing more from the moment when
// a list comes without it.
type source struct {
	recording *Recording
	media     Media
	person    Person
	kind      track.Kind
	clock     *clock.Person

	mu      sync.Mutex
	allowed bool
	number  int64 // of the list that allows it
	closed  bool  // the room took it away, or it is broken
	muted   bool
	track   *track.Track
	name    string
	listed  bool // the list knows the track
}

// Push stores a packet, or throws it away.
func (s *source) Push(p track.Packet) {
	s.guarded(func(now int64) {
		if s.track == nil && !s.begin() {
			return
		}
		s.track.Push(p, now)
	})
}

// Report gives a report of the sender to the track.
func (s *source) Report(rtp uint32, sent int64) {
	s.guarded(func(now int64) {
		if s.track != nil {
			s.track.Report(rtp, sent, now)
		}
	})
}

func (s *source) tick() {
	s.guarded(func(now int64) {
		if s.track != nil {
			s.track.Tick(now)
		}
	})
}

// End says that the room has no more packets of this offer.
func (s *source) End() {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.close()
	s.recording.forget(s)
}

// guarded does something for a source that may store. A track that breaks ends here: the others go on.
func (s *source) guarded(do func(now int64)) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if !s.allowed || s.closed {
		return
	}
	defer func() {
		if recover() != nil {
			s.recording.Log("track", "broken")
			s.close()
		}
	}()
	do(s.recording.now())
}

// forbid throws away every packet from now on. It is quick: closing the files comes after it, for everybody who is not in the list.
func (s *source) forbid() {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.allowed = false
}

// choose says whether the source is stored from now on, by the list with this number, and whether the microphone or the camera
// is off.
func (s *source) choose(allowed, muted bool, number int64) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if !allowed {
		s.endTrack()
	}
	s.allowed, s.number = allowed, number
	if s.muted != muted {
		s.muted = muted
		if s.listed {
			s.tellSwitch()
		}
	}
}

func (s *source) tellSwitch() {
	line := switchLine{"on", s.name, s.recording.nowMs()}
	if s.muted {
		line.Type = "off"
	}
	s.recording.list.add(line)
}

// begin makes the track with the first packet, also when a person is in the list again and the packets never stopped.
func (s *source) begin() bool {
	s.name = s.recording.trackName()
	t, ok := track.New(track.Options{
		Name: s.name, Folder: s.recording.Folder, Kind: s.kind, MIME: s.media.MIME, Rate: s.media.Rate,
		Person: s.clock, Listener: s, AskPicture: s.media.AskPicture,
	})
	if !ok {
		s.recording.refuse(s.person.ID, s.kind, "codec")
		s.closed = true
		return false
	}
	s.track, s.listed = t, false
	return true
}

func (s *source) close() {
	s.closed = true
	s.endTrack()
}

func (s *source) endTrack() {
	if s.track == nil {
		return
	}
	defer func() {
		if recover() != nil {
			s.recording.Log("track", "broken")
		}
		s.track, s.listed = nil, false
	}()
	stats := s.track.End(s.recording.now())
	if s.listed {
		s.recording.list.add(trackEndLine{"track_end", s.name, s.recording.nowMs(), stats})
	}
}

// saved gives the open file, for the line that says what is safe.
func (s *source) saved() (track.File, func() error, bool) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.track == nil {
		return track.File{}, nil, false
	}
	return s.track.Saved()
}

// stored tells whether something of this source goes to a file now.
func (s *source) stored() bool {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.listed
}

// FileBegins, FileEnds and Fails hear the track. It is busy then, and so is this source.
func (s *source) FileBegins(f track.File) {
	if !s.listed {
		s.listed = true
		s.recording.list.add(trackLine{"track", s.name, s.person.ID, s.kind, f.From, s.number})
		if s.muted {
			s.tellSwitch()
		}
	}
	s.recording.list.add(fileLine{"file", f.Name, s.name, f.Format.Codec, f.Format.Width, f.Format.Height, f.From})
}

func (s *source) FileEnds(f track.File) {
	s.recording.closed(f)
	s.recording.list.add(fileEndLine{"file_end", f.Name, f.From, f.To, f.Bytes})
}

func (s *source) Fails(error) { s.recording.writeFailed() }
