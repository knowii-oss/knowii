package film

import (
	"cmp"
	"math"
	"slices"

	"github.com/knowii-oss/knowii/media/internal/track"
)

const (
	holdFor    = 4 * fps  // a picture stays so long at least. Only a person who goes changes it at once
	remembered = 60 * fps // so long after the last word somebody stays in the picture
	soon       = fps      // a camera that begins within this time has no card before
	mostSeen   = 4
	longHole   = 5 * fps // a time without anybody that is longer
	shortHole  = 2 * fps // takes this long in the film
	between    = fps     // two recordings

	stillFor = 2 * second  // ms: a camera that sends no picture for longer is as one that is off
	aroundIt = 10 * second // ms, before and after: a camera that sends pictures for half of this time is seen with them
)

// box is a place in the picture: a person, or a shared screen. Without a file it is the card with the letters of the person.
type box struct {
	Person     string
	File       string
	Screen     bool
	X, Y, W, H int
}

// shot is one picture of the film, as long as nobody and nothing in it changes place. Its times are pictures of the recording.
type shot struct {
	From, To int
	Boxes    []box
}

// several says whether more than one person has a picture in it.
func (s shot) several() bool {
	first := ""
	for _, b := range s.Boxes {
		switch {
		case b.File == "" || b.Person == first:
		case first == "":
			first = b.Person
		default:
			return true
		}
	}
	return false
}

// stretch is a part of a recording that is in the film: its pictures From to To begin at the picture At of the film. What no stretch
// covers is the plain ground.
type stretch struct{ Recording, From, To, At int }

// frames is a time as pictures: a picture is inside when all of it is.
func frames(from, to int64) (a, b int) {
	return int((from*fps + second - 1) / second), int(to * fps / second)
}

// stretches says which parts of the recordings are in the film, and how many pictures the film has. A long time without anybody becomes a
// short one.
func stretches(all []Recording) (parts []stretch, length int) {
	for i, r := range all {
		if i > 0 {
			length += between
		}
		var held []stretch
		for _, f := range r.Files {
			held = append(held, stretch{From: int(f.From * fps / second), To: int((f.To*fps + second - 1) / second)})
		}
		slices.SortFunc(held, func(a, b stretch) int { return cmp.Compare(a.From, b.From) })
		end := int(r.End * fps / second)
		at := 0 // up to here the recording is in the film
		open := stretch{Recording: i, At: length}
		cut := func(next int) {
			if next-at > longHole {
				open.To = min(at+shortHole, end)
				parts = append(parts, open)
				length = open.At + open.To - open.From
				open = stretch{Recording: i, From: next, At: length}
			}
		}
		for _, h := range held {
			cut(h.From)
			at = max(at, min(h.To, end))
		}
		cut(end)
		if open.To = end; open.To > open.From {
			parts = append(parts, open)
			length = open.At + open.To - open.From
		}
	}
	return parts, length
}

type span struct{ From, To int }

func (s span) has(f int) bool { return s.From <= f && f < s.To }

type seen struct {
	File
	at    span
	whole span // its track, over the short times between two of its files
	off   []span
}

func (s *seen) isOff(f int) bool {
	return slices.ContainsFunc(s.off, func(o span) bool { return o.has(f) })
}

// waits says that the file begins after f, and that its first picture is shown already: it begins in a moment, or it goes on with a track
// after another size of the picture. A track never goes over a no, so its person is in the film all this time.
func (s *seen) waits(f int) bool {
	return s.at.From > f && (s.at.From <= f+soon || s.whole.has(f)) && !s.isOff(f) && !s.isOff(s.at.From)
}

// stage knows who is there, who speaks and who is seen, at each picture of one recording.
type stage struct {
	width, height int
	files         []*seen // with a picture
	people        []string
	here          map[string][]span
	turns         map[string][]span
	places        []string // who is seen now, each one in their place
	moments       []int    // when something can change
}

func newStage(width, height int, r Recording, turns map[string][]turn) *stage {
	s := &stage{width: width, height: height, here: map[string][]span{}, turns: map[string][]span{}}
	tracks := map[string]span{}
	for _, f := range r.Files {
		a, b := frames(f.From, f.To)
		whole, more := tracks[f.track()]
		if !more {
			whole = span{a, b}
		}
		tracks[f.track()] = span{min(whole.From, a), max(whole.To, b)}
	}
	for _, f := range r.Files {
		whole := tracks[f.track()]
		s.here[f.Person] = append(s.here[f.Person], whole)
		s.moments = append(s.moments, whole.From, whole.To)
		if f.Kind.Sound() {
			continue
		}
		a, b := frames(f.From, f.To)
		one := &seen{File: f, at: span{a, b}, whole: whole}
		for _, off := range f.Off {
			o := span{int(off[0] * fps / second), int((off[1]*fps + second - 1) / second)}
			if f.Kind == track.Screen && o.From >= b {
				o.To = max(o.To, whole.To) // its last picture does not come back: the next one is in another file
			}
			one.off = append(one.off, o)
			s.moments = append(s.moments, o.From, o.To)
		}
		s.files = append(s.files, one)
		s.moments = append(s.moments, a-soon, a, b)
	}
	for person, all := range turns {
		for _, t := range all {
			a, b := frames(t.From, t.To)
			s.turns[person] = append(s.turns[person], span{a, b})
			s.moments = append(s.moments, a, b, b+remembered)
		}
	}
	for person := range s.here {
		s.people = append(s.people, person)
	}
	first := func(person string) int {
		return slices.MinFunc(s.here[person], func(a, b span) int { return cmp.Compare(a.From, b.From) }).From
	}
	slices.SortFunc(s.people, func(a, b string) int { return cmp.Or(cmp.Compare(first(a), first(b)), cmp.Compare(a, b)) })
	slices.Sort(s.moments)
	s.moments = slices.Compact(s.moments)
	return s
}

