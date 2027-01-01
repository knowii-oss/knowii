package film

import (
	"bytes"
	"cmp"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"slices"
	"strconv"
	"strings"
	"time"
)

// The colors of the film: the ground, and an avatar of the platform.
const (
	ground     = "0x242a32"
	cardGround = "0x3f4957"
)

var (
	cardColor   = [3]byte{0x3f, 0x49, 0x57}
	circleColor = [3]byte{0x68, 0x75, 0x88}
)

const (
	longestPiece = 60 * fps
	soundRate    = 48000
	largestView  = "14000000" // points of one picture that is read: more than a screen of 4K. With nine cameras it takes less than 700 MB

	longPause = 10 * second // of a sound. FFmpeg holds a pause in its memory, so a longer one is never given to it
	lastSound = 200         // ms: the last packet of a sound is not longer

	mostWait = 6 // times the processor time that a run may take: a busy machine is no damaged file
)

// errDamaged says that FFmpeg could not make something from what it was given. errSlow says that it did not get the processor for it.
var (
	errDamaged = errors.New("damaged")
	errSlow    = errors.New("slow")
)

// ffmpeg runs FFmpeg until its end. longest is the time of the processor that it may take. said is the last line of FFmpeg, as it is: only
// clean makes it a text for the log.
func (m *Maker) ffmpeg(ctx context.Context, longest time.Duration, folder string, out io.Writer, args ...string) (said string, err error) {
	_, said, err = m.weigh(ctx, longest, folder, out, args...)
	return said, err
}

// weigh does the same, and says how much memory FFmpeg took at most.
func (m *Maker) weigh(ctx context.Context, longest time.Duration, folder string, out io.Writer, args ...string) (kb int64, said string, err error) {
	limited, cancel := context.WithTimeout(ctx, mostWait*longest)
	defer cancel()
	run := exec.CommandContext(limited, m.FFmpeg, append([]string{"-v", "error", "-nostdin", "-y", "-timelimit", strconv.Itoa(max(1, int(longest/time.Second))), "-filter_complex_threads", "1"}, args...)...)
	last := &lastLine{}
	run.Dir, run.Env, run.Stdout, run.Stderr, run.WaitDelay = folder, []string{}, out, last, 5*time.Second
	if m.said != nil {
		run.Stderr = io.MultiWriter(m.said, last)
	}
	if err = run.Start(); err == nil {
		ended, most := make(chan struct{}), make(chan int64)
		go func() { most <- memory(run.Process.Pid, ended) }()
		err = run.Wait()
		close(ended)
		kb = <-most
	}
	if ctx.Err() != nil {
		return 0, "", ctx.Err()
	}
	if limited.Err() != nil {
		return 0, "", &ended{errSlow, strings.TrimSpace(how(err) + " after too much time"), last.String()}
	}
	if err != nil {
		return 0, "", &ended{errDamaged, how(err), last.String()}
	}
	return kb, last.String(), nil
}

// memory follows a program until its end, and gives the most memory that it took, in kB. What the system says after the end (Maxrss) is of
// no use: the memory of the film maker, which started the program, is in it.
func memory(pid int, ended <-chan struct{}) (kb int64) {
	for {
		if b, err := os.ReadFile(fmt.Sprintf("/proc/%d/status", pid)); err == nil {
			_, after, _ := strings.Cut(string(b), "VmHWM:")
			_, _ = fmt.Sscan(after, &kb)
		}
		select {
		case <-ended:
			return kb
		case <-time.After(50 * time.Millisecond):
		}
	}
}

// piece is a part of the film with one layout: what FFmpeg gets, and the files that it needs beside the recording.
type piece struct {
	frames int
	args   []string
	needs  map[string]func() []byte // the names, the letters and the cards
	name   string                   // the sum of everything that it is made from
	files  []string                 // of the recording
}

// studio makes the commands of one film.
type studio struct {
	order   Order
	fonts   *fonts
	folder  string // of the recordings
	version string // of the program: another one makes every piece again
}

func (s *studio) person(key string) Person {
	return s.order.People[slices.IndexFunc(s.order.People, func(p Person) bool { return p.Key == key })]
}

