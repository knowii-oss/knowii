package film

import (
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"runtime"
	"runtime/debug"
	"slices"
	"time"

	"github.com/knowii-oss/knowii/media/internal/matroska"
	"github.com/knowii-oss/knowii/media/internal/track"
)

// Why a film could not be made. The application reads these words.
var (
	errDisk   = errors.New("disk")   // too little space, or nothing can be written
	errBroken = errors.New("broken") // something in it cannot be made
	errEmpty  = errors.New("empty")  // nothing that can be read, or too short
)

func cause(err error) string {
	if err == nil {
		return ""
	}
	for _, one := range []error{errDisk, errEmpty} {
		if errors.Is(err, one) {
			return one.Error()
		}
	}
	return errBroken.Error()
}

const (
	filmName  = "film.mp4"
	doneName  = "film.json"
	partial   = ".part"
	shortest  = 3 * fps
	cutShort  = 1000 // ms: a file that ends so much before its time was cut
	soundSlip = 200  // ms: the length of the sound and of the pictures
)

// piecePattern is what stays after a stop: the pieces and the sound, for the next order.
var piecePattern = regexp.MustCompile(`^(x?p[0-9a-f]{40}\.mp4|s[0-9a-f]{40}\.m4a)$`)

// Maker makes films, one after the other.
type Maker struct {
	Version    string
	FFmpeg     string        // the program
	Fonts      string        // a folder
	Recordings string        // the folder of the recorder. Nothing here writes in it
	Films      string        // the folder of the films and of their pieces
	Longest    time.Duration // of the processor, for one piece
	Free       func() (int64, error)
	said       io.Writer                      // what FFmpeg says, for a test
	left       func(film string, why Failure) // somebody, or a part of a sound, is not in a piece
}

// Result is what the application learns about a film that is done. Its times are ms of the film.
type Result struct {
	LengthMs   int64   `json:"length_ms"`
	Bytes      int64   `json:"bytes"`
	HasSound   bool    `json:"has_sound"`
	MissingMs  int64   `json:"missing_ms"`
	Recordings []Begin `json:"recordings"`
}

// Begin says where a recording begins in the film.
type Begin struct {
	Folder string `json:"folder"`
	From   int64  `json:"from_ms"`
}

type run struct {
	*Maker
	order   Order
	sum     string // of the order as it came
	folder  string
	told    func(done, length int64)
	missing []map[string]turn // for each recording: what is not in the film, by the file or the piece that has it
	sounds  map[string][]turn // by the path of a sound: its parts between long pauses
	bad     map[string]int    // by the path of a picture: how many pieces it spoiled
	came    Order             // order loses the files that cannot be used
	lines   int               // of the log, about what is left out
}

const mostSpoiled = 3 // pieces. After them a file is not tried any more: each try can take minutes

func (r *run) at(name string) string { return filepath.Join(r.folder, name) }

func (r *run) write(name string, content []byte) error {
	if err := os.WriteFile(r.at(name), content, 0o640); err != nil {
		return errors.Join(errDisk, err)
	}
	return nil
}

// empty deletes everything in the folder of the film that keep does not want. Nobody who is not in the order stays in it.
func empty(folder string, keep func(name string) bool) error {
	all, err := os.ReadDir(folder)
	for _, one := range all {
		if !keep(one.Name()) {
			err = errors.Join(err, os.RemoveAll(filepath.Join(folder, one.Name())))
		}
	}
	if err != nil {
		return errors.Join(errDisk, err)
	}
	return nil
}

func isPiece(name string) bool { return piecePattern.MatchString(name) }

