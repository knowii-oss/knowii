package film

import (
	"os"
	"path/filepath"
	"strings"
	"unicode"

	"golang.org/x/image/font"
	"golang.org/x/image/font/sfnt"
	"golang.org/x/image/math/fixed"
)

// The fonts of the image, in the order in which they are asked. The last one has Latin too, so it comes after the first.
var fontNames = []string{
	"NotoSans-SemiBold.ttf", "NotoSansArabic-SemiBold.ttf", "NotoSansHebrew-SemiBold.ttf", "NotoSansDevanagari-SemiBold.ttf", "NotoSansThai-SemiBold.ttf",
	"NotoSansCJKjp-Medium.otf",
}

type face struct {
	path string
	font *sfnt.Font
}

type fonts struct {
	faces  []face
	buffer sfnt.Buffer
}

func openFonts(folder string) (*fonts, error) {
	f := &fonts{}
	for _, name := range fontNames {
		path := filepath.Join(folder, name)
		content, err := os.ReadFile(path)
		if err != nil {
			return nil, err
		}
		font, err := sfnt.Parse(content)
		if err != nil {
			return nil, err
		}
		f.faces = append(f.faces, face{path, font})
	}
	return f, nil
}

func (f *fonts) has(one face, r rune) bool {
	index, err := one.font.GlyphIndex(&f.buffer, r)
	return err == nil && index != 0
}

func (f *fonts) width(one face, text []rune, size int) int {
	sum := fixed.Int26_6(0)
	for _, r := range text {
		if index, err := one.font.GlyphIndex(&f.buffer, r); err == nil {
			if wide, err := one.font.GlyphAdvance(&f.buffer, index, fixed.I(size), font.HintingNone); err == nil {
				sum += wide
			}
		}
	}
	return sum.Ceil()
}

// fit gives a text as the film shows it, and the font for it: the one that has the most of its signs. A sign that this font does not
// have is left out, so nobody sees an empty box. A text that is too wide ends with "…". An empty text has nothing to show.
func (f *fonts) fit(text string, size, widest int) (string, string) {
	var signs []rune
	for _, r := range text {
		if unicode.IsSpace(r) {
			r = ' '
		}
		if joins := r == '\u200c' || r == '\u200d'; joins || !unicode.In(r, unicode.C) && r != unicode.ReplacementChar {
			signs = append(signs, r)
		}
	}
	best, most := f.faces[0], -1
	for _, one := range f.faces {
		n := 0
		for _, r := range signs {
			if f.has(one, r) {
				n++
			}
		}
		if n > most {
			best, most = one, n
		}
	}
	shown := signs[:0]
	for _, r := range signs {
		if f.has(best, r) {
			shown = append(shown, r)
		}
	}
	shown = []rune(strings.Join(strings.Fields(string(shown)), " "))
	if f.width(best, shown, size) > widest {
		for len(shown) > 0 && f.width(best, append(shown[:len(shown):len(shown)], '…'), size) > widest {
			shown = shown[:len(shown)-1]
			for len(shown) > 0 && (unicode.In(shown[len(shown)-1], unicode.Zs) || shown[len(shown)-1] == '\u200d') {
				shown = shown[:len(shown)-1]
			}
		}
		if len(shown) > 0 {
			shown = append(shown, '…')
		}
	}
	return string(shown), best.path
}
