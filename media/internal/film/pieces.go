package film

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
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
	largestView  = "16000000" // points of one picture that is read: more than a screen has, and less than the memory holds
)

// errDamaged says that FFmpeg could not make something from what it was given.
var errDamaged = errors.New("damaged")

// ffmpeg runs FFmpeg until its end, for so long at most. Its messages can quote what a browser sent, so only a test gets them.
func (m *Maker) ffmpeg(ctx context.Context, longest time.Duration, folder string, out io.Writer, args ...string) error {
	limited, cancel := context.WithTimeout(ctx, longest)
	defer cancel()
	run := exec.CommandContext(limited, m.FFmpeg, append([]string{"-v", "error", "-nostdin", "-y", "-filter_complex_threads", "1"}, args...)...)
	run.Dir, run.Env, run.Stdout, run.Stderr, run.WaitDelay = folder, []string{}, out, m.said, 5*time.Second
	err := run.Run()
	if ctx.Err() != nil {
		return ctx.Err()
	}
	if err != nil {
		return errDamaged
	}
	return nil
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
			graph += fmt.Sprintf(";[%d:v]fps=%d:start_time=0,trim=end_frame=%d,%s,setsar=1", n, fps, p.frames, fit)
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
		graph += fmt.Sprintf("[p%d];[g%d][p%d]overlay=%d:%d:eof_action=repeat:format=yuv420%s[g%d]", n, n, n, b.X, b.Y, line, n+1)
		n++
	}
	graph += fmt.Sprintf(";[g%d]format=yuv420p[v]", n)
	p.args = append(p.args, "-filter_complex", graph, "-map", "[v]", "-frames:v", strconv.Itoa(p.frames),
		"-c:v", "libx264", "-preset", "veryfast", "-crf", "24", "-maxrate", "2M", "-bufsize", "4M", "-threads", "1", "-g", strconv.Itoa(10*fps), "-video_track_timescale", "15360", "-f", "mp4")
	p.name = "p" + digest(append([]string{s.version}, p.args...)...) + ".mp4"
	return p
}

// voice is one sound of the film: where it is, how much louder it gets, and when it begins in the film.
type voice struct {
	path     string
	from, to int64 // ms of the recording
	at       int64 // ms of the film
	gain     float64
}

const mostVoices = 150 // that are mixed at once: each one takes two threads of FFmpeg

func mix(voices []voice) (args []string, graph string) {
	args = []string{"-copyts"}
	names := ""
	for i, v := range voices {
		args = append(args, "-f", "matroska", "-c:a", "opus", "-i", v.path)
		graph += fmt.Sprintf("[%d:a]aresample=%d:async=1000:min_hard_comp=0.03:first_pts=%d,aformat=sample_fmts=fltp:channel_layouts=mono,atrim=end=%.3f,asetpts=PTS-STARTPTS,volume=%.1fdB,adelay=%dS:all=1[a%d];",
			i, soundRate, v.from*soundRate/second, float64(v.to)/second, v.gain, v.at*soundRate/second, i)
		names += fmt.Sprintf("[a%d]", i)
	}
	return args, graph + fmt.Sprintf("%samix=inputs=%d:normalize=0:dropout_transition=0", names, len(voices))
}

// sound gives the commands that make the whole sound in one pass. Only a session with very many sounds needs more: each part is mixed
// by itself, without a loss, and the last command brings them together.
func sound(voices []voice, ms int64) (parts [][]string, last []string, name string) {
	end := []string{"-map", "[a]", "-t", fmt.Sprintf("%.3f", float64(ms)/second)}
	finish := func(graph string) []string {
		return append(append([]string{"-filter_complex", graph + ",alimiter=limit=0.8:level=0:latency=1,apad[a]"}, end...), "-c:a", "aac", "-b:a", "96k", "-ar", strconv.Itoa(soundRate), "-f", "mp4")
	}
	switch {
	case len(voices) == 0:
		last = finish(fmt.Sprintf("anullsrc=r=%d:cl=mono", soundRate))
	case len(voices) <= mostVoices:
		args, graph := mix(voices)
		last = append(args, finish(graph)...)
	default:
		graph := ""
		for some := range slices.Chunk(voices, mostVoices) {
			args, one := mix(some)
			name := fmt.Sprintf("mix-%d.flac", len(parts))
			parts = append(parts, append(append(append(args, "-filter_complex", one+",volume=0.25,apad[a]"), end...), "-c:a", "flac", "-sample_fmt", "s32", "-bits_per_raw_sample", "24", "-f", "flac", name))
			last = append(last, "-f", "flac", "-i", name)
			graph += fmt.Sprintf("[%d:a]", len(parts)-1)
		}
		last = append(last, finish(graph+fmt.Sprintf("amix=inputs=%d:normalize=0,volume=4", len(parts)))...)
	}
	all := slices.Clone(last)
	for _, part := range parts {
		all = append(all, part...)
	}
	return parts, last, "s" + digest(all...) + ".m4a"
}

// hear decodes one sound of a recording, from its first moment that counts.
func (m *Maker) hear(ctx context.Context, path string, f File) (loudness, error) {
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
	err := m.ffmpeg(ctx, m.limit(f.To-f.From), "/", to, "-copyts", "-f", "matroska", "-c:a", "opus", "-i", path, "-map", "0:a",
		"-af", fmt.Sprintf("aresample=%d:async=1000:min_hard_comp=0.03:first_pts=%d,aformat=sample_fmts=flt:channel_layouts=mono,atrim=end=%.3f,asetpts=PTS-STARTPTS",
			hearRate, f.From*hearRate/second, float64(f.To)/second), "-f", "f32le", "/dev/stdout")
	to.Close()
	got := <-done
	return got.loudness, errors.Join(err, got.err)
}

// limit is how long the work on a sound or on the whole film may take.
func (m *Maker) limit(ms int64) time.Duration {
	return m.Longest + time.Duration(ms)*time.Millisecond
}

// join puts the pieces and the sound together. Nothing is decoded.
func (m *Maker) join(ctx context.Context, folder string, names []string, sound string, ms int64, write func(string, []byte) error) error {
	var list bytes.Buffer
	for _, name := range names {
		fmt.Fprintf(&list, "file '%s'\n", name)
	}
	if err := write("list.txt", list.Bytes()); err != nil {
		return err
	}
	return m.ffmpeg(ctx, m.limit(ms), folder, nil, "-f", "concat", "-safe", "0", "-i", "list.txt", "-f", "mov", "-i", sound, "-map", "0:v", "-map", "1:a", "-c", "copy",
		"-movflags", "+faststart", "-f", "mp4", filmName+partial)
}
