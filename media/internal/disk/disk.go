// Package disk looks at the volume that the recorder shares with the application.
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
	path := filepath.Join(folder, MarkName)
	content, err := os.ReadFile(path)
	if err == nil && len(content) > 0 {
		return strings.TrimSpace(string(content)), nil
	}
	if err != nil && !errors.Is(err, fs.ErrNotExist) {
		return "", err
	}
	mark := strings.ToLower(rand.Text())
	return mark, os.WriteFile(path, []byte(mark+"\n"), 0o640)
}
