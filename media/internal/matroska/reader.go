package matroska

import (
	"encoding/binary"
	"errors"
	"io"
	"math"
	"os"
)

const idSegment = 0x18538067

// ErrNothing says that a file has no picture and no sound that can be read.
var ErrNothing = errors.New("nothing in it")

// Times gives the times of the first and the last picture or packet of a file that a Writer made. It looks at the frame of the file only,
// never at what a browser sent. A file that was cut ends where it was cut.
func Times(path string) (first, last int64, err error) {
	all, err := Runs(path, math.MaxInt64)
	if len(all) == 0 {
		return 0, 0, err
	}
	return all[0].First, all[0].Last, err
}

// Run is a part of a file without a long pause: the times of its first and its last picture or packet.
type Run struct{ First, Last int64 }

// Runs gives the parts of a file between its pauses that are longer than pause, in ms. A microphone that is off sends nothing.
func Runs(path string, pause int64) (all []Run, err error) {
	file, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	defer file.Close()
	info, err := file.Stat()
	if err != nil {
		return nil, err
	}
	r := reader{file, info.Size()}
	id, _, end, ok := r.element(0)
	if !ok || id != idHeader {
		return nil, ErrNothing
	}
	id, at, _, ok := r.element(end)
	if !ok || id != idSegment {
		return nil, ErrNothing
	}
	for from := int64(0); ; {
		id, content, end, ok := r.element(at)
		if !ok {
			break
		}
		switch at = end; id {
		case idCluster: // go into it
			at = content
		case idClusterTime:
			var b [8]byte
			if n := end - content; n < 1 || n > 8 || !r.read(b[8-n:], content) {
				return all, ErrNothing
			}
			from = int64(binary.BigEndian.Uint64(b[:]))
		case idSimpleBlock:
			var b [3]byte
			if end > r.size || !r.read(b[:], content) {
				break
			}
			now := from + int64(int16(binary.BigEndian.Uint16(b[1:])))
			if n := len(all); n == 0 || now-all[n-1].Last > pause {
				all = append(all, Run{now, now})
			} else {
				all[n-1].Last = now
			}
		}
	}
	if len(all) == 0 {
		return nil, ErrNothing
	}
	return all, nil
}

type reader struct {
	from io.ReaderAt
	size int64
}

func (r reader) read(b []byte, at int64) bool {
	n, _ := r.from.ReadAt(b, at)
	return n == len(b)
}

// element reads the front of the part at a place: what it is, where its content begins and where it ends.
func (r reader) element(at int64) (id uint32, content, end int64, ok bool) {
	var b [12]byte
	n, _ := r.from.ReadAt(b[:], at)
	if n < 2 || b[0] < 0x10 {
		return 0, 0, 0, false
	}
	wide := 1
	for mask := byte(0x80); b[0]&mask == 0; mask >>= 1 {
		wide++
	}
	for _, x := range b[:wide] {
		id = id<<8 | uint32(x)
	}
	if wide >= n || b[wide] == 0 {
		return 0, 0, 0, false
	}
	long := 1
	for mask := byte(0x80); b[wide]&mask == 0; mask >>= 1 {
		long++
	}
	if wide+long > n {
		return 0, 0, 0, false
	}
	size := uint64(b[wide]) & (0xFF >> long)
	for _, x := range b[wide+1 : wide+long] {
		size = size<<8 | uint64(x)
	}
	content = at + int64(wide+long)
	if size > 1<<40 { // unknown, as for the whole recording
		return id, content, r.size, true
	}
	return id, content, content + int64(size), true
}
