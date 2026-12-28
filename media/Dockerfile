# The image of the media programs of Knowii (#1938, ADR 0094): the recorder of the live rooms. compose.media.yaml runs it, beside the
# media server. It holds one program and nothing else: no shell, no package.
#
# Build:  docker build -t knowii-media:local media
# The version of the image is in media/VERSION. A change of what the image holds needs a new one.

# Pinned by digest, as in the Dockerfile of the application (#1661). tools/test/recorder.sh runs the tests in the same image
ARG GO_IMAGE=golang:1.26-bookworm@sha256:d82c8c8dab5c865232fec0667bc1d1e7796800739ec1cac0c9ba88dd744adeb0
FROM ${GO_IMAGE} AS build

WORKDIR /src
COPY go.mod go.sum ./
RUN go mod download && go mod verify
COPY . .
RUN CGO_ENABLED=0 go build -trimpath -ldflags '-s -w' -o /out/recorder ./cmd/recorder && mkdir /out/media-work
# The licences of the packages that are in the program
RUN go list -deps -f '{{with .Module}}{{if not .Main}}{{.Path}} {{.Dir}}{{end}}{{end}}' ./cmd/recorder | sort -u | while read -r path folder; do \
        mkdir -p "/out/licenses/$path" \
        && find "$folder" -maxdepth 1 -type f \( -iname 'licen[cs]e*' -o -iname 'notice*' -o -iname 'copying*' \) -exec cp {} "/out/licenses/$path/" \; \
        && [ -n "$(ls "/out/licenses/$path")" ] || { echo "No licence in $path"; exit 1; }; \
    done \
    && mkdir -p /out/licenses/go && cp /usr/local/go/LICENSE /out/licenses/go/

FROM scratch

LABEL org.opencontainers.image.title="Knowii media" \
      org.opencontainers.image.source="https://github.com/knowii-oss/knowii" \
      org.opencontainers.image.licenses="AGPL-3.0-only"

COPY --from=build /out/licenses /licenses
# A new volume gets the owner of this folder
COPY --from=build --chown=1000:1000 /out/media-work /media-work
COPY --from=build /out/recorder /recorder

# The user of the image of the application: both write and delete in the volume that they share
USER 1000:1000
EXPOSE 8090
ENTRYPOINT ["/recorder"]
