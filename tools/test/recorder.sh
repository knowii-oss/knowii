#!/usr/bin/env bash
# The media programs (#1938, ADR 0094): the checks and the tests of media/, in the Go image that media/Dockerfile names, and then the
# image itself. CI runs it (.github/workflows/rooms.yml). It needs Docker and no Go, and leaves nothing.
#
#   bash tools/test/recorder.sh
#
# RECORDER_TEST_CACHE=<name> keeps the modules and the results of the build in the Docker volume <name>, for a faster second run.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$root"

vulnerabilities='golang.org/x/vuln/cmd/govulncheck@v1.6.0'
name="${RECORDER_TEST_NAME:-knowii-recorder-test}"
go_image="$(sed -n 's/^ARG GO_IMAGE=//p' media/Dockerfile)"
version="$(cat media/VERSION)"
cache=()
[ -z "${RECORDER_TEST_CACHE:-}" ] || cache=(--volume "$RECORDER_TEST_CACHE:/go-cache")

clean_up() {
  docker rm --force "$name" >/dev/null 2>&1 || true
  docker image rm "$name:local" >/dev/null 2>&1 || true
}
trap clean_up EXIT

fail() {
  echo "recorder.sh: $1" >&2
  exit 1
}

echo '== The checks and the tests'
[ -n "$go_image" ] || fail 'media/Dockerfile has no GO_IMAGE'
docker run --rm --name "$name" --cpus "${RECORDER_TEST_CPUS:-$(nproc)}" "${cache[@]}" --volume "$root/media:/src:ro" --workdir /src \
  --env GOMODCACHE=/go-cache/modules --env GOCACHE=/go-cache/build --env GOFLAGS=-mod=readonly \
  "$go_image" bash -euc '
    unformatted="$(gofmt -l cmd internal ./*.go)"
    [ -z "$unformatted" ] || { echo "Run gofmt on: $unformatted"; exit 1; }
    go mod tidy -diff
    go vet ./...
    go test -race ./...
    go run '"$vulnerabilities"' ./...
  '

echo '== The image'
docker build --quiet --tag "$name:local" media >/dev/null
[ "$(docker image inspect --format '{{.Config.User}}' "$name:local")" = 1000:1000 ] || fail 'the image has another user'
files="$(docker create --name "$name" "$name:local" >/dev/null && docker export "$name" | tar --list | grep --invert-match --extended-regexp '^(licenses/|media-work/$|dev/|etc/|proc/|sys/|\.dockerenv$)')"
[ "$files" = recorder ] || fail "the image holds more than the program: $files"
docker rm "$name" >/dev/null

# Without its settings it stops, and says which one. With them it is ready, and says its version
if message="$(docker run --rm --name "$name" "$name:local" 2>&1)"; then
  fail 'it starts without a secret'
fi
[[ "$message" == *MEDIA_SECRET* ]] || fail "it does not name the setting: $message"
docker run --detach --name "$name" --network none --read-only --cap-drop ALL --tmpfs /media-work:uid=1000,gid=1000 \
  --env MEDIA_SECRET="$(printf 'x%.0s' {1..32})" --env MEDIA_SERVER_URL=ws://livekit:7880 "$name:local" >/dev/null
for try in $(seq 1 20); do
  if docker exec "$name" /recorder health; then
    break
  fi
  [ "$try" -lt 20 ] || fail 'it is not ready'
  sleep 0.5
done
docker stop "$name" >/dev/null
[ "$(docker inspect --format '{{.State.ExitCode}}' "$name")" = 0 ] || fail 'it does not end by itself'
[[ "$(docker logs "$name" 2>&1)" == *"\"version\":\"$version\""* ]] || fail "it does not say the version $version"

echo '== All good'