// make makes the film of an order in its folder. After it, only the film is there, or the pieces for the next try.
func (m *Maker) make(ctx context.Context, name string, order Order, told func(done, length int64)) (result Result, err error) {
	r := &run{Maker: m, order: order, came: order, sum: order.sum(), folder: filepath.Join(m.Films, name), told: told}
	defer func() {
		if broken := recover(); broken != nil {
			how := "panic"
			if system, ok := broken.(runtime.Error); ok { // its words are types and numbers
				how = system.Error()
			}
			err = inStep("program", &ended{kind: errBroken, how: how})
			if m.said != nil {
				fmt.Fprintf(m.said, "%v %s", broken, debug.Stack())
			}
		}
		keep := isPiece
		switch {
		case err == nil:
			keep = func(name string) bool { return name == filmName || name == doneName }
		case errors.Is(err, errDisk), errors.Is(err, errEmpty): // no film comes after it that could use a piece
			keep = func(string) bool { return false }
		}
		err = errors.Join(err, empty(r.folder, keep))
	}()
	if err := os.MkdirAll(r.folder, 0o750); err != nil {
		return result, errors.Join(errDisk, err)
	}
	if err := empty(r.folder, isPiece); err != nil {
		return result, err
	}
	return r.film(ctx)
}

func (r *run) film(ctx context.Context) (result Result, err error) {
	if err := r.look(); err != nil {
		return result, inStep("look", err)
	}
	heard, err := r.listen(ctx)
	if err != nil {
		return result, inStep("listen", err)
	}
	parts, length := stretches(r.order.Recordings)
	if length < shortest || !slices.ContainsFunc(r.order.Recordings, func(one Recording) bool { return len(one.Files) > 0 }) {
		return result, errEmpty
	}
	fonts, err := openFonts(r.Fonts)
	if err != nil {
		return result, inStep("fonts", errors.Join(errBroken, err))
	}
	ms := int64(length) * second / fps

	s := &studio{order: r.order, fonts: fonts, folder: r.Recordings, version: r.Version}
	plan := r.plan(s, parts, length, heard)
	mixes, last, soundName := sound(r.voices(parts, heard), ms)
	wanted := map[string]bool{soundName: true}
	for _, p := range plan {
		wanted[p.name], wanted["x"+p.name] = true, true
	}
	if err := empty(r.folder, func(name string) bool { return wanted[name] }); err != nil {
		return result, err
	}

	for again := range 2 { // a piece that is not there when they are joined is made again, once
		var names []string
		done := 0
		for _, p := range plan {
			name, err := r.piece(ctx, s, p)
			if err != nil {
				return result, inStep("piece", err)
			}
			names = append(names, name)
			done += p.frames
			r.told(int64(done)*second/fps, ms)
		}
		if err := r.sound(ctx, mixes, last, soundName, ms); err != nil {
			return result, inStep("sound", err)
		}
		said, err := r.join(ctx, r.folder, names, soundName, ms, r.write)
		if err != nil {
			err = inStep("join", r.cause(ctx, err))
		} else if err = inStep("count", saying(said, r.count(filmName+partial, length))); err == nil {
			break
		}
		if again > 0 || !errors.Is(err, errBroken) {
			return result, err
		}
	}
	if err := os.Rename(r.at(filmName+partial), r.at(filmName)); err != nil {
		return result, errors.Join(errDisk, err)
	}
	info, err := os.Stat(r.at(filmName))
	if err != nil {
		return result, errors.Join(errDisk, err)
	}
	result = Result{LengthMs: ms, Bytes: info.Size(), HasSound: len(heard.gains) > 0, MissingMs: r.missingMs(), Recordings: []Begin{}}
	for i, one := range r.order.Recordings {
		if at := slices.IndexFunc(parts, func(p stretch) bool { return p.Recording == i }); at >= 0 {
			result.Recordings = append(result.Recordings, Begin{one.Folder, int64(parts[at].At) * second / fps})
		}
	}
	return result, r.remember(result)
}