func (s *studio) path(r Recording, file string) string { return s.folder + "/" + r.Folder + "/" + file }

// write is a text in the picture. It never goes into the command: it is a file, and FFmpeg reads it as it is.
func (s *studio) write(p *piece, text string, size, widest int, place string) string {
	shown, font := s.fonts.fit(text, size, widest)
	if shown == "" {
		return ""
	}
	name := "n" + digest(shown) + ".txt"
	p.needs[name] = func() []byte { return []byte(shown) }
	return fmt.Sprintf(",drawtext=fontfile=%s:textfile=%s:expansion=none:fontsize=%d:fontcolor=white:%s", font, name, size, place)
}

// label is the name of a person in the corner of their box.
func (s *studio) label(p *piece, b box) string {
	size, room := s.order.Width/64, 7
	if b.W < s.order.Width/4 {
		size, room = s.order.Width*3/320, 5
	}
	left := s.order.Width / 160
	return s.write(p, s.person(b.Person).Name, size, b.W-2*left-2*room, fmt.Sprintf("x=%d:y=h-lh-%d:y_align=font:box=1:boxcolor=%s@0.75:boxborderw=0|%d", left, left, ground, room))
}

// card is the picture of a person without a camera: a circle, and their letters over it.
func card(w, h int) []byte {
	b := make([]byte, 0, 3*w*h)
	r := min(w, h) * 27 / 100
	cx, cy := w/2, h*47/100
	for y := range h {
		for x := range w {
			in := 0 // of 16 points of this one
			for i := range 16 {
				dx, dy := 8*(x-cx)+2*(i%4)+1, 8*(y-cy)+2*(i/4)+1
				if dx*dx+dy*dy <= 64*r*r {
					in++
				}
			}
			for c := range 3 {
				b = append(b, byte((int(cardColor[c])*(16-in)+int(circleColor[c])*in)/16))
			}
		}
	}
	return b
}

// piece makes the command for a part of the film. without names files that are not used: their people get a card.
func (s *studio) piece(r Recording, on *stage, part shot, without []string) piece {
	p := piece{frames: part.To - part.From, needs: map[string]func() []byte{}}
	graph := fmt.Sprintf("color=c=%s:s=%dx%d:r=%d[g0]", ground, s.order.Width, s.order.Height, fps)
	n := 0
	for _, b := range part.Boxes {
		if slices.Contains(without, b.File) {
			if b.File = ""; b.Screen {
				continue
			}
		}
		if b.File == "" {
			name := fmt.Sprintf("card-%dx%d.rgb", b.W, b.H)
			p.needs[name] = func() []byte { return card(b.W, b.H) }
			p.args = append(p.args, "-f", "rawvideo", "-pixel_format", "rgb24", "-video_size", fmt.Sprintf("%dx%d", b.W, b.H), "-framerate", strconv.Itoa(fps), "-i", name)
			size := min(b.W, b.H) * 21 / 100
			graph += fmt.Sprintf(";[%d:v]setsar=1%s", n, s.write(&p, s.person(b.Person).Letters, size, b.W, "x=(w-tw)/2:y=h*0.47-th/2"))
		} else {
			f := r.Files[slices.IndexFunc(r.Files, func(f File) bool { return f.Name == b.File })]
			p.files = append(p.files, f.Name)
			// The file keeps its own times, so the pictures stay with the sound over each cut
			p.args = append(p.args, "-noaccurate_seek", "-seek_timestamp", "1", "-ss", fmt.Sprintf("%.4f", float64(part.From)/fps), "-max_pixels", largestView, "-threads", "1",
				"-f", "matroska", "-c:v", string(f.Codec), "-i", s.path(r, f.Name))
			fit := fmt.Sprintf("scale=%d:%d:force_original_aspect_ratio=increase:flags=bicubic,crop=%d:%d", b.W, b.H, b.W, b.H)
			if b.Screen || f.Width < f.Height {
				fit = fmt.Sprintf("scale=%d:%d:force_original_aspect_ratio=decrease:flags=bicubic,pad=%d:%d:-1:-1:color=%s", b.W, b.H, b.W, b.H, ground)
			}
			// The first picture that can be read is shown from the start of the piece. When the ones before it are damaged, it can be from
			// after the end that the order gives: from after a no. So nothing from after that end goes in. The picture at the end itself
			// does: the last one of a shared screen can stay for long
			graph += fmt.Sprintf(";[%d:v]trim=end=%.3f,%s,setsar=1", n, float64(f.To+1)/second-float64(part.From)/fps, fit)
		}
		line := ""
		if !b.Screen {
			graph += s.label(&p, b)
			var times []string
			for _, t := range on.speaking(b.Person, part) {
				times = append(times, fmt.Sprintf("between(n,%d,%d)", t.From-part.From, t.To-part.From-1))
			}
			if len(times) > 0 && b.W < s.order.Width { // who fills the picture needs no line
				line = fmt.Sprintf(",drawbox=x=%d:y=%d:w=%d:h=%d:t=%d:color=white:enable='%s'", b.X, b.Y, b.W, b.H, max(2, s.order.Width/533), strings.Join(times, "+"))
			}
		}
		if b.File != "" {
			// For each picture of the film, overlay takes the last one that has come. The times go back by half a picture of the film, so
			// that it is the nearest one, and the first one is there from the start. A camera can be silent for long, so nothing here
			// repeats its last picture up to the next one (fps would): all the repetitions would wait in the memory at once
			graph += fmt.Sprintf(",setpts='if(N,PTS-%d,min(PTS-%d,0))'", second/fps/2, second/fps/2)
		}
		graph += fmt.Sprintf("[p%d];[g%d][p%d]overlay=%d:%d:eof_action=repeat:format=yuv420%s[g%d]", n, n, n, b.X, b.Y, line, n+1)
		n++
	}
	graph += fmt.Sprintf(";[g%d]format=yuv420p[v]", n)
	p.args = append(p.args, "-filter_complex", graph, "-map", "[v]", "-frames:v", strconv.Itoa(p.frames),
		"-c:v", "libx264", "-preset", "veryfast", "-crf", "24", "-maxrate", "2M", "-bufsize", "4M", "-threads", "1", "-g", strconv.Itoa(10*fps), "-video_track_timescale", "15360", "-f", "mp4")
	p.name = "p" + digest(append([]string{s.version}, p.args...)...) + ".mp4"
	return p
}

