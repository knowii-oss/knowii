package clock

import (
	"maps"
	"testing"
)

// within says how many sounds or pictures may be more than 100 ms away from the truth.
type within map[string]int

func check(t *testing.T, got map[string]result, want within) {
	t.Helper()
	for name, wrong := range want {
		if r := got[name]; r.placed < 100 || r.wrong > wrong {
			t.Errorf("%s: %+v, and at most %d may be wrong", name, r, wrong)
		} else {
			t.Logf("%s: %+v", name, r)
		}
	}
}

// The reports of real browsers, from the two hours of the trial in which a rule of the clock was wrong.
func TestStoredReports(t *testing.T) {
	right := within{"sound": 0, "camera": 0, "screen": 0}
	t.Run("the count jumps 5.5 s ahead at a mute", func(t *testing.T) {
		check(t, play(t, 240*Second, stored(t, "reports-count-jumps.csv",
			map[string][]step{"sound": {{122826 * ms, -5509 * ms}, {197000 * ms, 640 * ms}}},
			map[string][][2]int64{"sound": {{123500 * ms, 137847 * ms}}})...), right)
	})
	t.Run("the count stands still again and again", func(t *testing.T) {
		check(t, play(t, 266*Second, stored(t, "reports-count-stops.csv",
			map[string][]step{"sound": {{24600 * ms, 640 * ms}, {25900 * ms, 680 * ms}, {106000 * ms, 356 * ms}, {251500 * ms, 993 * ms}}},
			nil)...), right)
	})
	t.Run("a mute in the first seconds and no report of the sound", func(t *testing.T) {
		check(t, play(t, 240*Second, stored(t, "reports-no-sound.csv",
			map[string][]step{"sound": {{23000 * ms, 289 * ms}, {23900 * ms, 650 * ms}, {226000 * ms, 732 * ms}}},
			map[string][][2]int64{"sound": {{5500 * ms, 20040 * ms}}})...), right)
	})
}

