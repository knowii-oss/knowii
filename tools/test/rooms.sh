#!/usr/bin/env bash
# The media server for real (#1930, ADR 0092): starts compose.media.yaml as it ships beside a small application project, and runs
# the contract test of the media server against it. CI runs it (.github/workflows/rooms.yml). It needs Docker, and leaves nothing.
#
#   bash tools/test/rooms.sh
#
# With PHP in the development container (Sail), from the root of the repository:
#
#   ROOMS_TEST_HOST=host.docker.internal \
#   ROOMS_TEST_PEST='docker compose exec -T -e ROOMS_TEST_API_URL -e ROOMS_TEST_API_KEY -e ROOMS_TEST_API_SECRET -e ROOMS_TEST_MESSAGES laravel.test php vendor/bin/pest' \
#   bash tools/test/rooms.sh
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$root"

# The guest: a program of the maker of the media server that joins and sends a picture, as a browser does
guest_image='livekit/livekit-cli:v3.0.2@sha256:c9b4ac38e81d7eecb261ae7854e53750e1519e1d3f16239d56f4fadd25f8620c'
project="${ROOMS_TEST_PROJECT:-knowii-rooms-test}"
host="${ROOMS_TEST_HOST:-127.0.0.1}"
read -r -a pest <<<"${ROOMS_TEST_PEST:-php vendor/bin/pest}"
port="${ROOMS_TEST_PORT:-13402}"

folder="$(mktemp -d)"
guest=''
app=(docker compose --project-directory "$folder/app" --file "$folder/app/compose.yaml")
media=(docker compose --project-directory "$folder/media" --file "$folder/media/compose.media.yaml" --profile rooms)

clean_up() {
  if [ -n "$guest" ]; then
    kill "$guest" 2>/dev/null || true
    wait "$guest" 2>/dev/null || true
  fi
  docker rm --force "$project-guest" >/dev/null 2>&1 || true
  "${media[@]}" down --volumes >/dev/null 2>&1 || true
  "${app[@]}" down --volumes >/dev/null 2>&1 || true
  rm -rf "$folder"
}
trap clean_up EXIT

fail() {
  echo "rooms.sh: $1" >&2
  exit 1
}

mkdir "$folder/app" "$folder/media"
cp compose.media.yaml "$folder/media/"
secret="$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')"

# The two folders of a server. The application is a container with the image that is there already: it answers 200 to each message
# of the media server, and keeps it
image="$(sed -n 's/^    image: \(livekit\/livekit-server:.*\)$/\1/p' compose.media.yaml)"
printf 'COMPOSE_PROJECT_NAME=%s\n' "$project" >"$folder/app/.env"
cat >"$folder/app/keep-message.sh" <<'KEEP'
file="$(mktemp /tmp/message.XXXXXX)"
length=0
while IFS= read -r line; do
  printf '%s\n' "$line" >>"$file"
  line="$(printf '%s' "$line" | tr -d '\r')"
  case "$line" in
    [Cc]ontent-[Ll]ength:*) length="${line##*: }" ;;
    '') break ;;
  esac
done
head -c "$length" >>"$file"
printf 'HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n'
KEEP
cat >"$folder/app/compose.yaml" <<YAML
name: \${COMPOSE_PROJECT_NAME}
services:
  app:
    image: $image
    entrypoint: ['nc', '-lk', '-p', '8000', '-e', 'sh', '/keep-message.sh']
    volumes: ['./keep-message.sh:/keep-message.sh:ro']
    init: true
YAML
cat >"$folder/media/.env" <<ENV
KNOWII_PROJECT=$project
KNOWII_ROOMS_PORT=$port
ROOMS_API_KEY=rooms-test
ROOMS_API_SECRET=$secret
ROOMS_NODE_IP=127.0.0.1
ROOMS_TCP_PORT=17881
ROOMS_UDP_PORT=17882
ROOMS_RELAY_PORT=13478
ENV

echo '== The start, beside the application'
"${app[@]}" up --detach --wait
"${media[@]}" up --detach --wait
container="$("${media[@]}" ps --quiet livekit)"

echo '== The application reaches the media server by its name'
[ "$("${app[@]}" exec -T app wget --quiet --output-document=- http://livekit:7880/ </dev/null)" = OK ] || fail 'no answer at http://livekit:7880'

echo '== The contract, in memory and for real'
docker pull --quiet "$guest_image" >/dev/null
# The guest tries until the test makes its room
while true; do
  docker run --rm --name "$project-guest" --network host \
    --env LIVEKIT_URL="ws://127.0.0.1:$port" --env LIVEKIT_API_KEY=rooms-test --env LIVEKIT_API_SECRET="$secret" --env LIVEKIT_LEGACY_AUTH=1 \
    "$guest_image" room join --identity rooms-test-guest --publish-demo contract-guest || true
  sleep 1
done >"$folder/guest.log" 2>&1 &
guest=$!
export ROOMS_TEST_API_URL="http://$host:$port" ROOMS_TEST_API_KEY=rooms-test ROOMS_TEST_API_SECRET="$secret"
"${pest[@]}" --fail-on-skipped tests/Unit/MediaServerContractTest.php </dev/null || {
  tail --lines 20 "$folder/guest.log" >&2
  fail 'the contract test failed'
}

echo '== The messages of the media server have a signature that the application knows'
# They come one after the other, a moment after what they tell. The few with the longest attributes are left out: all the messages go
# to the test in one variable
for try in $(seq 1 30); do
  if "${app[@]}" exec -T app sh -c 'cat /tmp/message.* | grep -q participant_joined' </dev/null; then
    break
  fi
  [ "$try" -lt 30 ] || fail 'no message about the guest'
  sleep 1
done
sleep 1
ROOMS_TEST_MESSAGES="$("${app[@]}" exec -T app find /tmp -name 'message.*' -size -20k -exec cat {} + </dev/null | base64 | tr -d '\n')"
export ROOMS_TEST_MESSAGES
"${pest[@]}" --fail-on-skipped tests/Unit/RoomWebhookSignatureTest.php </dev/null || fail 'the test of the messages failed'

echo '== An update of the application leaves the media server alone'
"${app[@]}" up --detach --wait --force-recreate --remove-orphans
[ "$("${media[@]}" ps --quiet livekit)" = "$container" ] || fail 'the container of the media server is another one'
[ "$(docker inspect --format '{{.State.Running}} {{.RestartCount}}' "$container")" = 'true 0' ] || fail 'the media server stopped'

echo '== The log of the media server names nobody and no room'
docker logs "$container" >"$folder/media.log" 2>&1 || fail 'the log of the media server could not be read'
if grep --extended-regexp 'rooms-test-guest|contract-|first|second' "$folder/media.log"; then
  fail 'the log holds a person or a room'
fi

echo '== All good'
