package film

import (
	"encoding/binary"
	"errors"
	"io"
	"os"
)

var errNoFilm = errors.New("no film")

// strip is one track of an MP4: a piece, the sound or the film.
type strip struct {
	Codec string // avc1 or mp4a
	Count int    // of pictures, or packets of sound
	Ms    int64
}

const largestIndex = 256 << 20 // bytes

// strips reads the index of an MP4 that FFmpeg wrote. FFmpeg can end without an error and leave something out, so the film maker counts by
// itself.
func strips(path string) (all []strip, err error) {
	file, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	defer file.Close()
	info, err := file.Stat()
	if err != nil {
		return nil, err
	}
	for at := int64(0); at < info.Size(); {
		var head [16]byte
		if n, _ := file.ReadAt(head[:], at); n < 8 {
			return nil, errNoFilm
		}
		size, content := int64(binary.BigEndian.Uint32(head[:])), at+8
		if size == 1 {
			size, content = int64(binary.BigEndian.Uint64(head[8:])), at+16
		}
		if size < content-at || size > info.Size()-at {
			return nil, errNoFilm // it was cut
		}
		if string(head[4:8]) == "moov" {
			if size > largestIndex {
				return nil, errNoFilm
			}
			index := make([]byte, at+size-content)
			if _, err := io.ReadFull(io.NewSectionReader(file, content, int64(len(index))), index); err != nil {
				return nil, err
			}
			if all, err = tracks(index); err != nil {
				return nil, err
			}
		}
		at += size // to the end: a film that was cut has its index too
	}
	if len(all) == 0 {
		return nil, errNoFilm
	}
	return all, nil
}

// inside gives the first box with each name, one in the other, and what comes after it.
func inside(b []byte, names ...string) (content, rest []byte) {
	for len(b) >= 8 {
		size := int(binary.BigEndian.Uint32(b))
		if size < 8 || size > len(b) {
			return nil, nil
		}
		if string(b[4:8]) == names[0] {
			if len(names) == 1 {
				return b[8:size], b[size:]
			}
			content, _ = inside(b[8:size], names[1:]...)
			return content, b[size:]
		}
		b = b[size:]
	}
	return nil, nil
}

func tracks(index []byte) (all []strip, err error) {
	for {
		var track []byte
		if track, index = inside(index, "trak"); track == nil {
			return all, nil
		}
		head, _ := inside(track, "mdia", "mdhd")
		kind, _ := inside(track, "mdia", "minf", "stbl", "stsd")
		sizes, _ := inside(track, "mdia", "minf", "stbl", "stsz")
		if len(head) < 24 || len(kind) < 16 || len(sizes) < 12 {
			return nil, errNoFilm
		}
		rate, length := int64(binary.BigEndian.Uint32(head[12:])), int64(binary.BigEndian.Uint32(head[16:]))
		if head[0] == 1 && len(head) >= 32 { // a long one
			rate, length = int64(binary.BigEndian.Uint32(head[20:])), int64(binary.BigEndian.Uint64(head[24:]))
		}
		if rate == 0 {
			return nil, errNoFilm
		}
		all = append(all, strip{Codec: string(kind[12:16]), Count: int(binary.BigEndian.Uint32(sizes[8:])), Ms: length * second / rate})
	}
}
