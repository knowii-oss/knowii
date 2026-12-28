// Package matroska writes the files of the recorder: one track in each, the time of each picture in milliseconds since the start of
// the recording. A cluster goes to the disk in one piece, so a file that lost its writer plays up to its last cluster.
package matroska

import (
	"bytes"
	"encoding/binary"
	"math"
	"os"

	"github.com/knowii-oss/knowii/media/internal/codec"
)

// The ids of the parts of a file, from the specification.
const (
	idHeader       = 0x1A45DFA3
	idSeek         = 0x114D9B74
	idInfo         = 0x1549A966
	idTracks       = 0x1654AE6B
	idCluster      = 0x1F43B675
	idCues         = 0x1C53BB6B
	idVoid         = 0xEC
	idDuration     = 0x4489
	idClusterTime  = 0xE7
	idSimpleBlock  = 0xA3
	idCuePoint     = 0xBB
	idCueTime      = 0xB3
	idCuePositions = 0xB7
	idCueTrack     = 0xF7
	idCuePosition  = 0xF1
)

const (
	soundCluster   = 500  // ms: what a stop by force can cost
	pictureCluster = 1000 // ms
	soundCue       = 10000
	seekRoom       = 63 // bytes at the front that wait for the address of the index
)

func element(id uint32, body ...[]byte) []byte {
	var b []byte
	for shift := 24; shift >= 0; shift -= 8 {
		if id>>shift != 0 {
			b = append(b, byte(id>>shift))
		}
	}
	size := 0
	for _, part := range body {
		size += len(part)
	}
	b = binary.BigEndian.AppendUint64(b, uint64(size)|1<<56)
	return append(b, bytes.Join(body, nil)...)
}

func number(id uint32, value uint64) []byte {
	b := binary.BigEndian.AppendUint64(nil, value)
	for len(b) > 1 && b[0] == 0 {
		b = b[1:]
	}
	return element(id, b)
}

func decimal(value float64) []byte {
	return binary.BigEndian.AppendUint64(nil, math.Float64bits(value))
}

// Writer is one open file. It is not safe for two goroutines at once.
type Writer struct {
	file     *os.File
	pictures bool
	segment  int64 // where the content begins
	duration int64 // where the length of the recording is written
	size     int64

	cluster []byte
	from    int64
	open    bool
	last    int64
	saved   int64 // the last picture that is in the file
	any     bool

	cues  [][]byte
	cueAt int64
}

// Create makes a new file. It never writes over one that is there.
func Create(path string, f codec.Format) (*Writer, error) {
	file, err := os.OpenFile(path, os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0o640)
	if err != nil {
		return nil, err
	}
	w := &Writer{file: file, pictures: f.Codec != codec.Opus}
	if err := w.begin(f); err != nil {
		file.Close()
		return nil, err
	}
	return w, nil
}

func (w *Writer) begin(f codec.Format) error {
	name, config := "", f.Config
	switch f.Codec {
	case codec.Opus:
		name, config = "A_OPUS", []byte("OpusHead\x01\x02\x00\x00\x80\xbb\x00\x00\x00\x00\x00")
	case codec.VP8:
		name = "V_VP8"
	case codec.H264:
		name = "V_MPEG4/ISO/AVC"
	}
	track := [][]byte{number(0xD7, 1), number(0x73C5, 1), number(0x9C, 0), element(0x86, []byte(name))}
	if len(config) > 0 {
		track = append(track, element(0x63A2, config))
	}
	if w.pictures {
		track = append(track, number(0x83, 1), element(0xE0, number(0xB0, uint64(f.Width)), number(0xBA, uint64(f.Height))))
	} else {
		track = append(track, number(0x83, 2), element(0xE1, element(0xB5, decimal(48000)), number(0x9F, 2)))
	}
	head := append(
		element(idHeader, number(0x4286, 1), number(0x42F7, 1), number(0x42F2, 4), number(0x42F3, 8), element(0x4282, []byte("matroska")), number(0x4287, 4), number(0x4285, 2)),
		0x18, 0x53, 0x80, 0x67, 0x01, 0xFF, 0xFF, 0xFF, 0xFF, 0xFF, 0xFF, 0xFF, // the segment, of an unknown length
	)
	w.segment = int64(len(head))
	void := element(idVoid, make([]byte, seekRoom-9))
	info := element(idInfo, number(0x2AD7B1, 1000000), element(idDuration, decimal(0)), element(0x4D80, []byte("knowii")), element(0x5741, []byte("knowii")))
	w.duration = w.segment + seekRoom + int64(bytes.Index(info, []byte{idDuration >> 8, idDuration & 0xFF})) + 10
	return w.write(bytes.Join([][]byte{head, void, info, element(idTracks, element(0xAE, track...))}, nil))
}

