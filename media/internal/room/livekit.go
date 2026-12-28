// Package room enters a live room of the media server. This is the only file that knows the library of LiveKit: a test holds that.
// It gives our own types to the rest, so another media server needs another file here and nothing else.
package room

import (
	"context"
	"net"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"

	"github.com/gorilla/websocket"
	"github.com/livekit/protocol/livekit"
	"github.com/livekit/protocol/logger"
	lksdk "github.com/livekit/server-sdk-go/v2"
	"github.com/pion/rtcp"
	"github.com/pion/webrtc/v4"

	"github.com/knowii-oss/knowii/media/internal/recording"
	"github.com/knowii-oss/knowii/media/internal/track"
)

const (
	enterFor = 8 * time.Second

	// answerName is the attribute in which our server writes the answer of a person. The application has the same name.
	answerName = "recorded"

	// readName is an attribute of the recorder itself, see heard. Nobody in the room sees it.
	readName = "read"
)

var kinds = map[livekit.TrackSource]track.Kind{
	livekit.TrackSource_MICROPHONE:         track.Microphone,
	livekit.TrackSource_CAMERA:             track.Camera,
	livekit.TrackSource_SCREEN_SHARE:       track.Screen,
	livekit.TrackSource_SCREEN_SHARE_AUDIO: track.ScreenSound,
}

// The library never asks whether the media server is still there. Without this, a connection that goes silent looks healthy for
// minutes, and a no does not come through. The system asks each second, and ends the connection after noticeWithin.
const (
	noticeWithin   = 5 * time.Second
	tcpUserTimeout = 0x12 // TCP_USER_TIMEOUT of Linux: also when something of ours waits for an answer
)

var dialer = &net.Dialer{
	KeepAliveConfig: net.KeepAliveConfig{Enable: true, Idle: time.Second, Interval: time.Second, Count: 4},
	Control: func(_, _ string, c syscall.RawConn) (err error) {
		if failed := c.Control(func(fd uintptr) {
			err = syscall.SetsockoptInt(int(fd), syscall.IPPROTO_TCP, tcpUserTimeout, int(noticeWithin.Milliseconds()))
		}); failed != nil {
			return failed
		}
		return err
	},
}

// Silence takes the voice of the library, which writes the names of people to the log.
func Silence() { lksdk.SetLogger(logger.GetDiscardLogger()) }

type live struct {
	room   *lksdk.Room
	events recording.Events
	look   chan struct{} // somebody changed
	gone   chan struct{}
	leave  sync.Once
	write  func(word string) // puts readName on the place of the recorder

	turn sync.Mutex // the connection goes and comes, one after the other
	word int
	want string // the word that brings the connection back. Empty: none does

	mu    sync.Mutex
	wants map[*lksdk.RemoteTrackPublication]bool
}

// Connect gives the way into the rooms of one media server.
func Connect(url string) recording.Connect {
	websocket.DefaultDialer.NetDialContext = dialer.DialContext // the one that the library uses
	return func(ctx context.Context, token string, events recording.Events) (recording.Room, error) {
		l := &live{events: events, look: make(chan struct{}, 1), gone: make(chan struct{}), wants: map[*lksdk.RemoteTrackPublication]bool{}}
		l.room = lksdk.NewRoom(l.callback())
		l.write = func(word string) { l.room.LocalParticipant.SetAttributes(map[string]string{readName: word}) }
		// A caller that goes away does not stop it: the application asks again and finds the recorder in the room.
		ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), enterFor)
		defer cancel()
		err := l.room.JoinWithContextAndToken(ctx, url, token,
			lksdk.WithAutoSubscribe(false),
			lksdk.WithDisableTURN(),
			lksdk.WithDisableRegionDiscovery(),
			lksdk.WithLogger(logger.GetDiscardLogger()),
		)
		if err != nil {
			l.close()
			return nil, cause(err)
		}
		go l.watch()
		return l, nil
	}
}

// cause gives one of our two errors. The text of the library stays here: it can hold a name.
func cause(err error) error {
	if text := err.Error(); strings.HasPrefix(text, "unauthorized") || text == "not found" {
		return recording.ErrRefused
	}
	return recording.ErrUnreachable
}

func (l *live) callback() *lksdk.RoomCallback {
	c := lksdk.NewRoomCallback()
	c.OnTrackPublished = func(*lksdk.RemoteTrackPublication, *lksdk.RemoteParticipant) { l.changed() }
	c.OnTrackUnpublished = func(*lksdk.RemoteTrackPublication, *lksdk.RemoteParticipant) { l.changed() }
	c.OnAttributesChanged = func(changed map[string]string, p lksdk.Participant) {
		if _, own := p.(*lksdk.LocalParticipant); own {
			l.heard(changed[readName])
			return
		}
		l.changed()
	}
	c.OnTrackMuted = func(lksdk.TrackPublication, lksdk.Participant) { l.changed() }
	c.OnTrackUnmuted = func(lksdk.TrackPublication, lksdk.Participant) { l.changed() }
	c.OnParticipantConnected = func(*lksdk.RemoteParticipant) { l.changed() }
	c.OnParticipantDisconnected = func(*lksdk.RemoteParticipant) { l.changed() }
	c.OnTrackSubscribed = l.subscribed
	c.OnActiveSpeakersChanged = func(people []lksdk.Participant) {
		sessions := make([]string, 0, len(people))
		for _, p := range people {
			sessions = append(sessions, p.SID())
		}
		l.events.Speaking(sessions)
	}
	c.OnReconnecting = l.lost
	c.OnSignalReconnecting = l.lost
	c.OnReconnected = l.connected
	c.OnDisconnected = func() {
		why := recording.Connection
		switch l.room.DisconnectReason() {
		case livekit.DisconnectReason_ROOM_CLOSED, livekit.DisconnectReason_ROOM_DELETED, livekit.DisconnectReason_PARTICIPANT_REMOVED:
			why = recording.RoomEnded
		}
		l.close()
		l.events.Ended(why)
	}
	return c
}