func (s *stage) isHere(person string, f int) bool {
	return slices.ContainsFunc(s.here[person], func(h span) bool { return h.has(f) })
}

// speaks says whether a person speaks at f, and when they last did. -1: they never did.
func (s *stage) speaks(person string, f int) (now bool, last int) {
	last = -1
	for _, t := range s.turns[person] {
		if t.From <= f {
			now, last = now || t.has(f), max(last, min(t.To, f))
		}
	}
	return now, last
}

// camera gives the file that shows a person at f.
func (s *stage) camera(person string, f int) string {
	var now, next *seen
	for _, one := range s.files {
		if one.Kind != track.Camera || one.Person != person {
			continue
		}
		if one.at.has(f) && !one.isOff(f) && (now == nil || one.at.From > now.at.From) {
			now = one
		}
		if one.waits(f) && (next == nil || one.at.From < next.at.From) {
			next = one
		}
	}
	if now == nil {
		now = next
	}
	if now == nil || !s.isHere(person, f) {
		return ""
	}
	return now.Name
}

// screen gives the shared screen at f: the one that began last. When its next picture does not come, the last one stays, however long: a
// slide can be read, and a card says nothing. The next file of its track is never shown before its time.
func (s *stage) screen(f int) *seen {
	var best *seen
	for _, one := range s.files {
		if one.Kind != track.Screen || !one.whole.has(f) || one.isOff(f) || one.at.From > f {
			continue
		}
		if best == nil || one.whole.From > best.whole.From || one.whole == best.whole && one.at.From > best.at.From {
			best = one
		}
	}
	return best
}

// who says who is seen, without a look at the places: who spoke in the last minute, else who spoke last, else who has a camera, else
// anybody. The one who shares a screen comes first.
func (s *stage) who(f int, shares string) []string {
	type one struct {
		person string
		last   int
	}
	var spoke, recent []one
	var here, cameras []string
	for _, person := range s.people {
		if !s.isHere(person, f) {
			continue
		}
		here = append(here, person)
		if s.camera(person, f) != "" {
			cameras = append(cameras, person)
		}
		if _, last := s.speaks(person, f); last >= 0 {
			spoke = append(spoke, one{person, last})
			if f-last < remembered {
				recent = append(recent, spoke[len(spoke)-1])
			}
		}
	}
	latest := func(a, b one) int { return cmp.Compare(b.last, a.last) }
	slices.SortStableFunc(spoke, latest)
	slices.SortStableFunc(recent, latest)
	if len(recent) == 0 && len(spoke) > 0 {
		recent = spoke[:1]
	}
	var all []string
	if shares != "" {
		all = append(all, shares)
	}
	for _, o := range recent {
		if o.person != shares {
			all = append(all, o.person)
		}
	}
	switch {
	case len(all) > 0:
	case len(cameras) > 0:
		all = cameras
	default:
		all = here
	}
	return all[:min(mostSeen, len(all))]
}

// quiet says when a camera sent no picture for long, from its times with pictures in all files of its track: the line of its person had no room
// for them, or their phone was in the background. For the film such a time is one in which the camera was off.
//
// The card stays for holdFor at least, and so does the picture after it: else they would come and go. Pictures that come back for less count as
// none when the camera sends too few around them (often). When it sends enough, they have their time too: the last one stays for the rest of it,
// and until the next one when that comes within holdFor.
func quiet(seen []turn) (off [][]int64) {
	slices.SortFunc(seen, func(a, b turn) int { return cmp.Compare(a.From, b.From) })
	var times []turn
	for _, t := range seen {
		if n := len(times); n > 0 && t.From-times[n-1].To <= stillFor {
			times[n-1].To = max(times[n-1].To, t.To)
		} else {
			times = append(times, t)
		}
	}
	if len(times) < 2 {
		return nil
	}
	const hold = int64(holdFor * second / fps)
	from, card := int64(0), times[0].From // the card came at from, and stays until card at least
	since, isSeen := int64(0), false      // the picture is there since then
	for i, t := range times {
		if !isSeen {
			since = max(t.From, card)
			if t.To <= since || t.To-since < hold && !often(times, t) {
				card = max(card, times[0].From+hold)
				continue
			}
			if i > 0 {
				off = append(off, []int64{from, since}) // the card has its time, whatever else changes the picture
			}
		}
		isSeen = t.To-since < hold && i+1 < len(times) && times[i+1].From-t.To <= hold
		if !isSeen {
			from = t.To
			if i+1 < len(times) {
				from = max(from, since+hold)
			}
			card = from + hold
		}
	}
	if last := times[len(times)-1].To; from < last {
		off = append(off, []int64{from, max(last+second, card)})
	}
	return off
}

