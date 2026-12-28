package matroska

import (
	"bytes"
	"os"
	"path/filepath"
	"testing"

	"github.com/knowii-oss/knowii/media/internal/codec"
	"github.com/knowii-oss/knowii/media/internal/matroska/matroskatest"
)

func must(t *testing.T, err error) {
	t.Helper()
	if err != nil {
		t.Fatal(err)
	}
}

func read(t *testing.T, path string) *matroskatest.File {
	t.Helper()
	f, err := matroskatest.Read(path)
	must(t, err)
	return f
}

func TestAFileWithPictures(t *testing.T) {
	path := filepath.Join(t.TempDir(), "p.mkv")
	w, err := Create(path, codec.Format{Codec: codec.H264, Config: []byte{1, 2, 3}, Width: 640, Height: 360})
	must(t, err)
	for i := range int64(100) { // 4 s, with a full picture each 1.6 s
		must(t, w.Add(3_600_000+i*40, i%40 == 0, bytes.Repeat([]byte{byte(i)}, 700)))
	}
	must(t, w.Close())
	f := read(t, path)
	if f.Codec != "V_MPEG4/ISO/AVC" || f.Width != 640 || f.Height != 360 || !bytes.Equal(f.Config, []byte{1, 2, 3}) || !f.Complete || f.Cut != 0 {
		t.Errorf("the head: %+v", f)
	}
	if len(f.Blocks) != 100 || f.Blocks[99].At != 3_603_960 || !f.Blocks[40].Key || f.Blocks[41].Key || !bytes.Equal(f.Blocks[7].Data, bytes.Repeat([]byte{7}, 700)) {
		t.Errorf("%d pictures", len(f.Blocks))
	}
	if f.Duration != 3_603_960 || len(f.Cues) != 3 || f.Cues[1] != 3_601_600 {
		t.Errorf("the length %f, the index %v", f.Duration, f.Cues)
	}
	if info, err := os.Stat(path); err != nil || info.Mode().Perm() != 0o640 || info.Size() != w.Size() {
		t.Errorf("the file: %v %v, %d bytes by its writer", info, err, w.Size())
	}
}

func TestAFileWithSound(t *testing.T) {
	path := filepath.Join(t.TempDir(), "s.mkv")
	w, err := Create(path, codec.Format{Codec: codec.Opus})
	must(t, err)
	for i := range int64(1500) {
		must(t, w.Add(i*20, true, []byte{1, 2, 3}))
	}
	must(t, w.Close())
	f := read(t, path)
	if f.Codec != "A_OPUS" || !bytes.HasPrefix(f.Config, []byte("OpusHead")) || len(f.Blocks) != 1500 || len(f.Cues) != 3 || f.Blocks[0].At != 0 {
		t.Errorf("%s, %d sounds, index %v", f.Codec, len(f.Blocks), f.Cues)
	}
}

func TestTheTimesGoUp(t *testing.T) {
	path := filepath.Join(t.TempDir(), "s.mkv")
	w, err := Create(path, codec.Format{Codec: codec.Opus})
	must(t, err)
	for _, at := range []int64{100, 120, 90, 125, 119, 140} {
		must(t, w.Add(at, true, []byte{1}))
	}
	must(t, w.Close())
	want := []int64{100, 120, 121, 125, 126, 140}
	for i, b := range read(t, path).Blocks {
		if b.At != want[i] {
			t.Errorf("the times: %d at place %d, want %d", b.At, i, want[i])
		}
	}
}

// A recorder that is stopped by force leaves its files as they are. They play up to the last cluster.
func TestAFileWithoutAnEnd(t *testing.T) {
	path := filepath.Join(t.TempDir(), "s.mkv")
	w, err := Create(path, codec.Format{Codec: codec.Opus})
	must(t, err)
	for i := range int64(1000) {
		must(t, w.Add(i*20, true, bytes.Repeat([]byte{byte(i)}, 80)))
	}
	f := read(t, path)
	if last := f.Blocks[len(f.Blocks)-1].At; f.Complete || last != w.Saved() || w.Last()-last > soundCluster+20 {
		t.Errorf("the file plays to %d, the writer is at %d and says %d", last, w.Last(), w.Saved())
	}
	whole, err := os.ReadFile(path)
	must(t, err)
	for _, cut := range []int{1, 50, 700, 3000} { // the power went, and the last bytes did not reach the disk
		must(t, os.WriteFile(path, whole[:len(whole)-cut], 0o640))
		if f := read(t, path); f.Cut == 0 || len(f.Blocks) < 900 {
			t.Errorf("%d bytes less: %d sounds are left", cut, len(f.Blocks))
		}
	}
}

func TestSaved(t *testing.T) {
	w, err := Create(filepath.Join(t.TempDir(), "p.mkv"), codec.Format{Codec: codec.VP8, Width: 16, Height: 16})
	must(t, err)
	must(t, w.Add(500, true, []byte{1}))
	must(t, w.Add(900, false, []byte{1}))
	if w.Saved() != 500 {
		t.Errorf("nothing is written, and the file plays to %d", w.Saved())
	}
	must(t, w.Flush())
	must(t, w.Sync())
	if w.Saved() != 900 {
		t.Errorf("after a flush the file plays to %d", w.Saved())
	}
}

func TestNothingIsWrittenOver(t *testing.T) {
	path := filepath.Join(t.TempDir(), "p.mkv")
	must(t, os.WriteFile(path, []byte("before"), 0o640))
	if _, err := Create(path, codec.Format{Codec: codec.Opus}); err == nil {
		t.Error("a file that is there was opened")
	}
	if b, _ := os.ReadFile(path); string(b) != "before" {
		t.Errorf("the file holds %q", b)
	}
}

func TestAnErrorOfTheDiskIsTold(t *testing.T) {
	w, err := Create(filepath.Join(t.TempDir(), "p.mkv"), codec.Format{Codec: codec.Opus})
	must(t, err)
	must(t, w.file.Close())
	must(t, w.Add(0, true, []byte{1}))
	if err := w.Add(600, true, []byte{1}); err == nil {
		t.Error("a cluster that was not written gives no error")
	}
	if err := w.Close(); err == nil {
		t.Error("the end of a file that was not written gives no error")
	}
}
