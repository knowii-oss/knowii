package clock

const (
	waitForReport = 10 * Second       // without a report for so long, the arrival decides
	noReport      = 12 * Second       // the reports of a track have stopped
	pauseLasts    = 500 * Millisecond // so long after a hole, the delay says what the hole was
	slipLasts     = 700 * Millisecond // a sound is looked at in windows of this length
	smallestHole  = 100 * Millisecond // between two packets of a sound
	smallestShift = 60 * Millisecond  // below it, a pause was only a slow packet
	usualLasts    = 10 * Second       // the usual delay is the smallest one of this time and the one before
	smallestJump  = 200 * Millisecond // of the count, from one packet to the next, for a second hole. Packets in another order make smaller ones
	early         = 80 * Millisecond  // a sound that comes so much before its time: its count jumped
	smallestSlip  = 80 * Millisecond  // a sound that falls so much behind the pictures of the same person
	besideLasts   = 3 * Second / 2    // so long, a sound is compared with the pictures. The person keeps 2 s of both
	arrivalSlip   = 40 * Millisecond  // the same when nothing but the arrival is known
)

// Shift says that everything from the sample From on belongs By nanoseconds later than it was placed.
type Shift struct{ From, By int64 }

// hole is a stop in the arrival of a sound without one in its count, or a jump of its count without time that went by. Either the
// network stood still, and then everything comes at once, or the microphone did, and then every later sample belongs later.
type hole struct{ from, at, least int64 }

// Timeline places the samples of one track in the recording. It is not safe for two goroutines at once.
type Timeline struct {
	track    string
	sound    bool
	person   *Person
	samples  samples
	reported samples // what the reports say while the arrival leads

	started           bool
	firstRTP, firstAt int64
	lastRTP, lastAt   int64
	arrival           bool // no report came yet: the arrival leads
	reportAt          int64
	reports           int
	usual             [2]int64
	usualAt           int64
	pause, slip       *hole
	apart             int64 // how much later than the pictures the sound came, when a report was right
}

// NewTimeline is the time of one track of a connection. The rate says how many samples a second has.
func NewTimeline(track string, sound bool, rate uint32, person *Person) *Timeline {
	return &Timeline{track: track, sound: sound, person: person, samples: samples{rate: int64(rate)}, reported: samples{rate: int64(rate)}}
}

// Reports tells how many reports came, and Changes how often the count stood still or jumped.
func (t *Timeline) Reports() int { return t.reports }
func (t *Timeline) Changes() int { return t.samples.changes }

// End takes the track out of the clock of its person.
func (t *Timeline) End() { t.person.forget(t.track) }

// Duration is the length of a number of samples.
func (t *Timeline) Duration(count int64) int64 { return t.samples.duration(count) }

// Packet notes a packet that came. A packet without content moves nothing, and one that comes late says nothing about a pause.
// The shifts are for the sounds that are placed already and not written yet.
func (t *Timeline) Packet(rtp, at int64, newest, empty bool) []Shift {
	if !t.started {
		t.started, t.firstRTP, t.firstAt, t.lastRTP, t.lastAt = true, rtp, at, rtp, at
	}
	var shifts []Shift
	if t.samples.known && t.sound && newest && !empty {
		shifts = append(t.watchPause(rtp, at), t.watchSlip(rtp, at)...)
	}
	if newest {
		t.lastRTP = rtp
	}
	t.lastAt = at
	if t.samples.known && !t.arrival && !empty {
		t.person.packet(t.track, t.samples.moment(rtp, at), at)
	}
	return shifts
}

// Tick ends what was looked at for long enough. A quiet microphone sends so little that its next packet can come too late for it.
func (t *Timeline) Tick(at int64) []Shift {
	if t.pause != nil && at-t.pause.at > pauseLasts {
		if shift, moved := t.endPause(at); moved {
			return []Shift{shift}
		}
	}
	return nil
}

// Report takes a report of the sender: the sample rtp belongs to the moment sent on the clock of the person.
func (t *Timeline) Report(rtp, sent, at int64) {
	if !t.started {
		return
	}
	t.reports++
	if t.arrival {
		// The arrival drifts, so two reports that agree are better than it.
		if t.reported.report(rtp, sent) {
			t.person.Report(sent, at)
		}
		if len(t.reported.offsets) < 2 {
			return
		}
		t.reported.changes += t.samples.changes + 1
		t.samples, t.arrival = t.reported, false
		t.usual, t.usualAt, t.pause, t.slip = [2]int64{}, at, nil, nil
	} else {
		changes, apart := t.samples.changes, t.beside(at)
		// The sound comes as much later than the pictures as before: its count is the same, whatever the reports say
		t.samples.proved = apart != nil && near(*apart, t.apart, smallestShift)
		if t.samples.report(rtp, sent) {
			t.person.Report(sent, at)
			if apart != nil && len(t.samples.offsets) >= settled {
				t.apart = *apart
			}
		}
		if t.samples.changes != changes { // what was usual belongs to the relation of before
			t.usual, t.usualAt, t.pause, t.slip = [2]int64{}, at, nil, nil
		}
	}
	t.reportAt = at
}

