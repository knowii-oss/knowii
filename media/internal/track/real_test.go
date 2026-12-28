package track

import (
	"bufio"
	"bytes"
	"compress/gzip"
	"encoding/binary"
	"encoding/hex"
	"maps"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"testing"

	"github.com/knowii-oss/knowii/media/internal/clock"
	"github.com/knowii-oss/knowii/media/internal/matroska/matroskatest"
)

// seal is put behind the head of each stored packet. It says when the packet came and which picture it begins.
var seal = []byte("KNOWII")

// The packets that real browsers sent through a real media server, 42 seconds of each. Only their heads are stored: no sound and no
// picture. In it: a mute from second 5 to 12, a camera that is off from 18 to 21, no network from 26 to 27.8, and a silence of the
// sound from 32 to 38.
func TestTheHeadsOfRealPackets(t *testing.T) {
	for _, browser := range []string{"chromium", "firefox"} {
		t.Run(browser, func(t *testing.T) { real(t, browser) })
	}
}

func real(t *testing.T, browser string) {
	packed, err := os.Open("testdata/" + browser + ".csv.gz")
	if err != nil {
		t.Fatal(err)
	}
	defer packed.Close()
	lines, err := gzip.NewReader(packed)
	if err != nil {
		t.Fatal(err)
	}
	folder, person := t.TempDir(), clock.NewPerson()
	var told heard
	asked := 0
	tracks := map[string]*Track{}
	for name, o := range map[string]Options{
		"sound":  {Kind: Microphone, MIME: "audio/opus", Rate: 48000},
		"camera": {Kind: Camera, MIME: "video/VP8", Rate: 90000},
	} {
		o.Name, o.Folder, o.Person, o.Listener, o.AskPicture = name, folder, person, &told, func() { asked++ }
		tracks[name], _ = New(o)
	}
	number := func(text string) int64 {
		n, err := strconv.ParseInt(text, 10, 64)
		if err != nil {
			t.Fatal(err)
		}
		return n
	}
	var rows [][]string // track, µs, "packet", number, stamp, last one, length, head; or track, µs, "report", stamp, µs
	stamps := map[int64]string{}
	for s := bufio.NewScanner(lines); s.Scan(); {
		f := strings.Split(s.Text(), ",")
		if rows = append(rows, f); f[0] == "camera" && f[2] == "packet" {
			stamps[number(f[3])] = f[4]
		}
	}
	// The place of each picture among all, in the order of the packets. After a packet that never came, one place stays free.
	pictures, place, last := map[string]uint32{}, uint32(0), int64(0)
	for i, n := range slices.Sorted(maps.Keys(stamps)) {
		if i > 0 && n != last+1 {
			place++
		}
		if _, known := pictures[stamps[n]]; !known {
			place++
			pictures[stamps[n]] = place
		}
		last = n
	}
	now, ticked := int64(0), int64(0)
	for _, f := range rows {
		now = number(f[1]) * 1000
		for ; ticked < now; ticked += 100 * ms {
			for _, track := range tracks {
				track.Tick(ticked)
			}
		}
		track := tracks[f[0]]
		if f[2] == "report" {
			track.Report(uint32(number(f[3])), number(f[4])*1000, now)
			continue
		}
		head, err := hex.DecodeString(f[7])
		if err != nil {
			t.Fatal(err)
		}
		payload := make([]byte, number(f[6]))
		copy(payload, head)
		if rest := payload[len(head):]; len(rest) >= len(seal)+12 {
			copy(rest, seal)
			binary.BigEndian.PutUint64(rest[len(seal):], uint64(now))
			binary.BigEndian.PutUint32(rest[len(seal)+8:], pictures[f[4]])
		}
		track.Push(Packet{uint16(number(f[3])), uint32(number(f[4])), f[5] == "true", payload}, now)
	}
	stats := map[string]Stats{}
	for name, track := range tracks {
		stats[name] = track.End(now)
	}
	if len(told.errors) > 0 {
		t.Fatal(told.errors)
	}
	counts, wrong, before := map[string]int{}, map[string]int{}, -1
	for _, f := range told.ends {
		name, _, _ := strings.Cut(f.Name, "-")
		file, err := matroskatest.Read(filepath.Join(folder, f.Name))
		if err != nil {
			t.Fatal(err)
		}
		for i, b := range file.Blocks {
			counts[name]++
			at := bytes.Index(b.Data, seal)
			if at < 0 {
				before = -1
				continue
			}
			came := int64(binary.BigEndian.Uint64(b.Data[at+len(seal):])) / ms
			if picture := int(binary.BigEndian.Uint32(b.Data[at+len(seal)+8:])); name == "camera" {
				if i == 0 && !b.Key || !b.Key && before >= 0 && picture != before+1 {
					t.Errorf("%s: the picture %d at %d ms comes after %d", f.Name, picture, b.At, before)
				}
				before = picture
			}
			// After the time without a network, the packets come late, and belong earlier.
			if late := came - b.At; late < -100 || late > 100 && (came < 26000 || came > 30000) {
				wrong[name]++
				t.Logf("%s: %d ms came at %d ms", f.Name, b.At, came)
			}
		}
	}
	// The media server makes one sound itself when a microphone goes off, and gives it the time of the last one.
	if wrong["sound"] > 1 || wrong["camera"] > 0 {
		t.Errorf("%v are more than 100 ms from their arrival", wrong)
	}
	if counts["camera"] < 850 || counts["sound"] < 500 {
		t.Errorf("only %v stored", counts)
	}
	t.Logf("%v stored, %+v, asked %d times", counts, stats, asked)
}
