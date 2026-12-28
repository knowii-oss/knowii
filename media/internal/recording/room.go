package recording

import (
	"context"
	"errors"

	"github.com/knowii-oss/knowii/media/internal/track"
)

// This file is all that the recorder knows of a live room. The package room holds the one implementation, a test holds another one.

// Yes is the only answer of a person that lets the recorder store something. Our server writes it on the connection of the person.
// Everything else is a no: no answer yet, an empty one, another word.
const Yes = "yes"

// Connect enters a room with a token that is ready to use.
type Connect func(ctx context.Context, token string, events Events) (Room, error)

var (
	// ErrRefused says that the room does not take the token, or is not there.
	ErrRefused = errors.New("refused")
	// ErrUnreachable says that the media server does not answer.
	ErrUnreachable = errors.New("unreachable")
)

// Room is the live room, seen from the recorder.
type Room interface {
	// People gives everybody who is connected now.
	People() []Person
	// Want asks for the packets of an offer, or ends that. The same wish twice does nothing.
	Want(session, offer string, yes bool)
	Leave()
}

// Person is one connection of somebody. A person who connects again gets a new session, and has to have an answer again.
type Person struct {
	Session string
	ID      string
	Answer  string
	Offers  []Offer
}

// Offer is a microphone, a camera or a shared screen that a person has open.
type Offer struct {
	ID    string
	Kind  track.Kind
	Muted bool
}

// Media is what the room says about the packets of an offer.
type Media struct {
	Session string
	Offer   string
	MIME    string
	Rate    uint32
	// AskPicture asks the sender for a full picture.
	AskPicture func()
}

// Events is what the room tells the recorder. The calls can come from several goroutines.
type Events interface {
	// Changed says that People gives something else now.
	Changed()
	// Begin says that the packets of an offer come.
	Begin(Media) Sink
	// Speaking gives the sessions that speak now.
	Speaking(sessions []string)
	// Lost says that the connection to the media server went away: what People gives can be old.
	Lost()
	// Back says that it came again, and that People gives the answers of now.
	Back()
	// Ended says that the recorder is out of the room and does not come back by itself.
	Ended(why Why)
}

// Sink takes the packets of one offer. None of its calls gives an error: what is wrong in one track stays there.
type Sink interface {
	Push(track.Packet)
	// Report says that the sample rtp belongs to the moment sent, in nanoseconds on the clock of the person.
	Report(rtp uint32, sent int64)
	End()
}
