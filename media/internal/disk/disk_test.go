package disk

import (
	"os"
	"path/filepath"
	"testing"
)

func TestTheMarkStays(t *testing.T) {
	folder := t.TempDir()
	first, err := Mark(folder)
	if err != nil || len(first) < 20 {
		t.Fatalf("%q %v", first, err)
	}
	if again, err := Mark(folder); err != nil || again != first {
		t.Errorf("%q, then %q %v", first, again, err)
	}
	if other, _ := Mark(t.TempDir()); other == first {
		t.Error("two volumes have the same mark")
	}
	if err := os.WriteFile(filepath.Join(folder, MarkName), nil, 0o640); err != nil {
		t.Fatal(err)
	}
	if again, err := Mark(folder); err != nil || again == "" {
		t.Errorf("an empty mark: %q %v", again, err)
	}
	if _, err := Mark(filepath.Join(folder, "nothing")); err == nil {
		t.Error("a folder that is not there has a mark")
	}
}

func TestAMarkIsReadWithoutMakingOne(t *testing.T) {
	folder := t.TempDir()
	if mark, err := ReadMark(folder); mark != "" || err != nil {
		t.Errorf("no mark: %q %v", mark, err)
	}
	if left, _ := os.ReadDir(folder); len(left) != 0 {
		t.Errorf("reading wrote %v", left)
	}
	first, _ := Mark(folder)
	if mark, err := ReadMark(folder); mark != first || err != nil {
		t.Errorf("%q, want %q %v", mark, first, err)
	}
}

func TestFree(t *testing.T) {
	if free, err := Free(t.TempDir()); err != nil || free <= 0 {
		t.Errorf("%d %v", free, err)
	}
	if _, err := Free("/nothing/here"); err == nil {
		t.Error("a folder that is not there has free space")
	}
}
