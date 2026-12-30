package recording

import (
	"context"
	"errors"
	"io/fs"
	"path/filepath"
	"sync"
	"time"
)

const (
	mostRunning = 4
	mostKept    = 100              // recordings whose last state can still be read
	keepFailed  = 10 * time.Minute // the list of a recording whose start failed
)

var (
	// ErrBusy says that as many recordings run as may.
	ErrBusy = errors.New("busy")
	// ErrNoSpace says that less is free on the disk than the application wants.
	ErrNoSpace = errors.New("no_space")
	// ErrUnknown says that the recorder does not know this recording: it never began, or the recorder began again since.
	ErrUnknown = errors.New("unknown")
)

// Set holds the recordings of this recorder.
type Set struct {
	Folder  string // each recording has a folder in it
	Connect Connect
	Free    func() (int64, error)
	Log     func(id, act, cause string)

	mu    sync.Mutex
	all   map[string]*entry
	order []string            // the ids, the oldest first
	lists map[string]*Allowed // the last list of each recording whose start failed, for its next start
}

type entry struct {
	*Recording
	entered chan struct{} // closed when it is in the room, or could not enter
	err     error
}

// Start enters a room for a recording. A second call for the same one gives the state of the first, and its token is not used.
func (s *Set) Start(ctx context.Context, id, token string, minFree int64, longest time.Duration) (state State, created bool, err error) {
	s.mu.Lock()
	if e := s.all[id]; e != nil {
		s.mu.Unlock()
		<-e.entered
		if e.err != nil {
			return State{}, false, e.err
		}
		if state = e.State(); state.State == Stopped {
			return state, false, ErrEnded
		}
		return state, false, nil
	}
	e, err := s.make(id, minFree, longest)
	s.mu.Unlock()
	if err != nil {
		return State{}, false, err
	}
	if e.err = e.Enter(ctx, s.Connect, token); e.err != nil {
		s.Log(id, "start", e.err.Error())
		s.drop(id, e.Recording)
	}
	close(e.entered)
	if e.err != nil {
		return State{}, false, e.err
	}
	return e.State(), true, nil
}

func (s *Set) make(id string, minFree int64, longest time.Duration) (*entry, error) {
	if s.running() >= mostRunning {
		return nil, ErrBusy
	}
	if free, err := s.Free(); err != nil || free < minFree {
		return nil, ErrNoSpace
	}
	r, err := New(Options{
		ID: id, Folder: filepath.Join(s.Folder, id), MinFree: minFree, Longest: longest, Free: s.Free,
		Log: func(act, cause string) { s.Log(id, act, cause) },
	})
	if errors.Is(err, fs.ErrExist) {
		return nil, ErrEnded
	} else if err != nil {
		return nil, ErrNoSpace
	}
	if s.all == nil {
		s.all, s.lists = map[string]*entry{}, map[string]*Allowed{}
	}
	if last := s.lists[id]; last != nil {
		r.allowed = *last
		delete(s.lists, id)
	}
	e := &entry{Recording: r, entered: make(chan struct{})}
	s.all[id] = e
	s.order = append(s.order, id)
	for i := 0; len(s.order) > mostKept && i < len(s.order); i++ {
		if old := s.all[s.order[i]]; old.over() {
			delete(s.all, s.order[i])
			s.order = append(s.order[:i], s.order[i+1:]...)
			i--
		}
	}
	return e, nil
}

func (e *entry) over() bool {
	select {
	case <-e.Done():
		return true
	default:
		return false
	}
}

func (s *Set) running() (n int) {
	for _, e := range s.all {
		if !e.over() {
			n++
		}
	}
	return n
}

// drop forgets a recording whose start failed, but not its last list: the highest number of an id counts, also in the next start.
func (s *Set) drop(id string, r *Recording) {
	s.mu.Lock()
	defer s.mu.Unlock()
	r.mu.Lock()
	r.failed = true
	last := r.allowed
	r.mu.Unlock()
	delete(s.all, id)
	s.keep(id, last)
	for i, known := range s.order {
		if known == id {
			s.order = append(s.order[:i], s.order[i+1:]...)
			return
		}
	}
}

// keep holds the last list of a recording whose start failed, for some minutes: it has people.
func (s *Set) keep(id string, last Allowed) {
	kept := &last
	s.lists[id] = kept
	time.AfterFunc(keepFailed, func() {
		s.mu.Lock()
		defer s.mu.Unlock()
		if s.lists[id] == kept {
			delete(s.lists, id)
		}
	})
}

// Get gives a recording that this recorder knows.
func (s *Set) Get(id string) (*Recording, error) {
	s.mu.Lock()
	e := s.all[id]
	s.mu.Unlock()
	if e == nil {
		return nil, ErrUnknown
	}
	<-e.entered
	if e.err != nil {
		return nil, ErrUnknown
	}
	return e.Recording, nil
}

// Allow gives a recording its next list. It does not wait until the recorder is in the room.
func (s *Set) Allow(id string, next Allowed) error {
	for {
		s.mu.Lock()
		e := s.all[id]
		if e == nil {
			if last := s.lists[id]; last != nil && next.Number > last.Number {
				s.keep(id, next)
			}
			s.mu.Unlock()
			return ErrUnknown
		}
		s.mu.Unlock()
		if err := e.Allow(next); !errors.Is(err, ErrUnknown) {
			return err
		}
		// Its start failed at this moment: now the list goes to the next one
	}
}

// Running tells how many recordings are in a room.
func (s *Set) Running() int {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.running()
}

// StopAll ends every recording and waits until everything is written.
func (s *Set) StopAll(why Why) {
	s.mu.Lock()
	entries := make([]*entry, 0, len(s.all))
	for _, e := range s.all {
		entries = append(entries, e)
	}
	s.mu.Unlock()
	var wait sync.WaitGroup
	for _, e := range entries {
		wait.Go(func() {
			<-e.entered
			if e.err == nil {
				e.Stop(why)
			}
		})
	}
	wait.Wait()
}
