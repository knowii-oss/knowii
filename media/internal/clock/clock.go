// Package clock places what a person sent at the moment it belongs to in the recording.
//
// It takes numbers and gives numbers: it knows no network, no file and no library. Every time is in nanoseconds.
//
// Three clocks take part. A track counts in samples. The computer of the person has a clock of its own, which can be wrong by
// minutes. The recorder has the clock of the recording. A report of the sender says which sample belongs to which moment on the
// clock of the person (Samples), and the arrival of the reports says how that clock lies beside ours (Person). All tracks of one
// connection share one Person, so a wrong guess of the delay moves picture and sound together, and nobody hears it.
//
// A report comes only each few seconds, and a microphone can stop and go on between two of them. Timeline sees that from the
// arrival of the packets.
package clock

import (
	"slices"
	"sync"
)

const (
	Millisecond int64 = 1e6
	Second      int64 = 1e9

	tenth = Second / 10
)

// Unwrap gives the long number of a counter that begins again after some bits. It takes the one that is nearest to the last.
func Unwrap(last int64, value uint64, bits uint) int64 {
	size := int64(1) << bits
	distance := (int64(value) - last) & (size - 1)
	if distance >= size/2 {
		distance -= size
	}
	return last + distance
}

// slew moves a value slowly to its target, and at once when the distance is larger than jump.
func slew(value, target, elapsed, perSecond, jump int64) int64 {
	distance := target - value
	if distance > jump || distance < -jump {
		return target
	}
	limit := max(elapsed, 0) * perSecond / Second
	return value + max(-limit, min(limit, distance))
}

func near(a, b, within int64) bool { return a-b < within && b-a < within }

// smallest is the smallest delay of a part of the time: a second for the reports, a tenth of a second for the packets.
type smallest struct{ part, delay int64 }

// note keeps the smallest delay of the part, and drops the parts that are older than kept.
func note(all []smallest, part, delay, kept int64) []smallest {
	if n := len(all); n > 0 && all[n-1].part == part {
		all[n-1].delay = min(all[n-1].delay, delay)
	} else {
		all = append(all, smallest{part, delay})
	}
	return slices.DeleteFunc(all, func(s smallest) bool { return s.part <= part-kept })
}

// Person brings the clock of one connection of a person to the clock of the recording. Only reports move it. A packet never does:
// the count of a sound can jump, and it would take the pictures of the person with it.
type Person struct {
	mu      sync.Mutex
	reports []smallest // of the last 60 seconds
	delay   int64
	movedAt int64
	known   bool
	packets map[string][]smallest // of each track, in the last 2 seconds
	sounds  map[string]bool       // the tracks that are no pictures
}

// NewPerson is the clock of a new connection.
func NewPerson() *Person { return &Person{packets: map[string][]smallest{}, sounds: map[string]bool{}} }

// Report notes that a report of the moment sent, on the clock of the person, came at the moment at.
func (p *Person) Report(sent, at int64) {
	p.mu.Lock()
	defer p.mu.Unlock()

	p.reports = note(p.reports, at/Second, at-sent, 60)
	best := p.reports[0].delay
	for _, r := range p.reports {
		best = min(best, r.delay)
	}
	if p.known {
		p.delay = slew(p.delay, best, at-p.movedAt, 2*Millisecond, 5*Second)
	} else {
		p.delay, p.known = best, true
	}
	p.movedAt = at
}

// ToRecording gives the moment of the recording for a moment on the clock of the person.
func (p *Person) ToRecording(sent int64) int64 {
	p.mu.Lock()
	defer p.mu.Unlock()
	return sent + p.delay
}

// toPerson gives the moment on the clock of the person for a moment of the recording.
func (p *Person) toPerson(at int64) int64 {
	p.mu.Lock()
	defer p.mu.Unlock()
	return at - p.delay
}

// packet notes how late a packet of a track came.
func (p *Person) packet(track string, sent, at int64) {
	p.mu.Lock()
	defer p.mu.Unlock()
	p.packets[track] = note(p.packets[track], at/tenth, at-sent, 2*Second/tenth)
}

// others tells how much later than usual the other tracks of the person came since a moment. A slow network slows all of them down.
func (p *Person) others(track string, since int64) (late int64, known bool) {
	p.mu.Lock()
	defer p.mu.Unlock()
	for id, parts := range p.packets {
		for _, s := range parts {
			if id == track || s.part < since/tenth {
				continue
			}
			if l := s.delay - p.delay; !known || l < late {
				late, known = l, true
			}
		}
	}
	return late, known
}

