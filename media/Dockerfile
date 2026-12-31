# The image of the media programs of Knowii (#1938, ADR 0094): the recorder of the live rooms, and the film maker, which makes the
# film of a recorded session (#1939). compose.media.yaml runs them, beside the media server. It holds the two programs, FFmpeg and the
# fonts of the names, and nothing else: no shell, no package.
#
# Build:  docker build -t knowii-media:local media
# The version of the image is in media/VERSION. A change of what the image holds needs a new one.

# Pinned by digest, as in the Dockerfile of the application (#1661). tools/test/recorder.sh runs the tests in the same image
ARG GO_IMAGE=golang:1.26-bookworm@sha256:d82c8c8dab5c865232fec0667bc1d1e7796800739ec1cac0c9ba88dd744adeb0

# FFmpeg reads what browsers sent. So it is a build of our own, with the few readers that a recording needs, and without a network: see
# media/ffmpeg/build.sh. Each source has a fixed sum. documentation/architecture/film-maker.md says how to take a new version
FROM ${GO_IMAGE} AS ffmpeg
# nasm makes a part of the program, so it has a fixed version: with it, two builds give the same bytes. xz only opens the archives, and
# they have their sums
RUN apt-get update -qq && apt-get install -y -qq --no-install-recommends nasm=2.16.01-1 xz-utils >/dev/null
WORKDIR /src
ADD --checksum=sha256:1a4d394ae63d190a526cd052eb4415c156b5c5e2df37efab41a7de0b8fde2433 https://ffmpeg.org/releases/ffmpeg-9.1.tar.xz ./
ADD --checksum=sha256:93cd47eb719c325107f2d3cf087d06299e944c3b48a40b55537302304dea1dd5 https://download.savannah.gnu.org/releases/freetype/freetype-2.15.0.tar.xz ./
ADD --checksum=sha256:e2ec49090744383cdbe7df808c1cedaafba06a97be8dc4211fe546ba585f12cb https://github.com/harfbuzz/harfbuzz/releases/download/15.2.0/harfbuzz-15.2.0.tar.xz ./
ADD --checksum=sha256:1de5e8073d035388b71d0b2d452b1da1f8caeea8a7702997b401fe1b6250727f https://github.com/fribidi/fribidi/releases/download/v1.0.18/fribidi-1.0.18.tar.xz ./
COPY ffmpeg/build.sh ./
RUN bash build.sh

# The names and the letters of the people. One weight, and the scripts of the plan: Latin, Greek and Cyrillic, Arabic, Hebrew, Thai,
# Devanagari, and Chinese, Japanese and Korean
FROM scratch AS fonts
ARG NOTO=https://raw.githubusercontent.com/notofonts/notofonts.github.io/e0ddd89f2ace818daaa29029b6f19374b8ce4d77/fonts
ADD --checksum=sha256:a4e91fd530ac2b4ef5367240144ff37d7d65d66cf76f2e9a2187b93c676f92d0 ${NOTO}/NotoSans/hinted/ttf/NotoSans-SemiBold.ttf /fonts/
ADD --checksum=sha256:a1548f8031214d637c2f5fc65c279cba7baf4673ea6f14e81b073ef2f8bae1b7 ${NOTO}/NotoSansArabic/full/ttf/NotoSansArabic-SemiBold.ttf /fonts/
ADD --checksum=sha256:b1429c3017a22e998b19c2696c936ebd1489abc977fe8a6c0504d6545eed3545 ${NOTO}/NotoSansHebrew/full/ttf/NotoSansHebrew-SemiBold.ttf /fonts/
ADD --checksum=sha256:b2a12b0b6bd669a57cf5aadec29c184cf234e2265d4112af61a8fc33c2d4e6e6 ${NOTO}/NotoSansThai/full/ttf/NotoSansThai-SemiBold.ttf /fonts/
ADD --checksum=sha256:8262edde49a4c446cdb4da4119125c49bde25c7d716ab9c7ffc4790cfb4f0420 ${NOTO}/NotoSansDevanagari/full/ttf/NotoSansDevanagari-SemiBold.ttf /fonts/
ADD --checksum=sha256:dd523e580e3413c480b2d701bf64e534c20f8419e3cfb6a44c2bdcd8d2a6c052 https://raw.githubusercontent.com/notofonts/noto-cjk/Sans2.004/Sans/OTF/Japanese/NotoSansCJKjp-Medium.otf /fonts/
ADD --checksum=sha256:f2095b08bed08b23a6fe26112fcd679a2bee3f002eef077eb05d215ed1051bd8 ${NOTO}/LICENSE /licenses/noto/

# What the tests need: Go, FFmpeg and the fonts. tools/test/recorder.sh runs them here
FROM ${GO_IMAGE} AS tools
COPY --from=fonts --chmod=755 /fonts /fonts
COPY --from=ffmpeg /out /

FROM ${GO_IMAGE} AS build
WORKDIR /src
COPY go.mod go.sum ./
RUN go mod download && go mod verify
COPY . .
RUN CGO_ENABLED=0 go build -trimpath -ldflags '-s -w' -o /out/ ./cmd/recorder ./cmd/films && mkdir /out/media-work /out/media-films
# The licences of the packages that are in the programs
RUN go list -deps -f '{{with .Module}}{{if not .Main}}{{.Path}} {{.Dir}}{{end}}{{end}}' ./cmd/recorder ./cmd/films | sort -u | while read -r path folder; do \
        mkdir -p "/out/licenses/$path" \
        && find "$folder" -maxdepth 1 -type f \( -iname 'licen[cs]e*' -o -iname 'notice*' -o -iname 'copying*' \) -exec cp {} "/out/licenses/$path/" \; \
        && [ -n "$(ls "/out/licenses/$path")" ] || { echo "No licence in $path"; exit 1; }; \
    done \
    && mkdir -p /out/licenses/go && cp /usr/local/go/LICENSE /out/licenses/go/

FROM scratch

# FFmpeg is under the GPL 3 here, because of x264. /licenses has the text and the address of each source
LABEL org.opencontainers.image.title="Knowii media" \
      org.opencontainers.image.source="https://github.com/knowii-oss/knowii" \
      org.opencontainers.image.licenses="AGPL-3.0-only AND GPL-3.0-or-later AND OFL-1.1"

COPY --from=fonts --chmod=755 /licenses /licenses
COPY --from=ffmpeg /out/licenses /licenses
COPY --from=build /out/licenses /licenses
# 755 and not 644: a newer Docker gives this mode to the folder too, and the user below has to enter it
COPY --from=fonts --chmod=755 /fonts /fonts
COPY --from=ffmpeg /out/ffmpeg /ffmpeg
# A new volume gets the owner of these folders
COPY --from=build --chown=1000:1000 /out/media-work /media-work
COPY --from=build --chown=1000:1000 /out/media-films /media-films
COPY --from=build /out/recorder /out/films /

# The user of the image of the application: both write and delete in the volumes that they share
USER 1000:1000
EXPOSE 8090 8091
# The film maker is the other program of the image: its service has the entrypoint /films
ENTRYPOINT ["/recorder"]
