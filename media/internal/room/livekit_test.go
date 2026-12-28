package room

import (
	"errors"
	"go/parser"
	"go/token"
	"io/fs"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/knowii-oss/knowii/media/internal/recording"
)

// ADR 0094: one file knows the library of the media server. The rest keeps working with another one.
func TestOneFileKnowsTheMediaServer(t *testing.T) {
	seen := 0
	err := filepath.WalkDir("../..", func(path string, d fs.DirEntry, err error) error {
		if err != nil {
			return err
		}
		if d.IsDir() && d.Name() == "tmp" { // it is not in the repository
			return fs.SkipDir
		}
		if !strings.HasSuffix(path, ".go") {
			return nil
		}
		path = filepath.ToSlash(path)
		file, err := parser.ParseFile(token.NewFileSet(), path, nil, parser.ImportsOnly)
		if err != nil {
			return err
		}
		for _, i := range file.Imports {
			name, _ := strconv.Unquote(i.Path.Value)
			switch {
			case strings.HasSuffix(path, "internal/room/livekit.go"):
				if strings.Contains(name, "livekit/server-sdk-go") {
					seen++
				}
			case strings.HasSuffix(path, "internal/room/relay_test.go"): // a guest, not the recorder
			case name == "github.com/pion/rtp/codecs" && strings.Contains(path, "internal/codec/"):
			case strings.Contains(name, "livekit"), strings.Contains(name, "/pion/"):
				t.Errorf("%s imports %s", path, name)
			}
		}
		return nil
	})
	if err != nil || seen != 1 {
		t.Errorf("%v, the library is imported %d times", err, seen)
	}
}

func TestTheErrorsHaveNoTextOfTheLibrary(t *testing.T) {
	for text, want := range map[string]error{
		"unauthorized: invalid token for ann":   recording.ErrRefused,
		"not found":                             recording.ErrRefused,
		"could not establish signal connection": recording.ErrUnreachable,
		"dial tcp: connection refused":          recording.ErrUnreachable,
		"unavailable: ":                         recording.ErrUnreachable,
	} {
		if got := cause(errors.New(text)); got != want {
			t.Errorf("%q gives %v, want %v", text, got, want)
		}
	}
}

func TestTheTimeOfAReport(t *testing.T) {
	want := time.Date(2026, 12, 28, 10, 0, 0, 500_000_000, time.UTC)
	ntp := uint64(want.Unix()+2208988800)<<32 | 1<<31
	if got := nanoseconds(ntp); got != want.UnixNano() {
		t.Errorf("%s", time.Unix(0, got).UTC())
	}
}

func TestAMediaServerThatIsNotThere(t *testing.T) {
	Silence()
	begin := time.Now()
	room, err := Connect("ws://127.0.0.1:1")(t.Context(), "token", nothing{})
	if room != nil || !errors.Is(err, recording.ErrUnreachable) || time.Since(begin) > enterFor+time.Second {
		t.Errorf("%v %v after %s", room, err, time.Since(begin))
	}
}

type nothing struct{}

func (nothing) Changed()                             {}
func (nothing) Begin(recording.Media) recording.Sink { return nil }
func (nothing) Speaking([]string)                    {}
func (nothing) Lost()                                {}
func (nothing) Back()                                {}
func (nothing) Ended(recording.Why)                  {}