// apart tells how much later than the pictures of the person a sound came since a moment. Pictures can always be later than the sound,
// because their encoder takes longer. Another sound says nothing: both can stand still at once.
func (p *Person) apart(sound string, since int64) (by int64, known bool) {
	p.mu.Lock()
	defer p.mu.Unlock()
	p.sounds[sound] = true
	var least [2]*int64 // of the sound, and of the pictures
	for id, parts := range p.packets {
		which := 1
		if id == sound {
			which = 0
		} else if p.sounds[id] {
			continue
		}
		for _, s := range parts {
			if s.part > since/tenth && (least[which] == nil || s.delay < *least[which]) {
				least[which] = &s.delay
			}
		}
	}
	if least[0] == nil || least[1] == nil {
		return 0, false
	}
	return *least[0] - *least[1], true
}

func (p *Person) forget(track string) {
	p.mu.Lock()
	defer p.mu.Unlock()
	delete(p.packets, track)
	delete(p.sounds, track)
}

// samples brings the count of a track to the clock of the person.
type samples struct {
	rate    int64
	offsets []int64 // the clock of the person minus the count, one for each of the last reports
	odd     *int64  // a report that does not fit the ones before
	target  int64
	value   int64
	movedAt int64
	known   bool
	changes int  // how often the relation became another one
	proved  bool // the packets fit the relation, so the next reports that say another one are wrong
	strange int  // how many reports in a row did not fit, and agree with each other

	guessed    bool  // the relation comes from a shift, and no report has told it yet
	before     int64 // the relation before that shift
	beforeTill int64 // on the clock of the person: a report that was sent until then can still tell the relation of before
}

const (
	reportsKept  = 9
	settled      = 4 // so many reports that agree are a relation to compare with. Wrong ones come two or three in a row
	mostRefused  = 4 // so many strange reports that agree, and the packets are no proof any more: the pictures can have become late
	sameRelation = 30 * Millisecond
	newRelation  = 60 * Millisecond
)

func (s *samples) duration(count int64) int64 { return int64(float64(count) * 1e9 / float64(s.rate)) }

// report takes one report: the sample count belongs to the moment sent. One strange report is noise, and the answer is false. Two
// that agree are a new relation, for example after a pause. Against the packets it takes more of them: Chromium can send wrong ones
// after two pauses.
func (s *samples) report(count, sent int64) bool {
	offset := sent - s.duration(count)
	if sent < s.beforeTill && near(offset, s.before, sameRelation) {
		return true
	}
	if s.guessed && near(offset, s.target, newRelation) {
		s.offsets, s.guessed = nil, false
	}
	switch {
	case len(s.offsets) == 0 || near(offset, s.target, newRelation+1):
		s.odd = nil
	case s.odd != nil && near(offset, *s.odd, sameRelation) && (!s.proved || s.strange >= mostRefused):
		s.offsets, s.odd, s.strange = []int64{*s.odd}, nil, 0
		s.changes++
	default:
		if s.odd == nil || !near(offset, *s.odd, sameRelation) {
			s.strange = 0
		}
		s.odd = &offset
		s.strange++
		return false
	}
	s.offsets = append(s.offsets, offset)
	if len(s.offsets) > reportsKept {
		s.offsets = s.offsets[1:]
	}
	sorted := slices.Sorted(slices.Values(s.offsets))
	s.target = sorted[len(sorted)/2]
	if !s.known {
		s.value, s.known = s.target, true
	}
	return true
}

// shift moves everything from now on, because the count stood still or jumped. The next report tells it seconds later.
// The moment sent is the one of the shift, on the clock of the person.
func (s *samples) shift(by, sent int64) {
	if !s.guessed {
		s.before = s.target
	}
	s.beforeTill, s.guessed = sent+Second, true
	s.target += by
	s.value += by
	s.offsets, s.odd = []int64{s.target}, nil
	s.changes++
}

// moment gives the moment of a sample on the clock of the person. It corrects slowly, so a sound gets no hole.
func (s *samples) moment(count, at int64) int64 {
	s.value = slew(s.value, s.target, at-s.movedAt, 5*Millisecond, 50*Millisecond)
	s.movedAt = at
	return s.duration(count) + s.value
}