// voice is one sound of the film, without a long pause: where it is, how much louder it gets, and when it begins in the film.
type voice struct {
	path     string
	from, to int64 // ms of the recording
	at       int64 // ms of the film
	gain     float64
	mixed    bool // it is a file of sounds that were mixed before
}

const (
	mostVoices = 150 // that are mixed at once: each one takes two threads of FFmpeg
	mixedDown  = 4   // times quieter: many sounds together can be louder than such a file holds
)

// opens gives the words that open a sound of a recording a moment before from. Its times stay the ones of the recording (-copyts).
func opens(path string, from int64) []string {
	return []string{"-noaccurate_seek", "-seek_timestamp", "1", "-ss", fmt.Sprintf("%.3f", float64(max(0, from-second))/second), "-f", "matroska", "-c:a", "opus", "-i", path}
}

// part cuts a sound to its times. The first cut comes before the times are filled, so that nothing fills a pause that is not in the part.
// first_pts counts the samples that come in: Opus always gives 48,000 in a second, whatever goes out.
func part(rate int, format string, from, to int64) string {
	begin, end := float64(from)/second, float64(to)/second
	return fmt.Sprintf("atrim=start=%.3f:end=%.3f,aresample=%d:async=1000:min_hard_comp=0.03:first_pts=%d,aformat=sample_fmts=%s:channel_layouts=mono,atrim=end=%.3f,asetpts=PTS-STARTPTS",
		begin, end, rate, from*soundRate/second, format, end)
}

func mix(voices []voice) (args []string, graph string) {
	args = []string{"-copyts"}
	names := ""
	for i, v := range voices {
		cut := fmt.Sprintf("volume=%d", mixedDown)
		if v.mixed {
			args = append(args, "-f", "flac", "-i", v.path)
		} else {
			args = append(args, opens(v.path, v.from)...)
			cut = fmt.Sprintf("%s,volume=%.1fdB", part(soundRate, "fltp", v.from, v.to), v.gain)
		}
		graph += fmt.Sprintf("[%d:a]%s,adelay=%dS:all=1[a%d];", i, cut, v.at*soundRate/second, i)
		names += fmt.Sprintf("[a%d]", i)
	}
	return args, graph + fmt.Sprintf("%samix=inputs=%d:normalize=0:dropout_transition=0", names, len(voices))
}

