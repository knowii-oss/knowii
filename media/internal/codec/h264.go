package codec

import (
	"bytes"
	"encoding/binary"

	"github.com/pion/rtp/codecs"
)

// The kinds of a unit of H.264 that matter here.
const (
	unitFull      = 5
	unitSequence  = 7 // the size and the profile
	unitPicture   = 8
	unitSeparator = 9
	unitJoined    = 24 // several units in one packet
	unitPart      = 28 // a part of a unit
)

type h264 struct{}

func (h264) Begins(payload []byte) bool {
	if len(payload) < 2 {
		return false
	}
	kind := payload[0] & 31
	if kind == unitPart {
		return payload[1]&0x80 != 0
	}
	return kind >= 1 && kind <= unitJoined
}

func (h264) Picture(payloads [][]byte) (Picture, bool) {
	var p Picture
	var sequence, picture, units []byte
	joiner := codecs.H264Packet{IsAVC: true}
	for _, payload := range payloads {
		data, err := joiner.Unmarshal(payload)
		if err != nil {
			return Picture{}, false
		}
		units = append(units, data...)
	}
	for len(units) > 4 {
		size := int(binary.BigEndian.Uint32(units))
		if size == 0 || size > len(units)-4 {
			return Picture{}, false
		}
		unit := units[4 : 4+size]
		switch unit[0] & 31 {
		case unitSequence:
			sequence = unit
		case unitPicture:
			picture = unit
		case unitSeparator:
		default:
			p.Key = p.Key || unit[0]&31 == unitFull
			p.Data = append(p.Data, units[:4+size]...)
		}
		units = units[4+size:]
	}
	if len(p.Data) == 0 {
		return Picture{}, false
	}
	if !p.Key {
		return p, true
	}
	if len(sequence) < 4 || len(sequence) > 0xFFFF || len(picture) == 0 || len(picture) > 0xFFFF {
		return Picture{}, false
	}
	width, height := size(sequence)
	config := []byte{1, sequence[1], sequence[2], sequence[3], 0xFF, 0xE1}
	config = binary.BigEndian.AppendUint16(config, uint16(len(sequence)))
	config = append(append(config, sequence...), 1)
	config = binary.BigEndian.AppendUint16(config, uint16(len(picture)))
	p.Format = Format{Codec: H264, Config: append(config, picture...), Width: width, Height: height}
	return p, fits(width, height)
}

// reader reads a unit bit by bit. After the end it reads zeros.
type reader struct {
	data []byte
	at   int
}

func (b *reader) read(n int) (value int) {
	for ; n > 0; n-- {
		value <<= 1
		if b.at/8 < len(b.data) {
			value |= int(b.data[b.at/8]>>(7-b.at%8)) & 1
		}
		b.at++
	}
	return value
}

// number reads one of the numbers of H.264 that have no fixed length.
func (b *reader) number() int {
	zeros := 0
	for b.read(1) == 0 && zeros < 31 {
		zeros++
	}
	return 1<<zeros - 1 + b.read(zeros)
}

func (b *reader) skip(numbers int) {
	for range numbers {
		b.number()
	}
}

// size reads the size of the picture. It gives zero for the scaling lists of the high profiles, which no browser sends.
func size(sequence []byte) (width, height int) {
	b := &reader{data: bytes.ReplaceAll(sequence[1:], []byte{0, 0, 3}, []byte{0, 0})}
	profile := b.read(8)
	b.read(16) // the limits and the level
	b.number() // the id
	colours := 1
	switch profile {
	case 100, 110, 122, 244, 44, 83, 86, 118, 128:
		if colours = b.number(); colours == 3 {
			b.read(1)
		}
		b.skip(2)
		b.read(1)
		if b.read(1) == 1 {
			return 0, 0
		}
	}
	b.number() // the count of the pictures
	switch b.number() {
	case 0:
		b.number()
	case 1:
		b.read(1)
		b.skip(2)
		b.skip(min(b.number(), 255))
	}
	b.number() // the pictures that others need
	b.read(1)
	width = (b.number() + 1) * 16
	height = b.number() + 1
	whole := b.read(1) // or two halves, line by line
	height *= 16 * (2 - whole)
	if whole == 0 {
		b.read(1)
	}
	b.read(1)
	if b.read(1) == 1 { // the edges that are cut off
		across, down := 2, 2
		if colours == 0 || colours == 3 {
			across = 1
		}
		if colours != 1 {
			down = 1
		}
		width -= across * (b.number() + b.number())
		height -= down * (2 - whole) * (b.number() + b.number())
	}
	return width, height
}
