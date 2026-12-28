// Package matroskatest reads the files of the recorder in a test, as strictly as it can.
package matroskatest

import (
	"encoding/binary"
	"fmt"
	"math"
	"os"
)

// Block is one picture or one packet of sound.
type Block struct {
	At   int64
	Key  bool
	Data []byte
}

// File is what a file holds. Complete is false when its writer did not close it.
type File struct {
	Codec         string
	Config        []byte
	Width, Height int
	Blocks        []Block
	Duration      float64
	Cues          []int64
	Complete      bool
	Cut           int // bytes after the last whole part
}

type element struct {
	id      uint32
	at      int
	content int
	end     int
}

func read(b []byte, at int) (e element, ok bool) {
	if at >= len(b) || b[at] == 0 {
		return e, false
	}
	n := 1
	for mask := byte(0x80); b[at]&mask == 0; mask >>= 1 {
		n++
	}
	if at+n >= len(b) || n > 4 {
		return e, false
	}
	e.at = at
	for _, x := range b[at : at+n] {
		e.id = e.id<<8 | uint32(x)
	}
	at += n
	n = 1
	for mask := byte(0x80); mask != 0 && b[at]&mask == 0; mask >>= 1 {
		n++
	}
	if n > 8 || at+n > len(b) {
		return e, false
	}
	size, unknown := uint64(b[at])&(0xFF>>n), true
	for _, x := range b[at+1 : at+n] {
		size, unknown = size<<8|uint64(x), unknown && x == 0xFF
	}
	e.content, e.end = at+n, at+n+int(size)
	if unknown && e.id == 0x18538067 {
		e.end = len(b)
	}
	return e, e.end >= e.content && e.end <= len(b)
}

func children(b []byte, e element) (all []element, rest int) {
	at := e.content
	for at < e.end {
		c, ok := read(b[:e.end], at)
		if !ok {
			break
		}
		all = append(all, c)
		at = c.end
	}
	return all, e.end - at
}

func number(b []byte) (v uint64) {
	for _, x := range b {
		v = v<<8 | uint64(x)
	}
	return v
}

// Read reads a file. An error says that something in it is wrong; a file without an end is not an error.
func Read(path string) (*File, error) {
	b, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	header, ok := read(b, 0)
	if !ok || header.id != 0x1A45DFA3 {
		return nil, fmt.Errorf("no header")
	}
	segment, ok := read(b, header.end)
	if !ok || segment.id != 0x18538067 {
		return nil, fmt.Errorf("no segment")
	}
	f := &File{}
	clusters := map[int64]int64{}
	parts, rest := children(b, segment)
	f.Cut = rest
	var index int64
	last := int64(-1)
	for _, p := range parts {
		inside, broken := children(b, p)
		if broken != 0 && p.id != 0xEC {
			return nil, fmt.Errorf("the part %x at %d is broken", p.id, p.at)
		}
		body := func(e element) []byte { return b[e.content:e.end] }
		switch p.id {
		case 0x114D9B74:
			entry, _ := children(b, inside[0])
			index = int64(number(body(entry[1])))
		case 0x1549A966:
			for _, e := range inside {
				if e.id == 0x4489 {
					f.Duration = math.Float64frombits(binary.BigEndian.Uint64(body(e)))
				}
			}
		case 0x1654AE6B:
			track, _ := children(b, inside[0])
			for _, e := range track {
				switch e.id {
				case 0x86:
					f.Codec = string(body(e))
				case 0x63A2:
					f.Config = body(e)
				case 0xE0:
					size, _ := children(b, e)
					f.Width, f.Height = int(number(body(size[0]))), int(number(body(size[1])))
				}
			}
		case 0x1F43B675:
			from := int64(number(body(inside[0])))
			clusters[int64(p.at-segment.content)] = from
			for _, e := range inside[1:] {
				d := body(e)
				at := from + int64(int16(binary.BigEndian.Uint16(d[1:])))
				if at <= last {
					return nil, fmt.Errorf("the time goes back from %d to %d", last, at)
				}
				last = at
				f.Blocks = append(f.Blocks, Block{At: at, Key: d[3]&0x80 != 0, Data: d[4:]})
			}
		case 0x1C53BB6B:
			if int64(p.at-segment.content) != index {
				return nil, fmt.Errorf("the index is at %d, and the front says %d", p.at-segment.content, index)
			}
			f.Complete = true
			for _, e := range inside {
				cue, _ := children(b, e)
				place, _ := children(b, cue[1])
				at := int64(number(body(cue[0])))
				if from, ok := clusters[int64(number(body(place[1])))]; !ok || from != at {
					return nil, fmt.Errorf("the index names a cluster at %d that is not there", at)
				}
				f.Cues = append(f.Cues, at)
			}
		case 0xEC:
		default:
			return nil, fmt.Errorf("an unknown part %x", p.id)
		}
	}
	return f, nil
}
