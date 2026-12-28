package room

import (
	"errors"
	"go/parser"
	"go/token"
	"io/fs"
	"log"
	"net"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"testing"
	"time"

	"github.com/gorilla/websocket"
	lksdk "github.com/livekit/server-sdk-go/v2"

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
			case strings.HasSuffix(path, "_test.go") && strings.Contains(path, "internal/room/"): // guests, and the types of its calls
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
	// The library writes to this log when it may speak, also the names of people
	var written strings.Builder
	log.SetOutput(&written)
	defer log.SetOutput(os.Stderr)
	Silence()
	begin := time.Now()
	room, err := Connect("ws://127.0.0.1:1")(t.Context(), "token", nothing{})
	if room != nil || !errors.Is(err, recording.ErrUnreachable) || time.Since(begin) > enterFor+time.Second {
		t.Errorf("%v %v after %s", room, err, time.Since(begin))
	}
	if written.Len() != 0 {
		t.Errorf("the library writes to the log: %s", written.String())
	}
}

// A no comes through the same connection as everything else. When that one goes silent, the recorder must know it in seconds.
func TestASilentConnectionIsNoticed(t *testing.T) {
	server, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer server.Close()
	Connect("ws://" + server.Addr().String())
	connection, err := websocket.DefaultDialer.NetDialContext(t.Context(), "tcp", server.Addr().String())
	if err != nil {
		t.Fatal(err)
	}
	defer connection.Close()
	raw, err := connection.(*net.TCPConn).SyscallConn()
	if err != nil {
		t.Fatal(err)
	}
	option := func(level, name int) (value int) {
		if err := raw.Control(func(fd uintptr) { value, err = syscall.GetsockoptInt(int(fd), level, name) }); err != nil {
			t.Fatal(err)
		}
		return value
	}
	idle, every := option(syscall.IPPROTO_TCP, syscall.TCP_KEEPIDLE), option(syscall.IPPROTO_TCP, syscall.TCP_KEEPINTVL)
	count, limit := option(syscall.IPPROTO_TCP, syscall.TCP_KEEPCNT), option(syscall.IPPROTO_TCP, tcpUserTimeout)
	if option(syscall.SOL_SOCKET, syscall.SO_KEEPALIVE) == 0 || idle+every*count > 5 || limit < 1000 || limit > 5000 {
		t.Errorf("a silent connection ends after %d s and %d times %d s, or after %d ms", idle, count, every, limit)
	}
}

type heard struct {
	nothing
	lost, back int
}

func (h *heard) Lost() { h.lost++ }
func (h *heard) Back() { h.back++ }

// The recording hears every change that the library tells.
func TestWhatTheLibraryTellsIsPassedOn(t *testing.T) {
	l := &live{events: nothing{}, look: make(chan struct{}, 1), gone: make(chan struct{})}
	c := l.callback()
	for name, tell := range map[string]func(){
		"a new track":           func() { c.OnTrackPublished(nil, nil) },
		"a track that is gone":  func() { c.OnTrackUnpublished(nil, nil) },
		"another answer":        func() { c.OnAttributesChanged(nil, nil) },
		"a microphone goes off": func() { c.OnTrackMuted(nil, nil) },
		"a microphone goes on":  func() { c.OnTrackUnmuted(nil, nil) },
		"somebody comes":        func() { c.OnParticipantConnected(nil) },
		"somebody goes":         func() { c.OnParticipantDisconnected(nil) },
	} {
		tell()
		select {
		case <-l.look:
		default:
			t.Errorf("nobody looks again: %s", name)
		}
	}
}

// The library says that it is connected before it has read the answers again. Only the word that comes back after them counts.
func TestTheConnectionIsBackWhenTheAnswersAreRead(t *testing.T) {
	events, written := &heard{}, ""
	l := &live{events: events, look: make(chan struct{}, 1), gone: make(chan struct{}), write: func(word string) { written = word }}
	c := l.callback()
	comes := func(word string) { c.OnAttributesChanged(map[string]string{readName: word}, &lksdk.LocalParticipant{}) }
	is := func(what string, lost, back int) {
		t.Helper()
		if events.lost != lost || events.back != back {
			t.Errorf("%s: lost %d times, back %d times", what, events.lost, events.back)
		}
	}
	c.OnReconnecting()
	is("the connection goes", 1, 0)
	comes("")
	comes("1")
	is("a word of before", 1, 0)
	c.OnReconnected()
	is("the library is connected", 1, 0)
	first := written
	c.OnSignalReconnecting()
	comes(first)
	is("the word of a connection that went away again", 2, 0)
	c.OnReconnected()
	comes(first)
	is("the same word later", 2, 0)
	c.OnAttributesChanged(map[string]string{readName: written}, &lksdk.RemoteParticipant{})
	is("somebody else has the word", 2, 0)
	comes(written)
	comes(written)
	is("the word", 2, 1)
}

type nothing struct{}

func (nothing) Changed()                             {}
func (nothing) Begin(recording.Media) recording.Sink { return nil }
func (nothing) Speaking([]string)                    {}
func (nothing) Lost()                                {}
func (nothing) Back()                                {}
func (nothing) Ended(recording.Why)                  {}