func TestMadeSources(t *testing.T) {
	right := within{"sound": 0, "camera": 0}
	const till = 180 * Second
	mute := func(s *source, from, to int64) *source {
		s.mutes = append(s.mutes, [2]int64{from, to})
		return s
	}
	fast := func(s *source, ppm int64) *source {
		s.ppm = ppm
		return s
	}
	wrong := func(s *source, by int64) *source {
		s.wrong = by
		return s
	}
	slow := func(s *source, delay func(at int64) int64) *source {
		s.delay = delay
		return s
	}
	reports := func(s *source) *source { return s.tell(2*Second, till) }
	outage := func(at int64) int64 { // the network stands still for 0.7 s, and then everything comes at once
		if at > 60*Second && at < 60700*ms {
			return 60700*ms - at
		}
		return 0
	}
	worse := func(at int64) int64 { // from a moment on, the way takes 150 ms longer
		if at > 60*Second {
			return 150 * ms
		}
		return 0
	}
	better := func(at int64) int64 { // for 40 s the way takes 250 ms longer, and then it is fast again
		if at > 60*Second && at < 100*Second {
			return 250 * ms
		}
		return 0
	}
	encoder := func(from int64) func(at int64) int64 { // from a moment on, the pictures take 150 ms to be made
		return func(at int64) int64 {
			if at > from {
				return 150 * ms
			}
			return 0
		}
	}
	freed := func(at int64) int64 { // the way takes 250 ms longer, stands still for 0.7 s, and then all comes in 140 ms and fast again
		switch {
		case at < 20*Second:
			return 0
		case at < 60*Second:
			return 250 * ms
		case at < 60700*ms:
			return 60700*ms - at + (at-60*Second)/5
		}
		return max(0, 60840*ms-at)
	}
	other := func(s *source) *source { // a second sound of the same person
		s.name = "screen sound"
		return s
	}
	rare := func(s *source) *source { // a shared screen that does not change
		s.every = 20 * Second
		return s
	}
	crumbs := make([]step, 40) // the sound falls behind by 20 ms, again and again: no hole is large enough to be seen
	for i := range crumbs {
		crumbs[i] = step{60*Second + int64(i)*100*ms, 20 * ms}
	}
	mixed := func(at int64) int64 { return at / ms * 7919 % 60 * ms } // the packets come in another order
	cases := []struct {
		name    string
		sources []*source
		want    within
		until   int64 // the last moment that may be wrong, in seconds
	}{
		{"nothing special", []*source{reports(microphone()), reports(camera())}, right, 0},
		{"a mute in the first 10 s, and the reports of the sound come later", []*source{mute(microphone(), 5*Second, 20*Second).tell(26*Second, till), reports(camera())}, right, 0},
		{"no report at all", []*source{microphone(), camera()}, right, 0},
		{"no report at all, and the sound stands still", []*source{microphone(step{50 * Second, 400 * ms}), camera()}, right, 0},
		{"the first report after 25 s", []*source{microphone().tell(25*Second, till), camera().tell(25*Second, till)}, right, 0},
		{"the first report after 25 s, with a clock 7 minutes ahead", []*source{wrong(microphone(), 420*Second).tell(25*Second, till), wrong(camera(), 420*Second).tell(25*Second, till)}, right, 0},
		{"the sound stands still for 0.2 to 0.7 s", []*source{reports(microphone(step{30 * Second, 200 * ms}, step{60 * Second, 300 * ms}, step{91 * Second, 500 * ms}, step{92 * Second, 700 * ms}, step{121 * Second, 700 * ms})), reports(camera())}, right, 0},
		{"the sound stands still just before a report", []*source{reports(microphone(step{61500 * ms, 450 * ms})), reports(camera())}, right, 0},
		{"the count of the sound jumps 5.5 s", []*source{reports(microphone(step{60 * Second, -5500 * ms})), reports(camera())}, right, 0},
		{"the count jumps at a mute, and no report comes for 20 s", []*source{reports(mute(microphone(step{60 * Second, -5500 * ms}), 60700*ms, 80*Second)), reports(camera())}, right, 0},
		{"a clock 7 minutes behind", []*source{reports(wrong(microphone(), -420*Second)), reports(wrong(camera(), -420*Second))}, right, 0},
		{"a sound card 300 ppm too fast", []*source{reports(fast(microphone(), 300)), reports(camera())}, right, 0},
		{"a sound card 300 ppm too slow", []*source{reports(fast(microphone(), -300)), reports(camera())}, right, 0},
		{"no report, and a sound card 300 ppm too fast", []*source{fast(microphone(), 300), camera()}, right, 0},
		{"no camera, and the sound stands still", []*source{reports(microphone(step{60 * Second, 450 * ms}))}, within{"sound": 0}, 0},
		{"the sound falls behind little by little", []*source{reports(microphone(crumbs...)), reports(camera())}, within{"sound": 40, "camera": 0}, 0},
		{"no report, and the sound falls behind little by little", []*source{microphone(crumbs...), camera()}, within{"sound": 40, "camera": 0}, 0},
		{"a second stop of the sound in the first half second after one", []*source{reports(microphone(step{60 * Second, 200 * ms}, step{60400 * ms, 200 * ms})), reports(camera())}, right, 0},
		{"the count jumps ahead in the first half second after a stop", []*source{reports(microphone(step{60 * Second, 600 * ms}, step{60900 * ms, -5500 * ms})), reports(camera())}, right, 0},
		{"no report, and a sound card 2000 ppm too slow", []*source{fast(microphone(), -2000), camera()}, right, 0},
		{"the first report after 25 s, and then a slower network", []*source{slow(microphone().tell(25*Second, till), worse), slow(camera().tell(25*Second, till), worse)}, right, 0},
		{"a slower network, and then the sound stands still", []*source{slow(reports(microphone(step{120 * Second, 400 * ms})), worse), slow(reports(camera()), worse)}, right, 0},
		{"no camera, a slower network, and then the sound stands still", []*source{slow(reports(microphone(step{120 * Second, 400 * ms})), worse)}, within{"sound": 300}, 66},
		{"only the pictures come later", []*source{reports(microphone()), slow(reports(camera()), worse)}, right, 0},
		{"the packets come in another order", []*source{slow(reports(microphone(step{60 * Second, 300 * ms})), mixed), slow(reports(camera()), mixed)}, right, 0},
		{"the network stands still", []*source{slow(reports(microphone()), outage), slow(reports(camera()), outage)}, right, 0},
		{"the network gets fast again", []*source{slow(reports(microphone()), better), slow(reports(camera()), better)}, right, 0},
		{"the network gets fast again, and the count of the sound jumps then", []*source{slow(reports(microphone(step{100 * Second, -5500 * ms})), better), slow(reports(camera()), better)}, right, 0},
		{"the network gets slower, and the count of the sound jumps in a mute", []*source{slow(reports(mute(microphone(step{65500 * ms, -600 * ms}), 65*Second, 70*Second)), worse), slow(reports(camera()), worse)}, right, 0},
		{"the network gets slower and hides a small jump until the second report", []*source{slow(reports(mute(microphone(step{65500 * ms, -200 * ms}), 65*Second, 70*Second)), worse), slow(reports(camera()), worse)}, within{"sound": 250, "camera": 0}, 76},
		{"no camera, and the network gets fast again", []*source{slow(reports(microphone()), better)}, within{"sound": 700}, 108},
		{"the pictures always come later, and the sound stands still", []*source{reports(microphone(step{60 * Second, 400 * ms})), slow(reports(camera()), encoder(0))}, within{"sound": 400, "camera": 0}, 69},
		{"the pictures become late when the sound stands still", []*source{reports(microphone(step{60 * Second, 150 * ms})), slow(reports(camera()), encoder(60*Second))}, within{"sound": 900, "camera": 0}, 78},
		{"two sounds of a person stand still, and no picture comes", []*source{reports(microphone(step{60 * Second, 400 * ms})), other(reports(microphone(step{60 * Second, 400 * ms}))), rare(camera())}, within{"sound": 400, "screen sound": 400}, 69},
		{"the network stands still and is faster after that", []*source{slow(reports(microphone()), freed), slow(reports(camera()), freed)}, right, 0},
		{"the network gets slower", []*source{slow(reports(microphone()), worse), slow(reports(camera()), worse)}, right, 0},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			got := play(t, till, c.sources...)
			check(t, got, c.want)
			if got["sound"].late > c.until*1000 && c.until > 0 {
				t.Errorf("the sound is wrong until %d ms", got["sound"].late)
			}
			// The computer of the person can be minutes ahead or behind. That changes nothing
			for _, by := range []int64{-420 * Second, 840 * Second} {
				for _, s := range c.sources {
					for k := range s.reports {
						s.reports[k].sent += by
					}
				}
				if other := play(t, till, c.sources...); !maps.Equal(other, got) {
					t.Errorf("with another clock of the computer: %+v, and not %+v", other, got)
				}
			}
		})
	}
}

