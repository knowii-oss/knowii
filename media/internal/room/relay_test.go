package room

import (
	"net"
	"os"
	"strings"
	"testing"

	"github.com/gorilla/websocket"
	"github.com/livekit/protocol/livekit"
	"github.com/pion/turn/v5"
	"google.golang.org/protobuf/proto"
)

// The recorder and the application share a network with the media server, and the relay of the media server sends packets for its
// guests. So the relay must refuse every address inside. tools/test/rooms.sh gives a place in a room and the addresses.
func TestTheRelayLeadsToNoAddressInside(t *testing.T) {
	place, relay, inside := os.Getenv("RELAY_TEST_PLACE"), os.Getenv("RELAY_TEST_ADDRESS"), strings.Fields(os.Getenv("RELAY_TEST_INSIDE"))
	if place == "" {
		t.Skip("no media server: run bash tools/test/rooms.sh")
	}
	socket, _, err := websocket.DefaultDialer.Dial(place, nil)
	if err != nil {
		t.Fatal(err)
	}
	defer socket.Close()
	_, message, err := socket.ReadMessage()
	var first livekit.SignalResponse
	if err != nil || proto.Unmarshal(message, &first) != nil || len(first.GetJoin().GetIceServers()) == 0 {
		t.Fatalf("the guest gets no relay: %v", err)
	}
	guest := first.GetJoin().GetIceServers()[0]

	client := func() *turn.Client {
		connection, err := net.ListenPacket("udp4", ":0")
		if err != nil {
			t.Fatal(err)
		}
		c, err := turn.NewClient(&turn.ClientConfig{TURNServerAddr: relay, STUNServerAddr: relay, Username: guest.Username, Password: guest.Credential, Conn: connection})
		if err != nil || c.Listen() != nil {
			t.Fatal(err)
		}
		t.Cleanup(func() { c.Close(); connection.Close() })
		return c
	}
	c := client()
	out, err := c.Allocate()
	if err != nil {
		t.Fatalf("the relay does not work: %v", err)
	}
	defer out.Close()
	// Without this one, a relay that refuses everybody would pass. Nothing is sent to it
	if err := c.CreatePermission(&net.UDPAddr{IP: net.IPv4(1, 1, 1, 1), Port: 9}); err != nil {
		t.Fatalf("the relay refuses an address outside: %v", err)
	}
	if len(inside) < 4 {
		t.Fatalf("too few addresses inside: %v", inside)
	}
	for _, address := range append(inside, "127.0.0.1", "0.0.0.0", "10.0.0.1", "192.168.0.1", "169.254.169.254") {
		if err := c.CreatePermission(&net.UDPAddr{IP: net.ParseIP(address), Port: 8090}); err == nil {
			t.Errorf("the relay leads to %s", address)
		}
	}
	if _, err := client().AllocateTCP(); err == nil {
		t.Error("the relay opens connections")
	}
}