func (w *Writer) write(b []byte) error {
	n, err := w.file.Write(b)
	w.size += int64(n)
	return err
}

// Add stores one picture or one packet of sound. The times go up: one that is not later than the last one gets the next millisecond.
func (w *Writer) Add(at int64, key bool, data []byte) error {
	if w.any && at <= w.last {
		at = w.last + 1
	}
	length := int64(soundCluster)
	if w.pictures {
		length = pictureCluster
	}
	if w.open && (at-w.from >= length || w.pictures && key) {
		if err := w.Flush(); err != nil {
			return err
		}
	}
	if !w.open {
		w.open, w.from, w.cluster = true, at, number(idClusterTime, uint64(at))
		if w.pictures && key || !w.pictures && (len(w.cues) == 0 || at-w.cueAt >= soundCue) {
			w.cueAt = at
			w.cues = append(w.cues, element(idCuePoint, number(idCueTime, uint64(at)), element(idCuePositions, number(idCueTrack, 1), number(idCuePosition, uint64(w.size-w.segment)))))
		}
	}
	flags := byte(0)
	if key {
		flags = 0x80
	}
	w.cluster = append(w.cluster, element(idSimpleBlock, []byte{0x81, byte((at - w.from) >> 8), byte(at - w.from), flags}, data)...)
	if !w.any {
		w.saved, w.any = at, true
	}
	w.last = at
	return nil
}

// Flush gives the open cluster to the system. What came before it plays, whatever happens to the recorder.
func (w *Writer) Flush() error {
	if !w.open {
		return nil
	}
	w.open = false
	if err := w.write(element(idCluster, w.cluster)); err != nil {
		return err
	}
	w.saved = w.last
	return nil
}

// Sync waits until everything that was given to the system is on the disk.
func (w *Writer) Sync() error { return w.file.Sync() }

// Size is the length of the file on the disk, and Last the time of its last picture, also when it is in the open cluster.
func (w *Writer) Size() int64 { return w.size }
func (w *Writer) Last() int64 { return w.last }

// Saved is the time up to which the file plays now.
func (w *Writer) Saved() int64 { return w.saved }

// Close writes the last cluster, the index and the length. The file is closed also when that fails. It does not wait for the disk: a
// packet can be behind it.
func (w *Writer) Close() error {
	err := w.finish()
	if closed := w.file.Close(); err == nil {
		err = closed
	}
	return err
}

func (w *Writer) finish() error {
	if err := w.Flush(); err != nil {
		return err
	}
	index := uint64(w.size - w.segment)
	if err := w.write(element(idCues, w.cues...)); err != nil {
		return err
	}
	seek := element(idSeek, element(0x4DBB, element(0x53AB, []byte{idCues >> 24, idCues >> 16 & 0xFF, idCues >> 8 & 0xFF, idCues & 0xFF}), element(0x53AC, binary.BigEndian.AppendUint64(nil, index))))
	if _, err := w.file.WriteAt(append(seek, element(idVoid, make([]byte, seekRoom-9-len(seek)))...), w.segment); err != nil {
		return err
	}
	_, err := w.file.WriteAt(decimal(float64(w.last)), w.duration)
	return err
}