// look reads the frame of each file. One that holds nothing, or that is gone, is left out, and one that was cut ends there. What is lost is
// counted. A disk that does not answer is no empty file: then there is no film.
func (r *run) look() error {
	all := slices.Clone(r.order.Recordings)
	r.missing, r.sounds, r.bad = make([]map[string]turn, len(all)), map[string][]turn{}, map[string]int{}
	for i, one := range all {
		r.missing[i] = map[string]turn{}
		files := make([]File, 0, len(one.Files))
		cameras := map[string][]turn{} // by the track: when it has pictures
		for _, f := range one.Files {
			path := filepath.Join(r.Recordings, one.Folder, f.Name)
			pause := int64(longPause)
			if f.Kind == track.Camera {
				pause = stillFor
			}
			parts, err := matroska.Runs(path, pause)
			if err != nil && !errors.Is(err, matroska.ErrNothing) && !errors.Is(err, fs.ErrNotExist) {
				return errors.Join(errBroken, err)
			}
			first, last, to := int64(0), int64(0), f.To
			if len(parts) > 0 {
				first, last = parts[0].First, parts[len(parts)-1].Last
			}
			switch {
			// An empty file too, of no length: somebody changed what they share, and the next size came at once
			case err != nil || last <= f.From || first >= f.To:
				r.missing[i][f.Name] = turn{f.From, f.To}
				continue
			case last < f.To-cutShort:
				r.missing[i][f.Name] = turn{last, f.To}
				if f.Kind != track.Screen { // its last picture stays
					f.To = last
				}
			}
			files = append(files, f)
			for _, part := range parts {
				if in := (turn{max(f.From, part.First), min(to, part.Last+lastSound)}); f.Kind.Sound() && in.From < in.To {
					r.sounds[path] = append(r.sounds[path], in)
				}
				if in := (turn{max(f.From, part.First), min(to, part.Last)}); f.Kind == track.Camera && in.From <= in.To {
					cameras[f.track()] = append(cameras[f.track()], in)
				}
			}
		}
		for j, f := range files {
			if off := quiet(cameras[f.track()]); off != nil {
				files[j].Off = append(slices.Clone(f.Off), off...)
			}
		}
		all[i].Files = files
	}
	r.order.Recordings = all
	return nil
}

// missingMs is the time in which something of the order is not in the film. A moment that misses two things counts once.
func (r *run) missingMs() (sum int64) {
	for _, all := range r.missing {
		var times []turn
		for _, t := range all {
			times = append(times, t)
		}
		slices.SortFunc(times, func(a, b turn) int { return cmp.Compare(a.From, b.From) })
		end := int64(0)
		for _, t := range times {
			sum += max(0, t.To-max(end, t.From))
			end = max(end, t.To)
		}
	}
	return sum
}

type speaker struct {
	person string
	kind   track.Kind
}

// heard is what the ears found: the turns of each person in each recording, and how much louder each one gets.
type heard struct {
	turns []map[string][]turn
	gains map[speaker]float64
}

// listen hears every sound of the order. A sound that cannot be read is left out, before any other work.
func (r *run) listen(ctx context.Context) (heard, error) {
	h := heard{gains: map[speaker]float64{}}
	whole := map[speaker]loudness{}
	for i, one := range r.order.Recordings {
		levels := map[string]loudness{}
		files := make([]File, 0, len(one.Files))
		for _, f := range one.Files {
			if !f.Kind.Sound() {
				files = append(files, f)
				continue
			}
			l, err := r.whole(ctx, filepath.Join(r.Recordings, one.Folder, f.Name), f, r.missing[i])
			if err != nil {
				return h, err
			}
			if len(l) == 0 {
				continue
			}
			files = append(files, f)
			who := speaker{f.Person, f.Kind}
			whole[who] = append(whole[who], l...)
			if f.Kind == track.Microphone { // a shared screen has a sound, and is nobody who speaks
				from := int(f.From / stepMs)
				all := levels[f.Person]
				all = append(all, make(loudness, max(0, from+len(l)-len(all)))...)
				for j, power := range l {
					all[from+j] = max(all[from+j], power)
				}
				levels[f.Person] = all
			}
		}
		r.order.Recordings[i].Files = files
		turns := map[string][]turn{}
		for person, l := range levels {
			turns[person] = l.turns()
		}
		h.turns = append(h.turns, turns)
	}
	for who, l := range whole {
		h.gains[who] = l.gain()
	}
	return h, nil
}

