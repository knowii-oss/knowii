package film

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"sync"
)

// Phase is where a film is.
type Phase string

const (
	Making Phase = "making"
	Done   Phase = "done"
	Failed Phase = "failed"
)

// State is what the application sees. It has no name of a person. The numbers of the result are there when the film is done.
type State struct {
	State  Phase  `json:"state"`
	Order  string `json:"order"`          // the sum of the order that it is about: an answer about an earlier order is not taken for this one
	Code   string `json:"code,omitempty"` // why it failed: disk, broken or empty
	DoneMs int64  `json:"done_ms"`
	Length int64  `json:"length_ms"`
	*Result
}

// ErrUnknown says that this program knows nothing about a film: it never had its order, it was stopped, or the program began again.
// ErrNoSpace says that less space is free than the order wants.
var (
	ErrUnknown = errors.New("unknown")
	ErrNoSpace = errors.New("space")
)

// ErrMissing says that a file of an order is not there.
var ErrMissing = errors.New("file")

// BusyError says which film is made now: there is one at a time.
type BusyError struct{ Name string }

func (e BusyError) Error() string { return "busy" }

// Films takes the orders. It makes one film at a time, and forgets everything but the pieces when the program ends.
type Films struct {
	Maker *Maker
	Log   func(film, act, cause string, why Failure) // never gets a name of a person or of a file

	asking sync.Mutex // one order or one stop at a time
	mu     sync.Mutex
	now    *job
}

type job struct {
	name, sum string
	cancel    context.CancelFunc
	over      chan struct{}
	state     State
}

func (j *job) isOver() bool {
	select {
	case <-j.over:
		return true
	default:
		return false
	}
}

// Start begins a film. The same order changes nothing, and gives a film that is done already. Another order for the same film ends the work
// on the first one before it begins. created is true when something begins.
func (f *Films) Start(name string, order Order) (state State, created bool, err error) {
	if !folderPattern.MatchString(name) {
		return state, false, ErrField
	}
	if err := order.Check(); err != nil {
		return state, false, err
	}
	f.asking.Lock()
	defer f.asking.Unlock()
	sum := order.sum()
	if now := f.job(); now != nil && !now.isOver() {
		if now.name != name {
			return state, false, BusyError{now.name}
		}
		if now.sum == sum {
			state, err = f.Get(name)
			return state, false, err
		}
		f.end(now)
	}
	if d, ok := f.Maker.made(name); ok && d.Order == sum {
		return State{State: Done, Order: sum, DoneMs: d.LengthMs, Length: d.LengthMs, Result: &d.Result}, false, nil
	}
	for _, r := range order.Recordings {
		for _, one := range r.Files {
			file := filepath.Join(r.Folder, one.Name)
			if !filepath.IsLocal(file) { // Check has the patterns of both names. This is the last look before the disk
				return state, false, ErrField
			}
			if info, err := os.Lstat(filepath.Join(f.Maker.Recordings, file)); err != nil || !info.Mode().IsRegular() {
				return state, false, ErrMissing
			}
		}
	}
	if free, err := f.Maker.Free(); err != nil || free < order.MinFree {
		_ = empty(filepath.Join(f.Maker.Films, name), func(string) bool { return false }) // its own pieces can be what holds the space
		return state, false, ErrNoSpace
	}
	ctx, cancel := context.WithCancel(context.Background())
	j := &job{name: name, sum: sum, cancel: cancel, over: make(chan struct{}), state: State{State: Making, Order: sum}}
	f.mu.Lock()
	f.now = j
	f.mu.Unlock()
	f.Log(name, "start", "", Failure{})
	state = j.state // before the work writes it
	go f.work(ctx, j, order)
	return state, true, nil
}

func (f *Films) work(ctx context.Context, j *job, order Order) {
	defer close(j.over)
	defer j.cancel()
	f.Maker.left = func(film string, why Failure) { f.Log(film, "left out", "", why) } // one work at a time
	result, err := f.Maker.make(ctx, j.name, order, func(done, length int64) {
		f.mu.Lock()
		defer f.mu.Unlock()
		j.state.DoneMs, j.state.Length = done, length
	})
	f.mu.Lock()
	switch cause := cause(err); {
	case err == nil:
		j.state = State{State: Done, Order: j.sum, DoneMs: result.LengthMs, Length: result.LengthMs, Result: &result}
	case ctx.Err() != nil:
		j.state = State{} // it was stopped, and nobody asks for it again
	default:
		j.state.State, j.state.Code = Failed, cause
	}
	state := j.state
	f.mu.Unlock()
	switch state.State {
	case Done:
		f.Log(j.name, "done", fmt.Sprintf("%d ms, %d bytes, %d ms missing", result.LengthMs, result.Bytes, result.MissingMs), Failure{})
	case Failed:
		f.Log(j.name, "failed", state.Code, why(err, order))
	default:
		f.Log(j.name, "stopped", "", Failure{})
	}
}

func (f *Films) job() *job {
	f.mu.Lock()
	defer f.mu.Unlock()
	return f.now
}

// end stops a film and waits until nothing works on it any more.
func (f *Films) end(j *job) {
	j.cancel()
	<-j.over
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.now == j {
		f.now = nil
	}
}

// Get says how a film is.
func (f *Films) Get(name string) (State, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.now != nil && f.now.name == name && f.now.state.State != "" {
		return f.now.state, nil
	}
	if folderPattern.MatchString(name) {
		if d, ok := f.Maker.made(name); ok {
			return State{State: Done, Order: d.Order, DoneMs: d.LengthMs, Length: d.LengthMs, Result: &d.Result}, nil
		}
	}
	return State{}, ErrUnknown
}

// Stop ends the work on a film. After it nothing writes in its folder. The pieces stay for the next order.
func (f *Films) Stop(name string) {
	f.asking.Lock()
	defer f.asking.Unlock()
	if now := f.job(); now != nil && now.name == name {
		f.end(now)
	}
}

// StopAll is for the end of the program.
func (f *Films) StopAll() {
	if now := f.job(); now != nil {
		f.Stop(now.name)
	}
}

// Busy gives the name of the film that is made now.
func (f *Films) Busy() string {
	if now := f.job(); now != nil && !now.isOver() {
		return now.name
	}
	return ""
}
