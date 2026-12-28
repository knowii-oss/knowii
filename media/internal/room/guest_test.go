package room

import (
	"bytes"
	"context"
	"encoding/base64"
	"net/http"
	"os"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/gorilla/websocket"
	"github.com/livekit/protocol/auth"
	"github.com/livekit/protocol/livekit"
	lksdk "github.com/livekit/server-sdk-go/v2"
	"google.golang.org/protobuf/proto"

	"github.com/knowii-oss/knowii/media/internal/recording"
)

// The place of the recorder may write on itself, and the one of a guest may not. No message to a guest has anything of what the
// recorder writes, and a guest cannot write an answer. tools/test/rooms.sh gives the media server.
func TestAGuestSeesNothingOfTheRecorder(t *testing.T) {
	address, key, secret := os.Getenv("RESUME_TEST_URL"), os.Getenv("RESUME_TEST_KEY"), os.Getenv("RESUME_TEST_SECRET")
	if address == "" {
		t.Skip("no media server: run bash tools/test/rooms.sh")
	}
	Silence()
	const name, guestID, otherID, recorderID = "contract-guest", "rooms-test-looks", "rooms-test-other", "recorder-that-nobody-sees"
	rooms := lksdk.NewRoomServiceClient(address, key, secret)
	if _, err := rooms.CreateRoom(t.Context(), &livekit.CreateRoomRequest{Name: name}); err != nil {
		t.Fatal(err)
	}
	defer rooms.DeleteRoom(context.Background(), &livekit.DeleteRoomRequest{Room: name})
	// The rights are the ones of LiveKitMediaServer::signPlace and signRecorder
	place := func(identity string, writes bool, right auth.VideoGrant) string {
		no := false
		right.RoomJoin, right.Room, right.CanPublishData, right.CanUpdateOwnMetadata = true, name, &no, &writes
		token, err := auth.NewAccessToken(key, secret).SetIdentity(identity).SetVideoGrant(&right).SetValidFor(time.Minute).ToJWT()
		if err != nil {
			t.Fatal(err)
		}
		return token
	}

	// The guest reads the messages themselves, before any library
	door := address + "/rtc?protocol=15&access_token=" + place(guestID, false, auth.VideoGrant{})
	written := base64.URLEncoding.EncodeToString([]byte(`{"` + answerName + `":"yes"}`))
	if socket, answer, err := websocket.DefaultDialer.Dial(door+"&attributes="+written, nil); err == nil {
		socket.Close()
		t.Error("a guest comes in with an answer of its own")
	} else if answer == nil || answer.StatusCode != http.StatusUnauthorized {
		t.Errorf("an answer in the address: %v", err)
	}
	socket, _, err := websocket.DefaultDialer.Dial(door, nil)
	if err != nil {
		t.Fatal(err)
	}
	defer socket.Close()
	messages := make(chan []byte, 999)
	go func() {
		defer close(messages)
		for {
			_, message, err := socket.ReadMessage()
			if err != nil {
				return
			}
			messages <- message
		}
	}()
	var all [][]byte
	until := func(what string, is func(*livekit.SignalResponse) bool) {
		t.Helper()
		end := time.After(10 * time.Second)
		for {
			select {
			case message, open := <-messages:
				var response livekit.SignalResponse
				if !open || proto.Unmarshal(message, &response) != nil {
					t.Fatalf("the messages end before %s", what)
				}
				all = append(all, message)
				if is(&response) {
					return
				}
			case <-end:
				t.Fatalf("the guest does not hear %s", what)
			}
		}
	}
	until("that it is in the room", func(r *livekit.SignalResponse) bool { return r.GetJoin() != nil })
	other, err := lksdk.ConnectToRoomWithToken(address, place(otherID, false, auth.VideoGrant{}), lksdk.NewRoomCallback())
	if err != nil {
		t.Fatal(err)
	}
	defer other.Disconnect()
	// What another guest is told comes after everything that the recorder did before it
	mark := func(answer string) {
		t.Helper()
		if _, err := rooms.UpdateParticipant(t.Context(), &livekit.UpdateParticipantRequest{Room: name, Identity: otherID, Attributes: map[string]string{answerName: answer}}); err != nil {
			t.Fatal(err)
		}
		until("the answer "+answer, func(r *livekit.SignalResponse) bool {
			return slices.ContainsFunc(r.GetUpdate().GetParticipants(), func(p *livekit.ParticipantInfo) bool {
				return p.Identity == otherID && p.Attributes[answerName] == answer
			})
		})
	}
	mark("before")

	events := outage{lost: make(chan struct{}, 9), back: make(chan struct{}, 9)}
	entered, err := Connect(address)(t.Context(), place(recorderID, true, auth.VideoGrant{Hidden: true, Recorder: true}), events)
	if err != nil {
		t.Fatal(err)
	}
	defer entered.Leave()
	recorder := entered.(*live)
	recorder.lost()
	<-events.lost
	recorder.connected()
	select {
	case <-events.back:
	case <-time.After(10 * time.Second):
		t.Fatal("the word of the recorder does not come back")
	}
	recorder.room.LocalParticipant.SetName("a-name-of-the-recorder")
	recorder.room.LocalParticipant.SetMetadata("a-text-of-the-recorder")
	var info *livekit.ParticipantInfo
	for end := time.Now().Add(10 * time.Second); info.GetMetadata() == ""; time.Sleep(50 * time.Millisecond) {
		if info, err = rooms.GetParticipant(t.Context(), &livekit.RoomParticipantIdentity{Room: name, Identity: recorderID}); err != nil || time.Now().After(end) {
			t.Fatalf("the recorder writes nothing: %v", err)
		}
	}
	if info.Attributes[readName] != "1" || info.Name != "a-name-of-the-recorder" {
		t.Fatalf("the recorder wrote %v", info)
	}
	mark("during")

	request, err := proto.Marshal(&livekit.SignalRequest{Message: &livekit.SignalRequest_UpdateMetadata{UpdateMetadata: &livekit.UpdateParticipantMetadata{
		RequestId: 7, Name: "a-guest", Metadata: "a-guest", Attributes: map[string]string{answerName: recording.Yes, readName: "1"},
	}}})
	if err != nil {
		t.Fatal(err)
	}
	if err := socket.WriteMessage(websocket.BinaryMessage, request); err != nil {
		t.Fatal(err)
	}
	until("that it may not write", func(r *livekit.SignalResponse) bool {
		answer := r.GetRequestResponse()
		if answer.GetRequestId() == 7 && answer.Reason != livekit.RequestResponse_NOT_ALLOWED {
			t.Errorf("a guest writes on its own place: %v", answer)
		}
		return answer.GetRequestId() == 7
	})
	guest, err := rooms.GetParticipant(t.Context(), &livekit.RoomParticipantIdentity{Room: name, Identity: guestID})
	if err != nil || guest.Name != "" || guest.Metadata != "" || guest.Attributes[answerName] != "" || guest.Attributes[readName] != "" {
		t.Errorf("a guest wrote on its own place: %v %v", guest, err)
	}
	// Of the two guests, only our server wrote an answer. The recorder does not count itself
	people := recorder.People()
	for _, p := range people {
		if p.ID == recorderID || p.ID == guestID && p.Answer != "" || p.ID == otherID && p.Answer != "during" {
			t.Errorf("the recorder reads %v", p)
		}
	}
	if len(people) != 2 {
		t.Errorf("the recorder sees %v", people)
	}

	entered.Leave()
	mark("after")
	for _, p := range other.GetRemoteParticipants() {
		if p.Identity() != guestID {
			t.Errorf("the library of a guest knows %s", p.Identity())
		}
	}
	for _, message := range all {
		for _, text := range []string{recorderID, info.Sid, info.Name, info.Metadata} {
			if bytes.Contains(message, []byte(text)) {
				t.Errorf("a guest is told %q", text)
			}
		}
		var response livekit.SignalResponse
		if proto.Unmarshal(message, &response) != nil {
			t.Fatal("a message that the test cannot read")
		}
		people := append(response.GetJoin().GetOtherParticipants(), response.GetUpdate().GetParticipants()...)
		for _, p := range people {
			if _, has := p.Attributes[readName]; has || strings.HasPrefix(p.Identity, "recorder") {
				t.Errorf("a guest is told %v", p)
			}
		}
	}
}
