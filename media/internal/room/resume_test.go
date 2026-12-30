package room

import (
	"context"
	"io"
	"net"
	"net/url"
	"os"
	"sync"
	"testing"
	"time"

	"github.com/livekit/protocol/auth"
	"github.com/livekit/protocol/livekit"
	lksdk "github.com/livekit/server-sdk-go/v2"
)

// gate is the way to the media server. It can end every connection, and keep the new ones waiting.
type gate struct {
	mu   sync.Mutex
	shut bool
	open []net.Conn
}

func (g *gate) pass(in net.Conn, server string) {
	for {
		g.mu.Lock()
		if !g.shut {
			break
		}
		g.mu.Unlock()
		time.Sleep(10 * time.Millisecond)
	}
	out, err := net.Dial("tcp", server)
	if err != nil {
		g.mu.Unlock()
		in.Close()
		return
	}
	g.open = append(g.open, in, out)
	g.mu.Unlock()
	go func() { _, _ = io.Copy(out, in); out.Close() }()
	_, _ = io.Copy(in, out)
	in.Close()
}

func (g *gate) close() {
	g.mu.Lock()
	defer g.mu.Unlock()
	g.shut = true
	for _, c := range g.open {
		c.Close()
	}
	g.open = nil
}

func (g *gate) letIn() {
	g.mu.Lock()
	defer g.mu.Unlock()
	g.shut = false
}

type outage struct {
	nothing
	lost, back chan struct{}
}

func (o outage) Lost() { o.lost <- struct{}{} }
func (o outage) Back() { o.back <- struct{}{} }

// wordName is an attribute that our server writes in these tests: the recorder and a guest see from it what is new.
const wordName = "word"

// Something changes while the recorder has no connection. When the recorder says that it is back, what it knows of the people is
// of now. tools/test/rooms.sh gives the media server.
func TestThePeopleAreOfNowWhenItIsBack(t *testing.T) {
	address, key, secret := os.Getenv("RESUME_TEST_URL"), os.Getenv("RESUME_TEST_KEY"), os.Getenv("RESUME_TEST_SECRET")
	if address == "" {
		t.Skip("no media server: run bash tools/test/rooms.sh")
	}
	Silence()
	const name = "contract-resume"
	rooms := lksdk.NewRoomServiceClient(address, key, secret)
	if _, err := rooms.CreateRoom(t.Context(), &livekit.CreateRoomRequest{Name: name}); err != nil {
		t.Fatal(err)
	}
	defer rooms.DeleteRoom(context.Background(), &livekit.DeleteRoomRequest{Room: name})
	place := func(identity string, right auth.VideoGrant) string {
		right.RoomJoin, right.Room = true, name
		token, err := auth.NewAccessToken(key, secret).SetIdentity(identity).SetVideoGrant(&right).SetValidFor(time.Minute).ToJWT()
		if err != nil {
			t.Fatal(err)
		}
		return token
	}
	guest, err := lksdk.ConnectToRoomWithToken(address, place("rooms-test-resume", auth.VideoGrant{}), lksdk.NewRoomCallback())
	if err != nil {
		t.Fatal(err)
	}
	defer guest.Disconnect()
	says := func(answer string) {
		t.Helper()
		if _, err := rooms.UpdateParticipant(t.Context(), &livekit.UpdateParticipantRequest{Room: name, Identity: "rooms-test-resume", Attributes: map[string]string{wordName: answer}}); err != nil {
			t.Fatal(err)
		}
	}
	says("yes")

	way, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer way.Close()
	server, err := url.Parse(address)
	if err != nil {
		t.Fatal(err)
	}
	g := &gate{}
	go func() {
		for {
			in, err := way.Accept()
			if err != nil {
				return
			}
			go g.pass(in, server.Host)
		}
	}()
	events := outage{lost: make(chan struct{}, 9), back: make(chan struct{}, 9)}
	own := true
	recorder, err := Connect("ws://"+way.Addr().String())(t.Context(), place("recorder-resume", auth.VideoGrant{Hidden: true, Recorder: true, CanUpdateOwnMetadata: &own}), events)
	if err != nil {
		t.Fatal(err)
	}
	defer recorder.Leave()
	wait := func(what string, happens chan struct{}) {
		t.Helper()
		select {
		case <-happens:
		case <-time.After(20 * time.Second):
			t.Fatalf("not %s", what)
		}
	}
	for _, answer := range []string{"no", "yes", "", "yes", "no"} {
		g.close()
		wait("lost", events.lost)
		says(answer)
		g.letIn()
		wait("back", events.back)
		if people := recorder.(*live).room.GetRemoteParticipants(); len(people) != 1 || people[0].Attributes()[wordName] != answer {
			t.Errorf("it is back and knows %d people, and the word is %q", len(people), answer)
		}
	}
}