// whole hears all parts of a sound, with nothing in the pauses between them. A part that cannot be heard is left out of the film: it gets
// a second try before, because a run of FFmpeg can end for a reason that is not in the file.
func (r *run) whole(ctx context.Context, path string, f File, missing map[string]turn) (all loudness, err error) {
	var good []turn
	for i, in := range r.sounds[path] {
		at := int((in.From - f.From) / stepMs)
		in.From = f.From + int64(at)*stepMs // the steps of a file follow each other
		var l loudness
		for range 2 {
			if l, err = r.hear(ctx, path, in); err == nil || errors.Is(err, errSlow) {
				break
			}
		}
		switch {
		case ctx.Err() != nil:
			return nil, ctx.Err()
		case errors.Is(err, errSlow):
			return nil, errors.Join(errBroken, err)
		case err != nil || len(l) == 0:
			if in.To-in.From > stepMs {
				if err == nil {
					err = &ended{kind: errDamaged, how: "exit status 0, no sound"}
				}
				r.leave("listen", err)
				missing[fmt.Sprintf("%s %d", f.Name, i)] = in
			}
			continue
		}
		good = append(good, in)
		all = append(append(all, make(loudness, max(0, at-len(all)))...), l...)
	}
	r.sounds[path] = good
	return all, nil
}

// planned is a piece with the place that it was made from, for a second try.
type planned struct {
	piece
	recording int
	stage     *stage
	shot      shot
}

// plan cuts the film into pieces: one layout in each, and a minute at most.
func (r *run) plan(s *studio, parts []stretch, length int, h heard) (all []planned) {
	add := func(recording int, on *stage, one shot) {
		for from := one.From; from < one.To; from += longestPiece {
			part := shot{From: from, To: min(one.To, from+longestPiece), Boxes: one.Boxes}
			all = append(all, planned{s.piece(r.order.Recordings[recording], on, part, nil), recording, on, part})
		}
	}
	at := 0
	for _, p := range parts {
		add(p.Recording, nil, shot{From: 0, To: p.At - at}) // the ground before it
		on := newStage(r.order.Width, r.order.Height, r.order.Recordings[p.Recording], h.turns[p.Recording])
		for _, one := range on.shots(p.From, p.To) {
			add(p.Recording, on, one)
		}
		at = p.At + p.To - p.From
	}
	return all
}

// voices gives each sound its place in the film.
func (r *run) voices(parts []stretch, h heard) (all []voice) {
	for i, one := range r.order.Recordings {
		for _, f := range one.Files {
			if !f.Kind.Sound() {
				continue
			}
			path := filepath.Join(r.Recordings, one.Folder, f.Name)
			for _, in := range r.sounds[path] {
				for _, p := range parts {
					if from := int64(p.From) * second / fps; p.Recording == i && in.From >= from && in.From < int64(p.To)*second/fps {
						all = append(all, voice{path: path, from: in.From, to: in.To, at: int64(p.At)*second/fps + in.From - from, gain: h.gains[speaker{f.Person, f.Kind}]})
					}
				}
			}
		}
	}
	return all
}

// count says whether a film or a piece has every picture that it must have. A film has its sound too.
func (r *run) count(name string, frames int) error {
	all, err := strips(r.at(name))
	if err != nil || len(all) == 0 || all[0].Codec != "avc1" || all[0].Count != frames {
		return miscounted(errBroken, all, err, frames)
	}
	if isPiece(name) {
		return nil
	}
	if len(all) != 2 || all[1].Codec != "mp4a" || max(all[1].Ms-all[0].Ms, all[0].Ms-all[1].Ms) > soundSlip {
		return miscounted(errBroken, all, err, frames)
	}
	return nil
}

