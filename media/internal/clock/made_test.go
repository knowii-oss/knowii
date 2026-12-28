package clock

import (
	"math/rand/v2"
	"os"
	"slices"
	"strconv"
	"strings"
	"testing"
)

const ms = Millisecond

// A step in the count of a sound. Above zero: the count stood still for so long from the moment at on, and no packet was made. Below
// zero: the count jumped ahead, and no time went by.
type step struct{ at, by int64 }

type report struct{ at, count, sent int64 }

// source is a microphone or a camera with a known truth: what it takes at a moment has the count that count gives.
type source struct {
	name    string
	rate    uint32
	every   int64
	base    int64
	ppm     int64 // how much too fast its own clock runs
	wrong   int64 // how much the computer of the person is ahead
	steps   []step
	mutes   [][2]int64 // no packet and no report in these times
	reports []report
	delay   func(at int64) int64
	fix     func(at int64) int64 // more of the count, from stored reports
}

func (s *source) count(at int64) (int64, bool) { return s.at(at, false) }

// at gives the count. A browser that has no new sample goes on counting in its reports (told).
func (s *source) at(at int64, told bool) (int64, bool) {
	age := at
	for _, x := range s.steps {
		switch {
		case at < x.at:
		case x.by > 0 && at < x.at+x.by:
			if !told {
				return 0, false
			}
		default:
			age -= x.by
		}
	}
	if s.fix != nil {
		age = s.fix(at)
	}
	return s.base + (age+age/1e6*s.ppm)/1e3*int64(s.rate)/1e6, true
}

func (s *source) quiet(at int64) bool {
	return slices.ContainsFunc(s.mutes, func(m [2]int64) bool { return at >= m[0] && at < m[1] })
}

// tell makes the reports of a browser: one each 3 seconds, on the clock of its computer.
func (s *source) tell(from, till int64) *source {
	for at := from; at < till; at += 3 * Second {
		if count, _ := s.at(at, true); !s.quiet(at) {
			s.reports = append(s.reports, report{at + 5*ms, count, at + s.wrong})
		}
	}
	return s
}

func microphone(steps ...step) *source {
	return &source{name: "sound", rate: 48000, every: 20 * ms, base: 4_100_000_000, steps: steps}
}

func camera() *source { return &source{name: "camera", rate: 90000, every: 40 * ms, base: 77_000_000} }

type result struct {
	placed int
	wrong  int   // more than 100 ms
	worst  int64 // in ms
	late   int64 // the last moment of a wrong one, in ms
}

// play gives everything to the timelines in the order of its arrival, and holds a sound for 0.8 s as the recorder does.
func play(t *testing.T, till int64, sources ...*source) map[string]result {
	t.Helper()
	type event struct {
		at, taken, count int64
		source           int
		report           *report
	}
	var events []event
	random := rand.New(rand.NewPCG(1, 2))
	for i, s := range sources {
		for at := int64(0); at < till; at += s.every {
			count, ok := s.count(at)
			if !ok || s.quiet(at) {
				continue
			}
			delay := 5*ms + random.Int64N(12*ms)
			if s.delay != nil {
				delay += s.delay(at)
			}
			events = append(events, event{at: at + delay, taken: at, count: count, source: i})
		}
		for k := range s.reports {
			events = append(events, event{at: s.reports[k].at, source: i, report: &s.reports[k]})
		}
	}
	slices.SortStableFunc(events, func(a, b event) int { return int(max(-1, min(1, a.at-b.at))) })

	type held struct {
		came, taken, count, at int64
		placed                 bool
	}
	person := NewPerson()
	lines := make([]*Timeline, len(sources))
	waiting := make([][]held, len(sources))
	last := make([]int64, len(sources))
	results := map[string]result{}
	for i, s := range sources {
		lines[i] = NewTimeline(s.name, s.name == "sound", s.rate, person)
	}
	release := func(i int, now int64, end bool) {
		if len(waiting[i]) == 0 || !lines[i].Known(now, end) {
			return
		}
		for k := range waiting[i] {
			if h := &waiting[i][k]; !h.placed {
				h.at, h.placed = lines[i].Moment(h.count, now), true
			}
		}
		for len(waiting[i]) > 0 && (end || !lines[i].sound || now-waiting[i][0].came > 800*ms) {
			h := waiting[i][0]
			waiting[i] = waiting[i][1:]
			r := results[sources[i].name]
			r.placed++
			by := (h.at - h.taken) / ms
			if by < 0 {
				by = -by
			}
			if r.worst = max(r.worst, by); by > 100 {
				r.wrong++
				r.late = h.taken / ms
			}
			results[sources[i].name] = r
		}
	}
	for _, e := range events {
		i := e.source
		if e.report != nil {
			lines[i].Report(e.report.count, e.report.sent, e.at)
		} else {
			newest := e.count >= last[i]
			for _, shift := range lines[i].Packet(e.count, e.at, newest, false) {
				for k := range waiting[i] {
					if h := &waiting[i][k]; h.placed && h.count >= shift.From {
						h.at += shift.By
					}
				}
			}
			last[i] = max(last[i], e.count)
			waiting[i] = append(waiting[i], held{came: e.at, taken: e.taken, count: e.count})
		}
		release(i, e.at, false)
	}
	for i := range sources {
		release(i, till, true)
	}
	return results
}

