package codec

import (
	"encoding/binary"

	"github.com/pion/rtp/codecs"
)

type vp8 struct{}

func (vp8) Begins(payload []byte) bool {
	var head codecs.VP8Packet
	_, err := head.Unmarshal(payload)
	return err == nil && head.S == 1 && head.PID == 0
}

func (vp8) Picture(payloads [][]byte) (Picture, bool) {
	var p Picture
	for _, payload := range payloads {
		var head codecs.VP8Packet
		data, err := head.Unmarshal(payload)
		if err != nil {
			return Picture{}, false
		}
		p.Data = append(p.Data, data...)
		if head.I == 1 {
			p.Number, p.Numbers = int(head.PictureID), 1<<7
			if payload[2]&0x80 != 0 { // the long form of the number
				p.Numbers = 1 << 15
			}
		}
	}
	if len(p.Data) == 0 {
		return Picture{}, false
	}
	if p.Data[0]&1 != 0 {
		return p, true
	}
	if len(p.Data) < 10 || p.Data[3] != 0x9D || p.Data[4] != 0x01 || p.Data[5] != 0x2A {
		return Picture{}, false
	}
	width := int(binary.LittleEndian.Uint16(p.Data[6:]) & 0x3FFF)
	height := int(binary.LittleEndian.Uint16(p.Data[8:]) & 0x3FFF)
	p.Key, p.Format = true, Format{Codec: VP8, Width: width, Height: height}
	return p, fits(width, height)
}