// cause tells a full disk from everything else.
func (r *run) cause(ctx context.Context, err error) error {
	if ctx.Err() != nil {
		return ctx.Err()
	}
	if errors.Is(err, errDisk) || r.isFull() {
		return errors.Join(errDisk, err)
	}
	return errors.Join(errBroken, err)
}

// leave tells the log that somebody is not in a piece, or that a part of a sound is not in the film.
func (r *run) leave(step string, err error) {
	if r.left == nil || r.lines == mostLines {
		return
	}
	r.lines++
	r.left(filepath.Base(r.folder), why(failed{step, err}, r.came))
}

func (r *run) isFull() bool {
	free, err := r.Free()
	return err != nil || free < r.order.MinFree
}

// piece makes a piece, when it is not there already, and gives its name. When it fails two times, it is made without the file that cannot
// be shown: its person gets a card. Files that can be shown alone can take too much memory together. Then the heaviest ones are left out,
// one after the other, until the piece is made: a person with a picture of a usual size stays. A piece with several people in which nobody
// can be shown is no damaged file: something is wrong with the machine, and there is no film.
func (r *run) piece(ctx context.Context, s *studio, p planned) (string, error) {
	if ctx.Err() != nil {
		return "", ctx.Err()
	}
	if r.count(p.name, p.frames) == nil {
		return p.name, nil
	}
	lost := func() string {
		r.missing[p.recording]["x"+p.name] = turn{int64(p.shot.From) * second / fps, int64(p.shot.To) * second / fps}
		return "x" + p.name
	}
	if r.count("x"+p.name, p.frames) == nil {
		return lost(), nil
	}
	if r.isFull() {
		return "", errDisk
	}
	recording := r.order.Recordings[p.recording]
	path := func(file string) string { return filepath.Join(recording.Folder, file) }
	// try says whether a piece is made. Its error ends the film: a stop, a full disk, or a machine that has no time
	var memory int64 // of the last try
	var last error   // of the last try that failed
	try := func(one piece, name string) (bool, error) {
		var err error
		memory, err = r.render(ctx, one, name)
		if err == nil {
			return true, nil
		}
		if why := r.cause(ctx, err); errors.Is(err, errSlow) || !errors.Is(why, errBroken) {
			return false, why
		}
		last = err
		return false, nil
	}
	without := func(bad []string) (bool, error) { return try(s.piece(recording, p.stage, p.shot, bad), "x"+p.name) }
	card := func() string {
		if last != nil { // not for a file that spoiled pieces before: the log has it already
			r.leave("piece", last)
		}
		return lost()
	}
	bad := slices.DeleteFunc(slices.Clone(p.files), func(file string) bool { return r.bad[path(file)] < mostSpoiled })
	if len(bad) > 0 {
		if ok, err := without(bad); err != nil {
			return "", err
		} else if ok {
			return card(), nil
		}
	} else {
		for range 2 { // a run of FFmpeg can end for a reason that is not in a file
			if ok, err := try(p.piece, p.name); ok || err != nil {
				return p.name, err
			}
		}
	}
	type weight struct {
		file   string
		memory int64
	}
	var rest []weight
	for _, file := range p.files {
		if slices.Contains(bad, file) {
			continue
		}
		alone := p.shot
		alone.Boxes = slices.DeleteFunc(slices.Clone(alone.Boxes), func(b box) bool { return b.File != file })
		ok, err := try(s.piece(recording, p.stage, alone, nil), "alone.mp4")
		if err != nil {
			return "", err
		}
		if ok {
			rest = append(rest, weight{file, memory})
			continue
		}
		bad = append(bad, file)
		r.bad[path(file)]++
	}
	slices.SortStableFunc(rest, func(a, b weight) int { return cmp.Compare(b.memory, a.memory) })
	if len(bad) == 0 { // nothing says that the memory was the reason: once more, before somebody is left out
		if ok, err := try(p.piece, p.name); ok || err != nil {
			return p.name, err
		}
	}
	for {
		if len(bad) == len(p.files) && p.shot.several() {
			return "", errors.Join(errBroken, last)
		}
		if len(bad) > 0 {
			if ok, err := without(bad); err != nil {
				return "", err
			} else if ok {
				return card(), nil
			}
		}
		if len(rest) == 0 {
			return "", errors.Join(errBroken, last)
		}
		bad = append(bad, rest[0].file)
		r.bad[path(rest[0].file)]++
		rest = rest[1:]
	}
}

