package film

import (
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
)

// speaks is an FFmpeg that says something about everything that came with the order, and ends, at each call that has a word.
func (s *session) speaks(m *Maker, word, end string) {
	m.FFmpeg = filepath.Join(s.root, "speaks.sh")
	file := s.path(s.last().Files[0].Name)
	s.make(os.WriteFile(m.FFmpeg, []byte(fmt.Sprintf(`#!/bin/bash
if [[ "$*" == *%s* ]]; then
  echo "an earlier line" >&2
  echo "Damaged %s of Zoë Miller, ZOË MILLER, zm and key-of-zoe: \"it's a talk of Miller\" at 12, no memory" >&2
  %s
fi
exec %s "$@"
`, word, file, end, program)), 0o700))
}

func TestTheLogSaysWhyAFilmFailed(t *testing.T) {
	t.Parallel()
	const said = "Damaged %s/... ... ... ..., ... ..., ... and ...-...-...: ... at 12, no memory"
	for _, one := range []struct{ step, word, end, how string }{
		{"piece", "libx264", "exit 3", "exit status 3"},
		{"piece", "libx264", "kill -KILL $$", "signal: killed"},
		{"piece", "libx264", "exit 0", "exit status 0, no such file or directory"},
		{"sound", "m4a.part", "exit 4", "exit status 4"},
		{"join", "film.mp4.part", "exit 5", "exit status 5"},
		{"count", "film.mp4.part", `for last; do :; done; echo x >"$last"; exit 0`, "exit status 0, no whole file"},
	} {
		s := newSession(t, 5000)
		s.is("key-of-zoe", 0, 5000)
		s.is("ben", 0, 5000)
		s.order.People[0].Name, s.order.People[0].Letters = "Zoë Miller", "ZM"
		m := s.maker()
		s.speaks(m, one.word, one.end)
		f, log := s.films(m)
		if _, _, err := f.Start(name, s.order); err != nil {
			t.Fatal(err)
		}
		f.wait(t, name)
		want := Failure{one.step, one.how, fmt.Sprintf(said, filepath.Join(m.Recordings, takenOut))}
		if len(log.why) != 2 || log.lines[1] != name+" failed broken" || log.why[1] != want {
			t.Errorf("%s: %q %+v, want %+v", one.step, log.lines, log.why, want)
		}
		if text := strings.ToLower(fmt.Sprint(log.why)); strings.Contains(text, "zo") || strings.Contains(text, "miller") || strings.Contains(text, "zm") || strings.Contains(text, "talk") || strings.Contains(text, folder) {
			t.Errorf("%s: the log has something of the order: %s", one.step, text)
		}
	}
}

// Without FFmpeg: a folder that is none, and fonts that are not there.
func TestTheLogSaysWhatTheSystemSaid(t *testing.T) {
	t.Parallel()
	for step, how := range map[string]string{"look": "not a directory", "fonts": "no such file or directory"} {
		s := newSession(t, 5000)
		s.is("ben", 0, 5000)
		m := s.maker()
		if step == "fonts" {
			if m.Ready() != nil {
				t.Error("the film maker is not ready with its fonts")
			}
			m.Fonts = filepath.Join(s.root, "nothing")
			if m.Ready() == nil {
				t.Error("the film maker is ready without its fonts")
			}
		} else {
			s.make(os.RemoveAll(filepath.Join(m.Recordings, folder)))
			s.make(os.WriteFile(filepath.Join(m.Recordings, folder), nil, 0o600))
		}
		_, err := m.make(t.Context(), name, s.order, func(int64, int64) {})
		if got := why(err, s.order); cause(err) != "broken" || got != (Failure{Step: step, End: how}) {
			t.Errorf("%s: %+v", step, got)
		}
	}
}