// beside is how much later than the pictures of the same person the sound came in the last moments. Without pictures it is never
// known: a slower network looks the same.
func (t *Timeline) beside(at int64) *int64 {
	if !t.sound {
		return nil
	}
	if by, known := t.person.apart(t.track, at-besideLasts); known {
		return &by
	}
	return nil
}

// Known tells whether Moment can answer. After a time without a report, or at the end of the track, the arrival of the first packet
// begins the clock. It is the first packet, also when nothing of it is stored: the later ones can be late.
func (t *Timeline) Known(at int64, end bool) bool {
	if t.samples.known {
		return true
	}
	if !t.started || at-t.firstAt < waitForReport && !end {
		return false
	}
	t.arrival, t.usual, t.usualAt = true, [2]int64{}, at
	t.samples.report(t.firstRTP, t.firstAt)
	return true
}

// Moment gives the time of a sample in the recording.
func (t *Timeline) Moment(rtp, at int64) int64 {
	sent := t.samples.moment(rtp, at)
	if t.arrival {
		return sent
	}
	return t.person.ToRecording(sent)
}

func (t *Timeline) usually() int64 { return min(t.usual[0], t.usual[1]) }

// alone is true when the arrival is all that is known about the time. What was usual then stays, or a slow drift would hide in it.
func (t *Timeline) alone(at int64) bool {
	if t.arrival {
		return at-t.usualAt > usualLasts
	}
	return at-t.reportAt > noReport
}

func (t *Timeline) watchPause(rtp, at int64) (shifts []Shift) {
	delay := at - t.Moment(rtp, at)
	found := (at-t.lastAt)-t.samples.duration(rtp-t.lastRTP) > smallestHole
	// It comes earlier than ever: the count jumped. After a stop this is a second hole, not the end of the first one, when the count
	// jumped from one packet to the next. After a stall of the network the packets come at once, each a little earlier
	jumped := t.samples.duration(rtp-t.lastRTP)-(at-t.lastAt) > smallestJump
	if delay < t.usually()-early && (t.pause == nil || jumped) {
		found = true
	}
	switch {
	case t.pause != nil && (found || at-t.pause.at > pauseLasts):
		// A second hole ends the first one: each has a length of its own.
		if shift, moved := t.endPause(at); moved {
			delay -= shift.By
			shifts = append(shifts, shift)
		}
	case t.pause != nil:
		t.pause.least = min(t.pause.least, delay)
	case t.alone(at):
	case !found && at-t.usualAt > usualLasts:
		t.usual, t.usualAt = [2]int64{t.usual[1], delay}, at
	}
	if found {
		t.pause = &hole{rtp, at, delay}
	} else if t.pause == nil && !t.alone(at) {
		t.usual[1] = min(t.usual[1], delay)
	}
	return shifts
}

// endPause moves everything since the hole, when the delay did not go back to the usual one. What the pictures of the same person
// are late since then is the network.
func (t *Timeline) endPause(at int64) (Shift, bool) {
	late, known := t.person.others(t.track, t.pause.at)
	if !known {
		late = t.usually()
	}
	usual := max(late, t.usually())
	if t.pause.least < t.usually() { // it comes too early. The pictures say what the network does now: it can be faster, or slower
		usual = late
	}
	shift := Shift{From: t.pause.from, By: t.pause.least - usual}
	t.pause = nil
	if near(shift.By, 0, smallestShift) {
		return shift, false
	}
	t.samples.shift(shift.By, t.person.toPerson(at))
	return shift, true
}

// watchSlip is for a sound that falls behind little by little. When the pictures of the same person come in time and the sound does
// not, it is not the network. Without any report the arrival leads.
func (t *Timeline) watchSlip(rtp, at int64) []Shift {
	silent := at-t.reportAt > noReport
	if t.pause != nil {
		t.slip = nil
		return nil
	}
	delay := at - t.Moment(rtp, at)
	if t.slip == nil {
		t.slip = &hole{rtp, at, delay}
		return nil
	}
	t.slip.least = min(t.slip.least, delay)
	if at-t.slip.at < slipLasts {
		return nil
	}
	late, known := t.person.others(t.track, t.slip.at)
	if !known {
		late = t.usually()
	}
	shift := Shift{From: t.slip.from, By: t.slip.least - max(late, t.usually())}
	t.slip = nil
	if silent && !near(shift.By, 0, arrivalSlip) || !silent && known && shift.By > smallestSlip {
		t.samples.shift(shift.By, t.person.toPerson(at))
		return []Shift{shift}
	}
	return nil
}
