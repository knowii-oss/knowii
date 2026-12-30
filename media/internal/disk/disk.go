// Package disk looks at a volume that a program shares with the application.
package disk

import (
	"crypto/rand"
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"strings"
	"syscall"
)

// MarkName is a small file in the volume. The application reads it too: when both see the same content, they share the same volume.
const MarkName = ".mark"

// Free is the space that is left, in bytes.
func Free(folder string) (int64, error) {
	var s syscall.Statfs_t
	if err := syscall.Statfs(folder, &s); err != nil {
		return 0, err
	}
	return int64(s.Bavail) * s.Bsize, nil
}

// Mark gives the content of the mark, and makes it the first time. An error says that nothing can be written.
func Mark(folder string) (string, error) {
	mark, err := ReadMark(folder)
	if mark != "" || err != nil {
		return mark, err
	}
	mark = strings.ToLower(rand.Text())
	return mark, os.WriteFile(filepath.Join(folder, MarkName), []byte(mark+"\n"), 0o640)
}

// ReadMark gives the content of the mark in a volume where this program cannot write. It is empty while nobody made one.
func ReadMark(folder string) (string, error) {
	content, err := os.ReadFile(filepath.Join(folder, MarkName))
	if errors.Is(err, fs.ErrNotExist) {
		err = nil
	}
	return strings.TrimSpace(string(content)), err
}
