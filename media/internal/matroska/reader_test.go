package matroska

import (
	"bytes"
	"errors"
	"math/rand/v2"
	"os"
	"path/filepath"
	"testing"

	"github.com/knowii-oss/knowii/media/internal/codec"
)

func TestTimes(t *testing.T) {
	path := filepath.Join(t.TempDir(), "t1-1.mkv")
	w, err := Create(path, codec.Format{Codec: codec.VP8, Width: 640, Height: 360})
	if err != nil {
		t.Fatal(err)
	}
	if _, _, err := Times(path); !errors.Is(err, ErrNothing) {
		t.Errorf("a file without a picture: %v", err)
	}
	for at := int64(70000); at <= 90000; at += 40 {
		if err := w.Add(at, at == 70000, []byte("a picture of some bytes, with a \x1f\x43\xb6\x75 in it")); err != nil {
			t.Fatal(err)
		}
	}
	if err := w.Close(); err != nil {
		t.Fatal(err)
	}
	if first, last, err := Times(path); first != 70000 || last != 90000 || err != nil {
		t.Errorf("from %d to %d, %v", first, last, err)
	}

	whole, _ := os.ReadFile(path)
	before := int64(0)
	for _, part := range []int{len(whole) / 4, len(whole) / 2, len(whole) * 3 / 4} {
		if err := os.WriteFile(path, whole[:part], 0o600); err != nil {
			t.Fatal(err)
		}
		first, last, err := Times(path)
		if err != nil || first != 70000 || last <= before || last >= 90000 {
			t.Errorf("%d bytes: from %d to %d, %v", part, first, last, err)
		}
		before = last
	}
	// A picture that is cut does not count
	cut := filepath.Join(t.TempDir(), "t2-1.mkv")
	w, err = Create(cut, codec.Format{Codec: codec.VP8, Width: 640, Height: 360})
	if err != nil {
		t.Fatal(err)
	}
	for _, at := range []int64{100, 140} {
		if err := w.Add(at, at == 100, []byte("a picture")); err != nil {
			t.Fatal(err)
		}
	}
	if err := w.Close(); err != nil {
		t.Fatal(err)
	}
	closed, _ := os.ReadFile(cut)
	end := bytes.LastIndex(closed, []byte("a picture")) + len("a picture")
	if err := os.WriteFile(cut, closed[:end-2], 0o600); err != nil {
		t.Fatal(err)
	}
	if first, last, err := Times(cut); first != 100 || last != 100 || err != nil {
		t.Errorf("a cut picture: from %d to %d, %v", first, last, err)
	}
	// Whatever stands in a file, the reader ends
	dice := rand.New(rand.NewPCG(1, 1))
	for range 2000 {
		broken := append([]byte(nil), whole[:2000]...)
		for range 1 + dice.IntN(30) {
			broken[dice.IntN(len(broken))] = byte(dice.Uint32())
		}
		if err := os.WriteFile(path, broken, 0o600); err != nil {
			t.Fatal(err)
		}
		_, _, _ = Times(path)
	}
	if _, _, err := Times(filepath.Join(t.TempDir(), "nothing")); err == nil {
		t.Error("a file that is not there has times")
	}
}