func (r *run) render(ctx context.Context, p piece, name string) (kb int64, err error) {
	for file, content := range p.needs {
		if _, err := os.Stat(r.at(file)); err != nil {
			if err := r.write(file, content()); err != nil {
				return 0, err
			}
		}
	}
	kb, said, err := r.weigh(ctx, r.Longest, r.folder, nil, append(slices.Clone(p.args), name+partial)...)
	if err != nil {
		return 0, err
	}
	return kb, saying(said, r.keep(name, p.frames))
}

// keep gives a finished file its name, when it has every picture.
func (r *run) keep(name string, frames int) error {
	all, err := strips(r.at(name + partial))
	if err != nil || len(all) != 1 || frames > 0 && all[0].Count != frames {
		return miscounted(errDamaged, all, err, frames)
	}
	if err := os.Rename(r.at(name+partial), r.at(name)); err != nil {
		return errors.Join(errDisk, err)
	}
	return nil
}

func (r *run) sound(ctx context.Context, mixes [][]string, last []string, name string, ms int64) error {
	if all, err := strips(r.at(name)); err == nil && len(all) == 1 {
		return nil
	}
	if r.isFull() {
		return errDisk
	}
	said := ""
	for _, args := range append(slices.Clone(mixes), append(slices.Clone(last), name+partial)) {
		var err error
		if said, err = r.ffmpeg(ctx, r.limit(ms), r.folder, nil, args...); err != nil {
			return r.cause(ctx, err)
		}
	}
	if err := empty(r.folder, func(name string) bool { return filepath.Ext(name) != ".flac" }); err != nil {
		return err // they are in the sound now, and the film needs their room
	}
	return saying(said, r.keep(name, 0))
}

// done is what stays beside a film: the sum of its order, so that the same order finds it, also after a restart. It has no name in it.
type done struct {
	Order string `json:"order"`
	Result
}

func (r *run) remember(result Result) error {
	b, err := json.Marshal(done{r.sum, result})
	if err != nil {
		return errBroken
	}
	return r.write(doneName, b)
}

// made gives what is known about a film that is done.
func (m *Maker) made(name string) (d done, ok bool) {
	b, err := os.ReadFile(filepath.Join(m.Films, name, doneName))
	if err != nil || json.Unmarshal(b, &d) != nil {
		return d, false
	}
	info, err := os.Lstat(filepath.Join(m.Films, name, filmName))
	return d, err == nil && info.Mode().IsRegular() && info.Size() == d.Bytes
}

// Ready says whether the program can read what each film needs. Without its fonts it makes none, so it does not start.
func (m *Maker) Ready() error {
	_, err := openFonts(m.Fonts)
	return err
}

// Sweep is for the start: a program that was stopped by force left names and cards behind. The pieces and the films stay.
func (m *Maker) Sweep() error {
	all, err := os.ReadDir(m.Films)
	if errors.Is(err, fs.ErrNotExist) {
		return nil
	}
	for _, one := range all {
		if one.IsDir() && folderPattern.MatchString(one.Name()) {
			err = errors.Join(err, empty(filepath.Join(m.Films, one.Name()), func(name string) bool { return isPiece(name) || name == filmName || name == doneName }))
		}
	}
	return err
}
