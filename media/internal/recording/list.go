package recording

import (
	"encoding/json"
	"os"
	"path/filepath"
	"sync"
	"time"

	"github.com/knowii-oss/knowii/media/internal/codec"
	"github.com/knowii-oss/knowii/media/internal/track"
)

// ListVersion is the version of list.jsonl. A new field or a new type keeps it. Another meaning is a new version. The page
// documentation/architecture/recorder.md describes the list, and the application reads it with RecordingList.
const ListVersion = 1

// ListName is the file beside the parts that says what they are: one JSON object on each line, only added to.
const ListName = "list.jsonl"

// Why says why a recording stopped.
type Why string

const (
	Asked      Why = "asked"
	RoomEnded  Why = "room_ended"
	Connection Why = "connection"
	DiskFull   Why = "disk"
	WriteError Why = "write"
	TooLong    Why = "too_long"
	NotAsked   Why = "not_asked"
	Shutdown   Why = "shutdown"
)

// The lines of the list. No line says that a person said no, came or left. All times are milliseconds since the start.
type (
	startLine struct {
		Type      string `json:"type"`
		Version   int    `json:"version"`
		Recording string `json:"recording"`
		StartedAt string `json:"started_at"`
	}
	trackLine struct {
		Type   string     `json:"type"`
		Track  string     `json:"track"`
		Person string     `json:"person"`
		Kind   track.Kind `json:"kind"`
		At     int64      `json:"at"`
		List   int64      `json:"list"` // the number of the list of our server that allowed it
	}
	fileLine struct {
		Type   string     `json:"type"`
		File   string     `json:"file"`
		Track  string     `json:"track"`
		Codec  codec.Name `json:"codec"`
		Width  int        `json:"width,omitempty"`
		Height int        `json:"height,omitempty"`
		From   int64      `json:"from"`
	}
	fileEndLine struct {
		Type  string `json:"type"`
		File  string `json:"file"`
		From  int64  `json:"from"`
		To    int64  `json:"to"`
		Bytes int64  `json:"bytes"`
	}
	storedLine struct {
		Type  string       `json:"type"`
		At    int64        `json:"at"`
		Files []storedFile `json:"files"`
	}
	storedFile struct {
		File  string `json:"file"`
		To    int64  `json:"to"`
		Bytes int64  `json:"bytes"`
	}
	switchLine struct { // off, on
		Type  string `json:"type"`
		Track string `json:"track"`
		At    int64  `json:"at"`
	}
	speakingLine struct {
		Type   string   `json:"type"`
		At     int64    `json:"at"`
		People []string `json:"people"`
	}
	leftOutLine struct {
		Type string `json:"type"`
		At   int64  `json:"at"`
	}
	gapLine struct {
		Type string `json:"type"`
		From int64  `json:"from"`
		To   int64  `json:"to"`
	}
	refusedLine struct {
		Type   string     `json:"type"`
		Person string     `json:"person"`
		Kind   track.Kind `json:"kind"`
		Cause  string     `json:"cause"`
		At     int64      `json:"at"`
	}
	trackEndLine struct {
		Type  string `json:"type"`
		Track string `json:"track"`
		At    int64  `json:"at"`
		track.Stats
	}
	stopLine struct {
		Type string `json:"type"`
		At   int64  `json:"at"`
		Why  Why    `json:"why"`
	}
)

// list writes the lines. Its lock is the last one that anybody takes.
type list struct {
	mu     sync.Mutex
	closed bool // a line that comes after the last one is dropped
	file   *os.File
	failed func(error)
}

func newList(folder, recording string, start time.Time, failed func(error)) (*list, error) {
	file, err := os.OpenFile(filepath.Join(folder, ListName), os.O_CREATE|os.O_EXCL|os.O_WRONLY|os.O_APPEND, 0o640)
	if err != nil {
		return nil, err
	}
	l := &list{file: file, failed: failed}
	l.add(startLine{"start", ListVersion, recording, start.UTC().Format("2006-01-02T15:04:05.000Z")})
	return l, nil
}

func (l *list) add(line any) {
	b, err := json.Marshal(line)
	l.mu.Lock()
	defer l.mu.Unlock()
	if l.closed {
		return
	}
	if err == nil {
		_, err = l.file.Write(append(b, '\n'))
	}
	if err != nil {
		l.failed(err)
	}
}

func (l *list) sync() error { return l.file.Sync() }

func (l *list) close() error {
	l.mu.Lock()
	defer l.mu.Unlock()
	l.closed = true
	err := l.file.Sync()
	if closed := l.file.Close(); err == nil {
		err = closed
	}
	return err
}
