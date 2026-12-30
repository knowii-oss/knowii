// Package film makes the film of a recorded session (#1939) from the files of the recorder: who is seen when, one sound, one MP4.
//
// The application decides who is in the film. Its order names each file and says until when it counts. This package opens no other
// file and looks into no folder, so somebody who is not in the order cannot be in the film. Inside the order it decides who is seen
// when. The page documentation/architecture/film-maker.md has the contract.
package film

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"regexp"
	"strings"
	"unicode/utf8"

	"github.com/knowii-oss/knowii/media/internal/codec"
	"github.com/knowii-oss/knowii/media/internal/track"
)

// OrderVersion is the version of the order. Another meaning of a field, or a new field, is a new version.
const OrderVersion = 1

const (
	fps    = 15 // pictures in a second of the film
	second = 1000

	longestRecording = 24 * 3600 * second
	mostRecordings   = 20
	mostPeople       = 500
	mostFiles        = 5000
	mostOffs         = 20000
	longestName      = 1000 // bytes: 200 letters of any script, with their marks
	longestLetters   = 32   // bytes
	largestSide      = 8192 // as in the recorder
)

// ErrField says that something in an order cannot be. ErrVersion says that it is an order of another version.
var (
	ErrField   = errors.New("field")
	ErrVersion = errors.New("version")
)

var (
	folderPattern = regexp.MustCompile(`^[a-z0-9]{10,40}$`)
	filePattern   = regexp.MustCompile(`^(t[0-9]{1,6})-([0-9]{1,6})\.mkv$`)
	keyPattern    = regexp.MustCompile(`^[A-Za-z0-9_-]{1,64}$`)
)

// Order is what the application asks for. All times are milliseconds since the start of the recording.
type Order struct {
	Version    int         `json:"version"`
	MinFree    int64       `json:"min_free_bytes"`
	Width      int         `json:"width"`
	Height     int         `json:"height"`
	People     []Person    `json:"people"`
	Recordings []Recording `json:"recordings"`
}

// Person is somebody who is in the film, with the name of today and the letters of their avatar.
type Person struct {
	Key     string `json:"key"`
	Name    string `json:"name"`
	Letters string `json:"letters"`
}

// Recording is one recording of the session. They follow each other in the film.
type Recording struct {
	Folder string `json:"folder"`
	End    int64  `json:"end_ms"`
	Files  []File `json:"files"`
}

// File is one file of the recorder, and the part of it that may be used. Off says when a microphone or a camera was off.
type File struct {
	Name   string     `json:"file"`
	Person string     `json:"person"`
	Kind   track.Kind `json:"kind"`
	Codec  codec.Name `json:"codec"`
	Width  int        `json:"width,omitempty"`
	Height int        `json:"height,omitempty"`
	From   int64      `json:"from_ms"`
	To     int64      `json:"to_ms"`
	Off    [][]int64  `json:"off"`
}

// track is the name of the track of a file: t3 for t3-2.mkv. A new size of the picture begins a new file of the same track.
func (f File) track() string { return strings.SplitN(f.Name, "-", 2)[0] }

// Check says whether an order can be done. It never says what is wrong with more than one word: the order holds names.
func (o Order) Check() error {
	if o.Version != OrderVersion {
		return ErrVersion
	}
	good := o.MinFree >= 0 && o.Width >= 640 && o.Width <= 1920 && o.Width%32 == 0 && o.Height == o.Width*9/16 &&
		len(o.People) > 0 && len(o.People) <= mostPeople && len(o.Recordings) > 0 && len(o.Recordings) <= mostRecordings
	used := map[string]bool{}
	for _, p := range o.People {
		_, twice := used[p.Key]
		good = good && !twice && keyPattern.MatchString(p.Key) && len(p.Name) <= longestName && utf8.ValidString(p.Name) &&
			len(p.Letters) <= longestLetters && utf8.ValidString(p.Letters)
		used[p.Key] = false
	}
	files, offs, folders := 0, 0, map[string]bool{}
	for _, r := range o.Recordings {
		good = good && folderPattern.MatchString(r.Folder) && !folders[r.Folder] && r.End > 0 && r.End <= longestRecording && len(r.Files) > 0
		folders[r.Folder] = true
		files += len(r.Files)
		names, tracks := map[string]bool{}, map[string]File{}
		for _, f := range r.Files {
			_, known := used[f.Person]
			offs += len(f.Off)
			good = good && known && !names[f.Name] && f.check(r.End)
			first, more := tracks[f.track()]
			good = good && (!more || first.Person == f.Person && first.Kind == f.Kind)
			names[f.Name], used[f.Person], tracks[f.track()] = true, true, f
		}
	}
	for _, has := range used {
		good = good && has // the order names nobody who has no file
	}
	if !good || files > mostFiles || offs > mostOffs {
		return ErrField
	}
	return nil
}

func (f File) check(end int64) bool {
	good := filePattern.MatchString(f.Name) && f.From >= 0 && f.From <= f.To && f.To <= end // it can be empty: see look()
	switch f.Kind {
	case track.Microphone, track.ScreenSound:
		good = good && f.Codec == codec.Opus && f.Width == 0 && f.Height == 0
	case track.Camera, track.Screen:
		good = good && (f.Codec == codec.VP8 || f.Codec == codec.H264) && f.Width > 0 && f.Height > 0 && f.Width <= largestSide && f.Height <= largestSide
	default:
		return false
	}
	for _, off := range f.Off {
		good = good && len(off) == 2 && off[0] >= 0 && off[0] <= off[1]
	}
	return good
}

// sum is the same for two orders that ask for the same film.
func (o Order) sum() string {
	o.MinFree = 0
	b, _ := json.Marshal(o) // plain fields only
	return digest(string(b))
}

func digest(parts ...string) string {
	h := sha256.New()
	for _, part := range parts {
		h.Write([]byte(part))
		h.Write([]byte{0})
	}
	return hex.EncodeToString(h.Sum(nil))[:40]
}