// A defect of the film maker itself is not silent.
func TestTheLogSaysThatTheProgramIsBroken(t *testing.T) {
	t.Parallel()
	s := newSession(t, 5000)
	s.is("ben", 0, 5000)
	_, err := s.maker().make(t.Context(), name, s.order, nil)
	if got := why(err, s.order); cause(err) != "broken" || got.Step != "program" || !strings.HasPrefix(got.End, "runtime error") {
		t.Errorf("%+v", got)
	}
}

// A film can be made without somebody, or without a part of a sound. The log says it, for the first ones.
func TestTheLogSaysWhyAPersonIsLeftOut(t *testing.T) {
	t.Parallel()
	for _, step := range []string{"piece", "listen"} {
		s := newSession(t, 5000)
		s.is("ana", 0, 5000)
		s.is("ben", 0, 5000)
		m := s.maker()
		s.speaks(m, map[string]string{"piece": "t1-1.mkv*libx264", "listen": "t2-1.mkv*f32le"}[step], "exit 3")
		f, log := s.films(m)
		if _, _, err := f.Start(name, s.order); err != nil {
			t.Fatal(err)
		}
		if state := f.wait(t, name); state.State != Done || state.MissingMs == 0 {
			t.Errorf("%s: %+v", step, state)
		}
		if len(log.lines) != 3 || log.lines[1] != name+" left out " || log.why[1].Step != step || log.why[1].End != "exit status 3" || !strings.HasPrefix(log.why[1].Said, "Damaged") {
			t.Errorf("%s: %q %+v", step, log.lines, log.why)
		}
	}
	r := &run{Maker: &Maker{}}
	n := 0
	r.left = func(string, Failure) { n++ }
	for range 2 * mostLines {
		r.leave("listen", errDamaged)
	}
	if n != mostLines {
		t.Errorf("%d lines about one film", n)
	}
}

func TestALineOfFFmpegForTheLog(t *testing.T) {
	t.Parallel()
	order := Order{
		People:     []Person{{Key: "usr_7Kq", Name: "Léa O'Hara", Letters: "LO"}, {Key: "k2", Name: "李 小龍", Letters: "李"}},
		Recordings: []Recording{{Folder: "abcdefghij0123456789", Files: []File{{Name: "t12-3.mkv"}}}},
	}
	for line, want := range map[string]string{
		"Cannot allocate memory": "Cannot allocate memory",
		"/media-work/recordings/abcdefghij0123456789/t12-3.mkv: No data": "/media-work/recordings/.../...: No data",
		"léa, LÉA, o'hara, Hara, lo, xharax, 小龍, 7kq, long":              "..., ..., ...'..., ..., ..., ..., ..., ..., long",
		`Could not load font "/fonts/A.ttf": cannot open`:                `Could not load font ...: cannot open`,
		"a tag 'one's 'two' is bad":                                      "a tag ... is bad",
		"a tag 'without an end":                                          "a tag ...",
		"it can't do 'this' now":                                         "it can't do ... now",
		"\x1b[31mred é \xff":                                             "?[31mred ? ?",
		strings.Repeat("ab ", 200):                                       strings.TrimSpace(strings.Repeat("ab ", 100)),
		strings.Repeat(" ", mostKept-2) + "Lé":                           "",
	} {
		if got := clean(line, order); got != want {
			t.Errorf("%.60q: %q, want %q", line, got, want)
		}
	}

	all := &lastLine{}
	for _, part := range []string{"one\ntw", "o\n", "\n \n"} {
		_, _ = all.Write([]byte(part))
	}
	if got := all.String(); got != "two\n" {
		t.Errorf("the last line is %q", got)
	}
	_, _ = all.Write([]byte(strings.Repeat("x", 3*mostKept) + "\n" + strings.Repeat("y", 3*mostKept)))
	if got := all.String(); got != strings.Repeat("y", mostKept) || len(all.last) != mostKept {
		t.Errorf("a long line has %d bytes", len(got))
	}
	if !slices.Equal(all.last, []byte(strings.Repeat("x", mostKept))) {
		t.Error("the end of a long line is in the next one")
	}
}