func TestAStrangeReportIsNoise(t *testing.T) {
	sound := microphone().tell(2*Second, 120*Second)
	sound.reports[20].sent += 3 * Second
	check(t, play(t, 120*Second, sound, camera().tell(2*Second, 120*Second)), within{"sound": 0, "camera": 0})
}

// Seen in Chromium: a sound stands still two times in one second, and the next reports know nothing of the first time. They agree with
// each other, and all packets say that they are wrong. Then the sound is quiet and stands still again, so nothing repairs it in time.
func TestReportsThatThePacketsRefuse(t *testing.T) {
	sound := microphone(step{53500 * ms, 347 * ms}, step{53900 * ms, 671 * ms}, step{60500 * ms, 344 * ms}).tell(3*Second, 120*Second)
	for k := range sound.reports {
		if r := &sound.reports[k]; r.at > 55*Second && r.at < 63*Second {
			r.count += 371 * 48
		}
	}
	sound.mutes = [][2]int64{{60140 * ms, 60500 * ms}}
	check(t, play(t, 120*Second, sound, camera().tell(3*Second, 120*Second)), within{"sound": 0, "camera": 0})
}

// The pictures of this person always come 150 ms later. The wrong reports are believed for a while, and must not become the measure
// for the right ones that follow.
func TestWrongReportsAreNoMeasure(t *testing.T) {
	sound := microphone(step{53500 * ms, 347 * ms}, step{53900 * ms, 671 * ms}, step{60500 * ms, 344 * ms}).tell(3*Second, 120*Second)
	for k := range sound.reports {
		if r := &sound.reports[k]; r.at > 55*Second && r.at < 66*Second {
			r.count += 371 * 48
		}
	}
	sound.mutes = [][2]int64{{60140 * ms, 60500 * ms}}
	pictures := camera().tell(3*Second, 120*Second)
	pictures.delay = func(int64) int64 { return 150 * ms }
	got := play(t, 120*Second, sound, pictures)
	check(t, got, within{"sound": 1000, "camera": 0})
	if got["sound"].late > 74000 {
		t.Errorf("the last wrong report came at 63 s, and the sound is wrong until %d ms", got["sound"].late)
	}
}