func (l *live) lost() {
	l.turn.Lock()
	defer l.turn.Unlock()
	l.want = "" // one that is on its way comes from the connection of before
	l.events.Lost()
}

// connected does not say that the answers are known. The library calls it before it has read them again, and it says nothing when
// they did not change. So the recorder writes a word on its own place. The media server sends all the people first, and then this
// word, on the same connection.
func (l *live) connected() {
	l.turn.Lock()
	l.word++
	word := strconv.Itoa(l.word)
	l.want = word
	l.turn.Unlock()
	l.write(word)
}

// heard gets the word back: every answer from before it is read now.
func (l *live) heard(word string) {
	l.turn.Lock()
	defer l.turn.Unlock()
	if word != "" && word == l.want {
		l.want = ""
		l.events.Back()
	}
}

// changed only leaves a word: the library calls it while it holds locks of its own.
func (l *live) changed() {
	select {
	case l.look <- struct{}{}:
	default:
	}
}

func (l *live) watch() {
	for {
		select {
		case <-l.gone:
			return
		case <-l.look:
			l.events.Changed()
		}
	}
}

func (l *live) close() { l.leave.Do(func() { close(l.gone) }) }

// Leave goes out of the room.
func (l *live) Leave() {
	l.close()
	l.room.Disconnect()
}

// People gives everybody in the room. The media server does not show the recorder, and the library does not count it.
func (l *live) People() []recording.Person {
	var people []recording.Person
	here := map[*lksdk.RemoteTrackPublication]bool{}
	for _, p := range l.room.GetRemoteParticipants() {
		person := recording.Person{Session: p.SID(), ID: p.Identity(), Answer: p.Attributes()[answerName]}
		for _, t := range p.TrackPublications() {
			pub, ok := t.(*lksdk.RemoteTrackPublication)
			if !ok {
				continue
			}
			here[pub] = true
			if kind, known := kinds[pub.Source()]; known {
				person.Offers = append(person.Offers, recording.Offer{ID: pub.SID(), Kind: kind, Muted: pub.IsMuted()})
			}
		}
		people = append(people, person)
	}
	l.mu.Lock()
	defer l.mu.Unlock()
	for pub := range l.wants {
		if !here[pub] {
			delete(l.wants, pub)
		}
	}
	return people
}

// Want asks for a track, or gives it back. After a new connection the library has new objects, so everything is asked again.
func (l *live) Want(session, offer string, yes bool) {
	p := l.room.GetParticipantBySID(session)
	if p == nil {
		return
	}
	for _, t := range p.TrackPublications() {
		pub, ok := t.(*lksdk.RemoteTrackPublication)
		if !ok || pub.SID() != offer {
			continue
		}
		l.mu.Lock()
		same := l.wants[pub] == yes
		l.wants[pub] = yes
		l.mu.Unlock()
		if same {
			return
		}
		if yes && pub.Kind() == lksdk.TrackKindVideo { // before the first picture: no file in the small size
			_ = pub.SetVideoQuality(livekit.VideoQuality_HIGH)
		}
		if pub.SetSubscribed(yes) != nil { // the connection is away: the next look asks again
			l.mu.Lock()
			l.wants[pub] = !yes
			l.mu.Unlock()
		}
		return
	}
}

func (l *live) subscribed(remote *webrtc.TrackRemote, pub *lksdk.RemoteTrackPublication, p *lksdk.RemoteParticipant) {
	media := recording.Media{
		Session: p.SID(), Offer: pub.SID(), MIME: remote.Codec().MimeType, Rate: remote.Codec().ClockRate,
		AskPicture: func() { p.WritePLI(remote.SSRC()) },
	}
	go func() {
		sink := l.events.Begin(media)
		defer sink.End()
		pub.OnRTCP(func(packet rtcp.Packet) {
			if r, ok := packet.(*rtcp.SenderReport); ok && r.SSRC == uint32(remote.SSRC()) {
				sink.Report(r.RTPTime, nanoseconds(r.NTPTime))
			}
		})
		if pub.Kind() == lksdk.TrackKindVideo {
			_ = pub.SetVideoQuality(livekit.VideoQuality_HIGH)
		}
		for {
			packet, _, err := remote.ReadRTP()
			if err != nil {
				return
			}
			sink.Push(track.Packet{Sequence: packet.SequenceNumber, Timestamp: packet.Timestamp, Marker: packet.Marker, Payload: packet.Payload})
		}
	}()
}

// nanoseconds brings the time of a report (seconds since 1900, and parts of one in 32 bits) to nanoseconds since 1970.
func nanoseconds(ntp uint64) int64 {
	const from1900 = 2208988800
	return (int64(ntp>>32)-from1900)*int64(time.Second) + int64((ntp&0xFFFFFFFF)*uint64(time.Second)>>32)
}
