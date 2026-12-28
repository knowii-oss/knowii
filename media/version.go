// Package media holds what the programs of this folder share: their version.
package media

import (
	_ "embed"
	"strings"
)

//go:embed VERSION
var version string

// Version is the version of the image. A change in this folder needs a new one.
func Version() string { return strings.TrimSpace(version) }
