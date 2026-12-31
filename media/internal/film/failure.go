package film

import (
	"bytes"
	"errors"
	"fmt"
	"os/exec"
	"regexp"
	"strings"
	"syscall"
	"unicode"
)

// Failure says for the log why a film or a piece failed. It names nobody: clean takes everything out that came with the order.
type Failure struct {
	Step string // look, listen, fonts, piece, sound, join, count, or program: the film maker itself
	End  string // how FFmpeg ended, or what the system said about a file
	Said string // the last line of FFmpeg
}

const (
	mostKept  = 4096 // bytes of a line of FFmpeg
	mostSaid  = 300  // signs of it in the log
	mostLines = 20   // about pieces and sounds of one film
	takenOut  = "..."
)

// ended is a run of FFmpeg that made nothing good.
type ended struct {
	kind error // errDamaged, errSlow or errBroken
	how  string
	said string
}

func (e *ended) Error() string { return e.kind.Error() }
func (e *ended) Unwrap() error { return e.kind }

type failed struct {
	step string
	error
}

func (f failed) Unwrap() error { return f.error }

// inStep gives an error the step in which it came.
func inStep(step string, err error) error {
	if err == nil {
		return nil
	}
	return failed{step, err}
}

func why(err error, order Order) (f Failure) {
	var step failed
	if errors.As(err, &step) {
		f.Step = step.step
	}
	var run *ended
	if errors.As(err, &run) {
		f.End, f.Said = run.how, clean(run.said, order)
	} else {
		f.End = how(err)
	}
	return f
}

// how gives the exit code, the signal, or the word of the system. Never the text of the error itself: it can have the name of a file.
func how(err error) string {
	var exit *exec.ExitError
	var system syscall.Errno
	switch {
	case errors.As(err, &exit):
		return exit.ProcessState.String()
	case errors.As(err, &system):
		return system.Error()
	}
	return ""
}

// miscounted says what is in a file that has not every picture, or not the tracks that it must have.
func miscounted(kind error, all []strip, err error, frames int) error {
	said := how(err)
	switch {
	case err != nil && said == "":
		said = "no whole file"
	case err == nil && len(all) == 0:
		said = "no track"
	case err == nil:
		said = fmt.Sprintf("%d tracks, %d pictures of %d", len(all), all[0].Count, frames)
	}
	return &ended{kind: kind, how: said}
}

// saying gives a file that was miscounted the last line of the FFmpeg that ended well and made it.
func saying(said string, err error) error {
	var run *ended
	if errors.As(err, &run) {
		run.how, run.said = "exit status 0, "+run.how, said
	}
	return err
}

// lastLine keeps the last line that is written to it, and nothing else.
type lastLine struct{ now, last []byte }

func (l *lastLine) Write(b []byte) (int, error) {
	for part := range bytes.Lines(b) {
		l.now = append(l.now, part[:min(len(part), mostKept-len(l.now))]...)
		if part[len(part)-1] == '\n' {
			if len(bytes.TrimSpace(l.now)) > 0 {
				l.last = append(l.last[:0], l.now...)
			}
			l.now = l.now[:0]
		}
	}
	return len(b), nil
}

func (l *lastLine) String() string {
	if len(bytes.TrimSpace(l.now)) > 0 {
		return string(l.now)
	}
	return string(l.last)
}

var (
	fileInText  = regexp.MustCompile(`t[0-9]+-[0-9]+\.mkv`)
	wordInText  = regexp.MustCompile(`[\p{L}\p{N}]+`)
	quoteInText = regexp.MustCompile(`(^|[^\p{L}\p{N}])(["'` + "`" + `])`)
)

// clean takes out of a line of FFmpeg what is not ours: the names, the letters, the keys, the folders and the files of the order, and every
// text in quotes, because FFmpeg quotes what it read there. What is left is the text of FFmpeg, its numbers, and our own paths.
func clean(line string, order Order) string {
	if len(line) >= mostKept { // its last word was cut, so nothing would know it
		line = line[:strings.LastIndexByte(line, ' ')+1]
	}
	line = strings.TrimSpace(line)
	if at := quoteInText.FindStringSubmatchIndex(line); at != nil { // from the first quote to the last one: a text can have quotes in it
		first := at[4]
		rest := ""
		if last := strings.LastIndexByte(line, line[first]); last > first {
			rest = line[last+1:]
		}
		line = line[:first] + takenOut + rest
	}
	line = fileInText.ReplaceAllString(line, takenOut)
	theirs := map[string]bool{}
	add := func(text string) {
		for _, word := range wordInText.FindAllString(text, -1) {
			theirs[strings.ToLower(word)] = true
		}
	}
	for _, p := range order.People {
		add(p.Key)
		add(p.Name)
		add(p.Letters)
	}
	for _, r := range order.Recordings {
		add(r.Folder)
	}
	line = wordInText.ReplaceAllStringFunc(line, func(word string) string {
		small := strings.ToLower(word)
		for one := range theirs {
			if small == one || len(one) > 2 && strings.Contains(small, one) {
				return takenOut
			}
		}
		return word
	})
	line = strings.Map(func(r rune) rune {
		if r > unicode.MaxASCII || !unicode.IsPrint(r) {
			return '?'
		}
		return r
	}, line)
	return strings.TrimSpace(line[:min(len(line), mostSaid)])
}
