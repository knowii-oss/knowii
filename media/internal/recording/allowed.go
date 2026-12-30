package recording

import (
	"errors"
	"maps"
	"slices"

	"github.com/knowii-oss/knowii/media/internal/track"
)

// Our server says who may be stored, in a list that is always whole. A recording begins with an empty one. Who is not in the list is
// not stored: no answer yet, a no, a new connection of somebody who said yes. The application has every answer, and a list has no no.

var (
	// ErrNewer says that a list with a higher number counts already.
	ErrNewer = errors.New("newer")
	// ErrNumber says that this number belongs to another list.
	ErrNumber = errors.New("number")
	// ErrOld says that the recorder does not have the list yet that the application began with.
	ErrOld = errors.New("list")
)

// Allow is what may be stored of one connection. A shared screen and its sound are named one by one: a permission never goes over to
// the next screen.
type Allow struct {
	Person     string
	Microphone bool
	Camera     bool
	Screens    []string // the ids of the offers
}

// Allowed is the list, by the session of each connection. The highest number counts, in whatever order the lists come.
type Allowed struct {
	Number int64
	People map[string]Allow
}

func (a Allowed) may(p Person, o Offer) bool {
	one, here := a.People[p.Session]
	if !here || one.Person != p.ID {
		return false
	}
	switch o.Kind {
	case track.Microphone:
		return one.Microphone
	case track.Camera:
		return one.Camera
	}
	return slices.Contains(one.Screens, o.ID)
}

// same says whether two lists allow the same. The order of the shared screens says nothing.
func (a Allowed) same(b Allowed) bool {
	return maps.EqualFunc(a.People, b.People, func(x, y Allow) bool {
		return x.Person == y.Person && x.Microphone == y.Microphone && x.Camera == y.Camera &&
			slices.Equal(slices.Sorted(slices.Values(x.Screens)), slices.Sorted(slices.Values(y.Screens)))
	})
}

// Allow takes the next list. When it returns, also with an error, the list that counts is in force: nothing of anybody else is stored,
// and their files are closed. It is not a question of the application: only State keeps a recording alive.
func (r *Recording) Allow(next Allowed) (err error) {
	r.mu.Lock()
	switch {
	case r.failed:
		err = ErrUnknown // the set has its last list, for the next start
	case r.phase == stopping || r.phase == Stopped:
		err = ErrEnded
		if !r.entered && next.Number > r.allowed.Number {
			r.allowed = next // the room ended while the recorder came in: the next start of this recording begins with it
		}
	case next.Number < r.allowed.Number:
		err = ErrNewer
	case next.Number == r.allowed.Number && !next.same(r.allowed):
		err = ErrNumber
	default:
		r.allowed = next
	}
	r.mu.Unlock()
	r.Changed()
	return err
}
