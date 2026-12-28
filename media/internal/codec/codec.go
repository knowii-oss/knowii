// Package codec makes one whole picture of its packets, and reads what the recorder has to know of it. It decodes nothing.
package codec

import (
	"bytes"
	"strings"
)

// Name is a codec that the recorder can store.
type Name string

const (
	Opus Name = "opus"
	VP8  Name = "vp8"
	H264 Name = "h264"
)

// Format is what a file says about its track. Another format needs another file.
type Format struct {
	Codec         Name
	Config        []byte // what a decoder needs before the first picture (H.264)
	Width, Height int
}

// Same tells whether one file can hold both.
func (f Format) Same(g Format) bool {
	return f.Codec == g.Codec && f.Width == g.Width && f.Height == g.Height && bytes.Equal(f.Config, g.Config)
}

// Picture is what a codec says about one whole picture.
type Picture struct {
	Data   []byte
	Key    bool   // a full picture, which needs no other one
	Format Format // of a full picture only
	// The number of the picture, and how many numbers there are, when the codec counts (VP8). A hole in it is a lost picture, also
	// when no packet is missing here.
	Number, Numbers int
}

// Video takes the pictures of one codec apart.
type Video interface {
	// Begins tells whether this packet is the first one of a picture.
	Begins(payload []byte) bool
	// Picture joins the packets of one picture. It is false when they do not make one.
	Picture(payloads [][]byte) (Picture, bool)
}

// ForVideo gives the codec of a MIME type of a track with pictures.
func ForVideo(mime string) (Video, bool) {
	switch strings.ToLower(mime) {
	case "video/vp8":
		return vp8{}, true
	case "video/h264":
		return h264{}, true
	}
	return nil, false
}

// IsOpus is true for the one codec of a sound that the recorder stores. Its packets go to the file as they are.
func IsOpus(mime string) bool { return strings.EqualFold(mime, "audio/opus") }

// The largest side that a picture can have here. A larger number comes from a broken packet.
const largest = 8192

func fits(width, height int) bool {
	return width > 0 && height > 0 && width <= largest && height <= largest
}