// often says whether a camera sends pictures in at least half of the time around one of its times: from aroundIt before its middle to aroundIt
// after it. Before its first picture and after its last one it sends none.
func often(times []turn, one turn) bool {
	middle, sent := (one.From+one.To)/2, int64(0)
	for _, t := range times {
		sent += max(0, min(t.To, middle+aroundIt)-max(t.From, middle-aroundIt))
	}
	return sent >= aroundIt
}

func even(x int) int { return x &^ 1 }

// look gives the picture at f, and the places of its people.
func (s *stage) look(f int) (boxes []box, places []string) {
	screen, shares := s.screen(f), ""
	if screen != nil {
		shares = screen.Person
	}
	who := s.who(f, shares)
	for _, person := range s.places {
		if slices.Contains(who, person) {
			places = append(places, person)
		}
	}
	for _, person := range who {
		if !slices.Contains(places, person) {
			places = append(places, person)
		}
	}
	gap, w, h, n := even(s.width/200), s.width, s.height, len(places)
	add := func(i, x, y, w, h int) {
		boxes = append(boxes, box{Person: places[i], File: s.camera(places[i], f), X: even(x), Y: even(y), W: even(w), H: even(h)})
	}
	switch {
	case screen != nil:
		ratio := float64(screen.Width) / float64(screen.Height)
		high := min(float64(h-2*gap), float64(w)*0.83/ratio)
		sw, sh := max(2, even(int(math.Round(high*ratio)))), max(2, even(int(high)))
		column := even(min(w-sw-3*gap, (h-(mostSeen+1)*gap)/mostSeen*16/9))
		x, each := (w-sw-gap-column)/2, even(column*9/16)
		boxes = append(boxes, box{Person: shares, File: screen.Name, Screen: true, X: even(x), Y: even((h - sh) / 2), W: sw, H: sh})
		top := (h - n*each - (n-1)*gap) / 2
		for i := range places {
			add(i, x+sw+gap, top+i*(each+gap), column, each)
		}
	case n == 1:
		add(0, 0, 0, w, h)
	case n == 2 || n == 3:
		wide := (w - (n+1)*gap) / n
		for i := range places {
			add(i, gap+i*(wide+gap), h/6, wide, h*2/3)
		}
	default:
		wide, each := (w-3*gap)/2, (h-3*gap)/2
		for i := range places {
			add(i, gap+i%2*(wide+gap), gap+i/2*(each+gap), wide, each)
		}
	}
	return boxes, places
}

// goes tells whether something in a picture is over at f: a person who goes or says no, a camera that is off, a screen that ends. An empty
// picture is over as soon as somebody is there.
func (s *stage) goes(boxes []box, f int) bool {
	return len(boxes) == 0 || slices.ContainsFunc(boxes, func(b box) bool {
		if b.Screen {
			now := s.screen(f)
			return now == nil || now.Name != b.File && !slices.ContainsFunc(s.files, func(o *seen) bool { return o.Name == b.File && o.at.has(f) && !o.isOff(f) })
		}
		return !s.isHere(b.Person, f) || b.File != "" && s.camera(b.Person, f) != b.File
	})
}

// shots says who is seen when, from one picture of the recording to another. It is a function of the order and of the turns only.
func (s *stage) shots(from, to int) (all []shot) {
	if from >= to {
		return nil
	}
	now := shot{From: from}
	now.Boxes, s.places = s.look(from)
	for f := from; ; {
		next := to
		if i, _ := slices.BinarySearch(s.moments, f+1); i < len(s.moments) {
			next = min(next, s.moments[i])
		}
		if held := now.From + holdFor; held > f {
			next = min(next, held)
		}
		if f = next; f >= to {
			break
		}
		boxes, places := s.look(f)
		if slices.Equal(boxes, now.Boxes) || f-now.From < holdFor && !s.goes(now.Boxes, f) {
			continue
		}
		now.To = f
		all = append(all, now)
		now, s.places = shot{From: f, Boxes: boxes}, places
	}
	now.To = to
	return append(all, now)
}

// speaking gives the times inside a shot in which the person of a box speaks.
func (s *stage) speaking(person string, in shot) (all []span) {
	for _, t := range s.turns[person] {
		if a, b := max(t.From, in.From), min(t.To, in.To); a < b {
			all = append(all, span{a, b})
		}
	}
	return all
}
