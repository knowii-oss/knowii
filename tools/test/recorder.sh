#!/usr/bin/env bash
# The media programs (#1938, ADR 0094): the checks and the tests of media/, in the stage "tools" of media/Dockerfile (Go, and the FFmpeg
# and the fonts of the film maker, #1939), and then the image itself. CI runs it (.github/workflows/rooms.yml). It needs Docker and no Go,
# and leaves nothing but the layers of the build. The first run builds FFmpeg, which takes some minutes.
#
#   bash tools/test/recorder.sh
#
# RECORDER_TEST_CACHE=<name> keeps the modules and the results of the build in the Docker volume <name>, for a faster second run.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$root"

vulnerabilities='golang.org/x/vuln/cmd/govulncheck@v1.6.0'
name="${RECORDER_TEST_NAME:-knowii-recorder-test}"
version="$(cat media/VERSION)"
cache=()
[ -z "${RECORDER_TEST_CACHE:-}" ] || cache=(--volume "$RECORDER_TEST_CACHE:/go-cache")

clean_up() {
  docker rm --force "$name" >/dev/null 2>&1 || true
  docker image rm "$name:local" "$name:tools" >/dev/null 2>&1 || true
}
trap clean_up EXIT

fail() {
  echo "recorder.sh: $1" >&2
  exit 1
}

echo '== FFmpeg'
docker build --quiet --target tools --tag "$name:tools" media >/dev/null
# Each part that is no Go package, and the day of its release. The film maker reads what browsers sent, so an old one is worth a look:
# documentation/architecture/film-maker.md says where new releases are
docker run --rm --name "$name" "$name:tools" bash -euc '
  for source in /licenses/*/SOURCE; do
    day="$(sed -n "s/^Date: //p" "$source")"
    echo "$(sed -n "s/^Source: //p" "$source"), of $day, $((($(date +%s) - $(date --date="$day" +%s)) / 86400)) days old"
  done'

echo '== The checks and the tests'
docker run --rm --name "$name" --cpus "${RECORDER_TEST_CPUS:-$(nproc)}" "${cache[@]}" --volume "$root/media:/src:ro" --workdir /src \
  --env GOMODCACHE=/go-cache/modules --env GOCACHE=/go-cache/build --env GOFLAGS=-mod=readonly \
  "$name:tools" bash -euc '
    unformatted="$(gofmt -l cmd internal ./*.go)"
    [ -z "$unformatted" ] || { echo "Run gofmt on: $unformatted"; exit 1; }
    go mod tidy -diff
    go vet ./...
    go test -race -timeout 20m ./...
    go run '"$vulnerabilities"' ./...
  '

echo '== The image'
docker build --quiet --tag "$name:local" media >/dev/null
[ "$(docker image inspect --format '{{.Config.User}}' "$name:local")" = 1000:1000 ] || fail 'the image has another user'
files="$(docker create --name "$name" "$name:local" >/dev/null && docker export "$name" | tar --list | sort)"
more="$(grep --invert-match --extended-regexp '^(licenses/|fonts/(Noto[A-Za-z-]+\.(ttf|otf))?$|media-(work|films)/$|dev/|etc/|proc/|sys/|\.dockerenv$)' <<<"$files" | xargs)"
[ "$more" = 'ffmpeg films recorder' ] || fail "the image holds something else than its programs: $more"
for part in ffmpeg x264 freetype harfbuzz fribidi glibc; do
  grep --quiet "^licenses/$part/SOURCE$" <<<"$files" || fail "the image does not say where the source of $part is"
done
for licence in ffmpeg/COPYING.GPLv3 noto/LICENSE; do
  grep --quiet --line-regexp --fixed-strings "licenses/$licence" <<<"$files" || fail "a licence is not in the image: $licence"
done
docker rm "$name" >/dev/null

# settings <process>: what FFmpeg reads of the settings of a process
settings() {
  docker exec "$name" /ffmpeg -v error -nostdin -y -f rawvideo -pixel_format gray -video_size 1x1 -i "/proc/$1/environ" -f rawvideo /dev/stdout 2>&1 | tr -d '\0' || true
}

# Without its settings a program stops, and says which one. With them it is ready, and says its version
declare -A secret=([recorder]=MEDIA_SECRET [films]=FILMS_SECRET)
for program in recorder films; do
  if message="$(docker run --rm --name "$name" --entrypoint "/$program" "$name:local" 2>&1)"; then
    fail "$program starts without a secret"
  fi
  [[ "$message" == *"${secret[$program]}"* ]] || fail "$program does not name the setting: $message"
  docker run --detach --name "$name" --entrypoint "/$program" --network none --read-only --cap-drop ALL \
    --tmpfs /media-work:uid=1000,gid=1000 --tmpfs /media-films:uid=1000,gid=1000 \
    --env "${secret[$program]}=$(printf 'x%.0s' {1..32})" --env MEDIA_SERVER_URL=ws://livekit:7880 "$name:local" >/dev/null
  for try in $(seq 1 20); do
    if docker exec "$name" "/$program" health; then
      break
    fi
    [ "$try" -lt 20 ] || fail "$program is not ready: $(docker logs --tail 3 "$name" 2>&1)"
    sleep 0.5
  done
  if [ "$program" = films ]; then
    # FFmpeg runs as the same user. It can read its own settings, and not the ones of the film maker
    [[ "$(settings self)" == *FILMS_SECRET=x* ]] || fail 'FFmpeg does not read a file of /proc, so the next line says nothing'
    [[ "$(settings 1)" == *'Permission denied'* ]] || fail 'the film maker does not keep its settings to itself'
  fi
  docker stop "$name" >/dev/null
  [ "$(docker inspect --format '{{.State.ExitCode}}' "$name")" = 0 ] || fail "$program does not end by itself"
  [[ "$(docker logs "$name" 2>&1)" == *"\"version\":\"$version\""* ]] || fail "$program does not say the version $version"
  docker rm "$name" >/dev/null
done

echo '== All good'