// sound gives the commands that make the whole sound in one pass. Only a session with very many sounds needs more: then the shortest ones
// are mixed before, without a loss, and the last command adds the others. They follow the time of the film, and a file that was mixed before
// holds its own time only: so these files stay small, and nothing is mixed for hours of silence.
func sound(voices []voice, ms int64) (before [][]string, last []string, name string) {
	voices = slices.Clone(voices)
	files := 0
	for len(voices)-files*mostVoices+files > mostVoices {
		files++
	}
	var mixed []voice
	if files > 0 {
		slices.SortStableFunc(voices, func(a, b voice) int { return cmp.Compare(b.to-b.from, a.to-a.from) })
		short := voices[mostVoices-files:]
		voices = voices[:mostVoices-files]
		slices.SortStableFunc(short, func(a, b voice) int { return cmp.Compare(a.at, b.at) })
		for some := range slices.Chunk(short, mostVoices) {
			one := voice{path: fmt.Sprintf("mix-%d.flac", len(mixed)), at: some[0].at, mixed: true}
			for i := range some {
				some[i].at -= one.at
			}
			args, graph := mix(some)
			before = append(before, append(args, "-filter_complex", fmt.Sprintf("%s,volume=1/%d[a]", graph, mixedDown), "-map", "[a]",
				"-c:a", "flac", "-sample_fmt", "s32", "-bits_per_raw_sample", "24", "-f", "flac", one.path))
			mixed = append(mixed, one)
		}
	}
	args, graph := mix(append(mixed, voices...))
	if len(voices) == 0 {
		args, graph = nil, fmt.Sprintf("anullsrc=r=%d:cl=mono", soundRate)
	}
	last = append(args, "-filter_complex", graph+",alimiter=limit=0.8:level=0:latency=1,apad[a]", "-map", "[a]", "-t", fmt.Sprintf("%.3f", float64(ms)/second),
		"-c:a", "aac", "-b:a", "96k", "-ar", strconv.Itoa(soundRate), "-f", "mp4")
	all := slices.Clone(last)
	for _, one := range before {
		all = append(all, one...)
	}
	return before, last, "s" + digest(all...) + ".m4a"
}

// hear decodes one part of a sound of a recording.
func (m *Maker) hear(ctx context.Context, path string, in turn) (loudness, error) {
	from, to := io.Pipe()
	type heard struct {
		loudness
		err error
	}
	done := make(chan heard, 1)
	go func() {
		l, err := listen(from)
		from.CloseWithError(err)
		done <- heard{l, err}
	}()
	args := append(append([]string{"-copyts"}, opens(path, in.From)...), "-map", "0:a", "-af", part(hearRate, "flt", in.From, in.To), "-f", "f32le", "/dev/stdout")
	_, err := m.ffmpeg(ctx, m.limit(in.To-in.From), "/", to, args...)
	to.Close()
	got := <-done
	return got.loudness, errors.Join(err, got.err)
}

// limit is how long the work on a sound or on the whole film may take.
func (m *Maker) limit(ms int64) time.Duration {
	return m.Longest + time.Duration(ms)*time.Millisecond
}

// join puts the pieces and the sound together. Nothing is decoded.
func (m *Maker) join(ctx context.Context, folder string, names []string, sound string, ms int64, write func(string, []byte) error) (said string, err error) {
	var list bytes.Buffer
	for _, name := range names {
		fmt.Fprintf(&list, "file '%s'\n", name)
	}
	if err := write("list.txt", list.Bytes()); err != nil {
		return "", err
	}
	return m.ffmpeg(ctx, m.limit(ms), folder, nil, "-f", "concat", "-safe", "0", "-i", "list.txt", "-f", "mov", "-i", sound, "-map", "0:v", "-map", "1:a", "-c", "copy",
		"-movflags", "+faststart", "-f", "mp4", filmName+partial)
}