// stored reads the reports of a browser that a trial kept. The packets between them are made: the count of each moment is the one
// that the next report tells, and the steps say where it changed.
func stored(t *testing.T, file string, steps map[string][]step, mutes map[string][][2]int64) []*source {
	t.Helper()
	content, err := os.ReadFile("testdata/" + file)
	if err != nil {
		t.Fatal(err)
	}
	sources := map[string]*source{
		"sound":  {name: "sound", rate: 48000, every: 20 * ms},
		"camera": {name: "camera", rate: 90000, every: 40 * ms},
		"screen": {name: "screen", rate: 90000, every: 67 * ms},
	}
	for _, line := range strings.Split(strings.TrimSpace(string(content)), "\n")[2:] {
		f := strings.Split(line, ",")
		var n [3]int64
		for i, text := range []string{f[0], f[2], f[3]} {
			if n[i], err = strconv.ParseInt(text, 10, 64); err != nil {
				t.Fatal(err)
			}
		}
		s := sources[f[1]]
		s.reports = append(s.reports, report{n[0] * ms, n[1], n[2] * 1000})
	}
	var all []*source
	for _, name := range []string{"sound", "camera", "screen"} {
		s := sources[name]
		s.steps, s.mutes = steps[name], mutes[name]
		if len(s.reports) == 0 {
			s.base = 1_000_000_000
			all = append(all, s)
			continue
		}
		relation := func(r report) int64 { return r.sent - int64(float64(r.count)*1e9/float64(s.rate)) }
		for k := 1; k < len(s.reports); k++ { // a small stop between two reports: its place is not known, so it is in the middle
			before, after := s.reports[k-1], s.reports[k]
			by := relation(after) - relation(before)
			for _, x := range s.steps {
				if x.at > before.sent-max(x.by, 0) && x.at+max(x.by, 0) <= after.sent {
					by -= x.by
				}
			}
			if by > 20*ms {
				s.steps = append(s.steps, step{before.sent + Second, by})
			}
		}
		s.fix = func(at int64) int64 {
			k, _ := slices.BinarySearchFunc(s.reports, at, func(r report, at int64) int { return int(max(-1, min(1, r.sent-at))) })
			k = min(k, len(s.reports)-1)
			offset := relation(s.reports[k])
			for _, x := range s.steps { // the report tells the count after the steps that are still to come
				if x.at > at && x.at+max(x.by, 0) <= s.reports[k].sent {
					offset -= x.by
				}
			}
			return at - offset
		}
		all = append(all, s)
	}
	return all
}