// Against the packets, only reports that agree and come one after the other can win.
func TestOnlyStrangeReportsInARowCount(t *testing.T) {
	for name, by := range map[string][]int64{"with right ones between": {0, 0, 200, 200}, "that do not agree": {200, 200, 400, 400}} {
		s := samples{rate: 1000, proved: true}
		s.report(0, 0)
		for i := range int64(20) {
			s.report(i*1000, i*Second+by[i%4]*ms)
		}
		if s.target != 0 {
			t.Errorf("strange reports %s moved the sound to %d", name, s.target)
		}
	}
}

func TestOnlyReportsMoveThePerson(t *testing.T) {
	person := NewPerson()
	person.Report(1000*Second, 5*Second)
	person.packet("sound", 1100*Second, 6*Second)
	if got := person.ToRecording(1000 * Second); got != 5*Second {
		t.Errorf("a packet moved the clock to %d", got)
	}
	// A report that was faster moves it, but slowly: 2 ms in a second.
	person.Report(1003*Second+100*ms, 8*Second)
	if got := person.ToRecording(1000 * Second); got != 5*Second-6*ms {
		t.Errorf("after a faster report: %d", got)
	}
	// After 60 seconds a fast report no longer counts.
	for at := 20 * Second; at < 200*Second; at += 3 * Second {
		person.Report(at+995*Second, at)
	}
	if got := person.ToRecording(1000 * Second); got != 5*Second {
		t.Errorf("after 3 minutes: %d", got)
	}
}

func TestAReportFromBeforeAShiftIsLate(t *testing.T) {
	s := samples{rate: 1000}
	for i := range int64(5) {
		s.report(i*1000, i*Second)
	}
	s.shift(500*ms, 5*Second)
	s.report(5000, 5*Second)
	s.report(5100, 5100*ms)
	if s.target != 500*ms {
		t.Errorf("the old relation came back: %d", s.target)
	}
	s.report(6000, 6480*ms)
	if s.target != 480*ms || s.guessed {
		t.Errorf("the first report after a shift is better than the guess: %d", s.target)
	}
}

// A report has the clock of the person, so the moment until which it can be a late one has it too.
func TestASlipIsOnTheClockOfThePerson(t *testing.T) {
	const behind = 420 * Second
	person := NewPerson()
	sound, camera := NewTimeline("sound", true, 1000, person), NewTimeline("camera", false, 1000, person)
	for at := int64(0); at < 10*Second; at += 20 * ms {
		late := max(0, min(150*ms, (at-5*Second)/10)) // little by little, so that no hole shows
		camera.Packet(at/ms, at, true, false)
		shifts := sound.Packet(at/ms, at+late, true, false)
		if at < 5*Second && at%(3*Second) == 0 {
			camera.Report(at/ms, at-behind, at)
			sound.Report(at/ms, at-behind, at)
		}
		if len(shifts) != 0 {
			if till := at - behind + Second; !near(sound.samples.beforeTill, till, 200*ms) {
				t.Errorf("an old report counts as late until %d, and not until %d", sound.samples.beforeTill, till)
			}
			return
		}
	}
	t.Error("the sound did not move")
}

func TestALateReportAfterTwoShifts(t *testing.T) {
	s := samples{rate: 1000}
	s.report(0, 0)
	s.shift(500*ms, Second)
	s.shift(400*ms, 2*Second)
	s.report(2000, 2*Second)
	s.report(2100, 2100*ms)
	if s.target != 900*ms {
		t.Errorf("the relation from before both shifts came back: %d", s.target)
	}
}

func TestAnEmptyPacketSaysNothing(t *testing.T) {
	line := NewTimeline("sound", true, 48000, NewPerson())
	line.Packet(0, 0, true, false)
	line.Report(0, 0, 0)
	for at := int64(0); at < 3*Second; at += 150 * ms { // the media server fills with them while nothing comes
		if shifts := line.Packet(960, at, true, true); len(shifts) != 0 || line.Changes() != 0 {
			t.Fatalf("an empty packet moved the sound: %v", shifts)
		}
	}
}

func TestUnwrap(t *testing.T) {
	for _, c := range []struct {
		last  int64
		value uint64
		bits  uint
		want  int64
	}{
		{65535, 0, 16, 65536},
		{65536, 65535, 16, 65535},
		{3*65536 + 10, 5, 16, 3*65536 + 5},
		{1<<32 - 1, 959, 32, 1<<32 + 959},
		{5, 1<<32 - 5, 32, -5},
	} {
		if got := Unwrap(c.last, c.value, c.bits); got != c.want {
			t.Errorf("Unwrap(%d, %d, %d) = %d, want %d", c.last, c.value, c.bits, got, c.want)
		}
	}
}
