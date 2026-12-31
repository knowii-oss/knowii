#!/usr/bin/env bash
# The media server, the recorder and the film maker for real (#1930, ADR 0092, #1938, ADR 0094, #1939): starts compose.media.yaml as it ships
# beside a small application project, and runs the contract tests of all three against it. CI runs it (.github/workflows/rooms.yml). It needs Docker, Node
# with the packages of the front end, and Chrome (CHROME_PATH, or google-chrome), and leaves nothing.
#
#   bash tools/test/rooms.sh
#
# With PHP in the development container (Sail), from the root of the repository:
#
#   ROOMS_TEST_HOST=host.docker.internal \
#   ROOMS_TEST_PEST='docker compose exec -T -e ROOMS_TEST_API_URL -e ROOMS_TEST_API_KEY -e ROOMS_TEST_API_SECRET -e ROOMS_TEST_MESSAGES -e ROOMS_TEST_RECORDER_URL -e ROOMS_TEST_RECORDER_SECRET -e ROOMS_TEST_FILMS_URL -e ROOMS_TEST_FILMS_SECRET -e ROOMS_TEST_FILES laravel.test php vendor/bin/pest' \
#   bash tools/test/rooms.sh
# ROOMS_TEST_CACHE=<name> keeps the modules of Go in the Docker volume <name>, for a faster second run.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$root"

# The guest: a program of the maker of the media server that joins and sends a picture, as a browser does
guest_image='livekit/livekit-cli:v3.0.2@sha256:c9b4ac38e81d7eecb261ae7854e53750e1519e1d3f16239d56f4fadd25f8620c'
# It makes the voice of two guests, and looks at the files of the recorder
ffmpeg_image='mwader/static-ffmpeg:7.1.1@sha256:11a44711684c0b9f754c047dcd64235b8b52deab251bd0e0a86f22faa160749c'
project="${ROOMS_TEST_PROJECT:-knowii-rooms-test}"
host="${ROOMS_TEST_HOST:-127.0.0.1}"
go_image="$(sed -n 's/^ARG GO_IMAGE=//p' media/Dockerfile)"
cache=()
[ -z "${ROOMS_TEST_CACHE:-}" ] || cache=(--volume "$ROOMS_TEST_CACHE:/go-cache")
read -r -a pest <<<"${ROOMS_TEST_PEST:-php vendor/bin/pest}"
port="${ROOMS_TEST_PORT:-13402}"
recorder_port="${ROOMS_TEST_RECORDER_PORT:-13490}"
films_port="${ROOMS_TEST_FILMS_PORT:-13491}"
# Three ports that nobody has now, so that two runs on one machine go side by side. They are below the ones that Linux gives by itself
read -r tcp_port udp_port relay_port < <(
  node <<'JS'
const opens = (one, listens) => new Promise((done) => listens(one.once('error', () => done(false)), () => one.close(() => done(true))));
const isFree = async (port) =>
  (await opens(require('node:net').createServer(), (one, then) => one.listen(port, then))) &&
  (await opens(require('node:dgram').createSocket('udp4'), (one, then) => one.bind(port, then)));
(async () => {
  const ports = new Set();
  while (ports.size < 3) {
    const port = 20000 + Math.floor(Math.random() * 10000);
    if (await isFree(port)) ports.add(port);
  }
  console.log(...ports);
})();
JS
)

folder="$(mktemp -d)"
# Where PHP finds a copy of the recordings: Git ignores this folder, and the development container sees it
files="storage/framework/testing/$project"
built=''
app=(docker compose --project-directory "$folder/app" --file "$folder/app/compose.yaml")
media=(docker compose --project-directory "$folder/media" --file "$folder/media/compose.media.yaml" --profile rooms --profile recordings --profile films)

clean_up() {
  docker rm --force "$project-guest" "$project-yes" "$project-no" "$project-low" "$project-middle" "$project-high" "$project-red" "$project-green" "$project-blue" "$project-routes" >/dev/null 2>&1 || true
  "${media[@]}" down --volumes >/dev/null 2>&1 || true
  "${app[@]}" down --volumes >/dev/null 2>&1 || true
  [ -z "$built" ] || docker image rm "$built" >/dev/null 2>&1 || true
  rm -rf "$folder" "$files"
}
trap clean_up EXIT

fail() {
  echo "rooms.sh: $1" >&2
  exit 1
}

mkdir "$folder/app" "$folder/media"
cp compose.media.yaml "$folder/media/"
secret="$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')"
recorder_secret="$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')"
films_secret="$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')"

# The image of the recorder and of the film maker comes from this folder, under the name that the file asks for: its version can be a new one
recorder_image="$(sed -n 's/^    image: \(ghcr.io\/knowii-oss\/knowii-media:.*\)$/\1/p' compose.media.yaml | sort -u)"
docker image inspect "$recorder_image" >/dev/null 2>&1 || built="$recorder_image"
docker build --quiet --tag "$recorder_image" media >/dev/null

# The two folders of a server. The application is a container with the image that is there already: it answers 200 to each message
# of the media server, and keeps it. The other two lead the calls of PHP to the recorder and to the film maker, which have no port of their own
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
    volumes: ['./keep-message.sh:/keep-message.sh:ro', 'media-work:/media-work', 'media-films:/media-films']
    networks: [default, media]
    init: true
  way-in:
    image: $image
    entrypoint: ['nc', '-lk', '-p', '8090', '-e', 'nc', 'recorder', '8090']
    ports: ['127.0.0.1:$recorder_port:8090']
    networks: [default, media]
    init: true
  way-to-films:
    image: $image
    entrypoint: ['nc', '-lk', '-p', '8091', '-e', 'nc', 'films', '8091']
    ports: ['127.0.0.1:$films_port:8091']
    networks: [default, media]
    init: true
networks:
  media:
    internal: true
volumes:
  media-work:
  media-films:
YAML
cat >"$folder/media/.env" <<ENV
KNOWII_PROJECT=$project
KNOWII_ROOMS_PORT=$port
ROOMS_API_KEY=rooms-test
ROOMS_API_SECRET=$secret
ROOMS_NODE_IP=127.0.0.1
ROOMS_RELAY_DENY=1.0.0.1/32
ROOMS_TCP_PORT=$tcp_port
ROOMS_UDP_PORT=$udp_port
ROOMS_RELAY_PORT=$relay_port
MEDIA_SECRET=$recorder_secret
FILMS_SECRET=$films_secret
ENV

echo '== The start, beside the application'
"${app[@]}" up --detach --wait
# The image of the application gives the volumes their owner
"${app[@]}" exec -T app chown 1000:1000 /media-work /media-films </dev/null
"${media[@]}" up --detach --wait
container="$("${media[@]}" ps --quiet livekit)"
recorder="$("${media[@]}" ps --quiet recorder)"
films="$("${media[@]}" ps --quiet films)"

# It changes the routes of the media server. One container that stays: a new one for each command is a load for Docker
docker run --detach --init --name "$project-routes" --network "container:$container" --user 0 --cap-add NET_ADMIN --entrypoint sleep "$image" infinity >/dev/null
# What Docker says about the gateway of a network without a way out is no address: nothing, and "invalid IP" since version 29
an_address='[0-9]+([.][0-9]+){3}'
# What a browser meets on a bad day: no packet of the media server comes back to it, or the media server starts again
cat >"$folder/network.sh" <<NETWORK
set -euo pipefail
fail() {
  echo "network.sh: \$1" >&2
  exit 1
}
route() { docker exec "$project-routes" ip route "\$@"; }
# The host has an address in each network of the media server, also in the one without a way out: a browser on Linux uses them all
addresses() {
  docker inspect --format '{{range .NetworkSettings.Networks}}{{println .NetworkID}}{{end}}' "$container" | grep . \\
    | xargs docker network inspect --format '{{range .IPAM.Config}}{{println .Gateway}}{{end}}' | grep --line-regexp --extended-regexp '$an_address'
}
# Everything that is cut comes back, also after a cut that stopped in the middle
back() {
  local address cut
  cut="\$(route)" || return 1
  for address in \$(sed -n 's/^blackhole \([0-9.]*\).*/\1/p' <<<"\$cut"); do
    route del blackhole "\$address/32" || return 1
  done
}
case "\$1" in
  cut)
    addresses="\$(addresses)" || fail 'the networks of the media server have no address to cut'
    for address in \$addresses; do
      route add blackhole "\$address/32" && continue
      back || fail "\$address was not cut, and the network did not come back"
      fail "\$address was not cut, and the network is back"
    done
    ;;
  back) back || fail 'the network did not come back' ;;
  restart)
    docker restart "$container" >/dev/null
    # The network of before is gone
    docker restart "$project-routes" >/dev/null
    for try in \$(seq 1 60); do
      if curl --silent --fail --max-time 2 http://127.0.0.1:$port/ >/dev/null; then exit 0; fi
      sleep 0.5
    done
    fail 'the media server did not start again'
    ;;
esac
NETWORK

echo '== The application reaches the media server by its name'
[ "$("${app[@]}" exec -T app wget --quiet --output-document=- http://livekit:7880/ </dev/null)" = OK ] || fail 'no answer at http://livekit:7880'

echo '== The contract, in memory and for real'
docker pull --quiet "$guest_image" >/dev/null
docker pull --quiet "$ffmpeg_image" >/dev/null
# A guest tries until the test makes its room, and comes back. Its image has no shell, so its program runs in the image of Go: one container
# for each guest, which stays
mkdir "$folder/guest"
docker create --name "$project-guest" "$guest_image" >/dev/null
docker cp --quiet "$project-guest:/lk" "$folder/guest/lk"
docker rm "$project-guest" >/dev/null
guest() {
  local name="$1"
  shift
  docker run --detach --init --name "$project-$name" --network host --volume "$folder/guest:/guest:ro" \
    --env LIVEKIT_URL="ws://127.0.0.1:$port" --env LIVEKIT_API_KEY=rooms-test --env LIVEKIT_API_SECRET="$secret" --env LIVEKIT_LEGACY_AUTH=1 \
    --entrypoint sh "$go_image" -c 'while true; do /guest/lk room join --publish-demo "$@"; sleep 1; done' sh --identity "rooms-test-$name" "$@" >/dev/null
}
guest guest contract-guest
export ROOMS_TEST_API_URL="http://$host:$port" ROOMS_TEST_API_KEY=rooms-test ROOMS_TEST_API_SECRET="$secret"
"${pest[@]}" --fail-on-skipped tests/Unit/MediaServerContractTest.php </dev/null || {
  docker logs --tail 20 "$project-guest" >&2
  fail 'the contract test failed'
}

echo '== The messages of the media server have a signature that the application knows'
# They come one after the other, a moment after what they tell. The longest ones are left out: all the messages go to the test in one
# variable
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

docker rm --force "$project-guest" >/dev/null

echo '== The page of a live room, in a browser (#1933)'
# After the test of the messages: the many people of this one would make them too long for one variable
unset ROOMS_TEST_MESSAGES
# The browser runs here, never on the host of PHP. The places come from our own class: the command of Pest without "vendor/bin/pest"
ROOMS_TEST_PAGE_URL="ws://127.0.0.1:$port" ROOMS_TEST_TCP_PORT="$tcp_port" ROOMS_TEST_UDP_PORT="$udp_port" \
  ROOMS_TEST_NETWORK="bash $folder/network.sh" ROOMS_TEST_PHP="${pest[*]:0:${#pest[@]}-1}" node tools/test/room-browser.mjs </dev/null || fail 'the contract of the page failed'

echo '== The recorder stores who said yes, for real'
docker run --rm --network none --user "$(id -u):$(id -g)" --volume "$folder/guest:/guest" "$ffmpeg_image" \
  -loglevel error -f lavfi -i 'sine=frequency=440:duration=900' -ac 1 -ar 48000 -c:a libopus -b:a 24k -page_duration 20000 /guest/voice.ogg
guest yes --publish /guest/voice.ogg contract-recorded
guest no --publish /guest/voice.ogg contract-recorded
export ROOMS_TEST_RECORDER_URL="http://$host:$recorder_port" ROOMS_TEST_RECORDER_SECRET="$recorder_secret"
"${pest[@]}" --fail-on-skipped tests/Unit/RecorderContractTest.php </dev/null || {
  docker logs --tail 20 "$project-yes" >&2
  docker logs --tail 20 "$recorder" >&2
  fail 'the contract test of the recorder failed'
}

echo '== No file holds the voice of a person without a yes (#1939)'
declare -A pitches=([low]=330 [middle]=550 [high]=770)
for name in low middle high; do
  docker run --rm --network none --user "$(id -u):$(id -g)" --volume "$folder/guest:/guest" "$ffmpeg_image" \
    -loglevel error -f lavfi -i "sine=frequency=${pitches[$name]}:duration=900" -ac 1 -ar 48000 -c:a libopus -b:a 24k -page_duration 20000 "/guest/$name.ogg"
  guest "$name" --publish "/guest/$name.ogg" contract-voices
done
mkdir -p "$files"
chmod a+rwx "$files"
voices() {
  ROOMS_TEST_FILES="$files" "${pest[@]}" --fail-on-skipped --filter "$1" tests/Unit/RecordingOfVoicesTest.php </dev/null || {
    docker logs --tail 20 "$project-low" >&2
    docker logs --tail 20 "$recorder" >&2
    fail "$2"
  }
}
voices 'begins with the voices' 'the recorder does not begin with the voices'
# Two lines break: the program of the guest goes without a word, and its container starts it again
for name in low high; do docker exec "$project-$name" pkill -KILL lk || fail "the line of $name did not break"; done
voices 'follows each answer after a cut' 'the recorder does not follow the answers'
# How loud one height is in a file, in decibels below the loudest sound
loudness() {
  docker run --rm --network none --volume "$root/$files/recordings/voices0000001:/files:ro" "$ffmpeg_image" -hide_banner -nostats -i "/files/$1" \
    -af "bandpass=f=$2:width_type=h:w=20,bandpass=f=$2:width_type=h:w=20,volumedetect" -f null - 2>&1 | sed -n 's/.*mean_volume: -\([0-9]*\).*/\1/p'
}
docker cp --quiet "$recorder:/media-work/." "$files/"
chmod -R a+rwX "$files"
voices 'the time of their yes' 'the list of the voices is not good'
heard=0
while read -r file person; do
  for name in low middle high; do
    loud="$(loudness "$file" "${pitches[$name]}")"
    [ -n "$loud" ] || fail "nobody can listen to $file"
    if [ "$name" = "$person" ]; then
      [ "$loud" -lt 35 ] || fail "$file does not hold the voice of its person ($loud dB down)"
    else
      [ "$loud" -gt 55 ] || fail "$file holds the voice of somebody else ($loud dB down)"
    fi
  done
  heard=$((heard + 1))
done < <(grep . "$files/heard.txt")
[ "$heard" -eq "$(find "$files/recordings/voices0000001" -name '*.mkv' | wc -l)" ] || fail 'a file is in no list'
docker rm --force "$project-low" "$project-middle" "$project-high" >/dev/null

echo '== A film shows and plays nobody without a yes (#1939)'
# One color and one height for each guest. A whole picture each second: this guest makes none when somebody asks. The noise
# gives each picture some bytes, as a camera does
declare -A sounds=([red]=low [green]=middle [blue]=high)
for name in red green blue; do
  docker run --rm --network none --user "$(id -u):$(id -g)" --volume "$folder/guest:/guest" "$ffmpeg_image" \
    -loglevel error -f lavfi -i "color=c=$name:s=640x360:r=15:d=120,noise=alls=24:allf=t" -c:v libvpx -deadline realtime -cpu-used 8 -b:v 400k -g 15 "/guest/$name.ivf"
  docker run --detach --init --name "$project-$name" --network host --volume "$folder/guest:/guest:ro" \
    --env LIVEKIT_URL="ws://127.0.0.1:$port" --env LIVEKIT_API_KEY=rooms-test --env LIVEKIT_API_SECRET="$secret" --env LIVEKIT_LEGACY_AUTH=1 \
    --entrypoint sh "$go_image" -c 'while true; do /guest/lk room join "$@"; sleep 1; done' sh \
    --identity "rooms-test-$name" --fps 15 --publish "/guest/$name.ivf" --publish "/guest/${sounds[$name]}.ogg" contract-film >/dev/null
done
export ROOMS_TEST_FILMS_URL="http://$host:$films_port" ROOMS_TEST_FILMS_SECRET="$films_secret"
film() {
  ROOMS_TEST_FILES="$files" "${pest[@]}" --fail-on-skipped "$@" </dev/null || {
    docker logs --tail 20 "$films" >&2
    fail 'the film is not good'
  }
}
film --filter 'the recorder stores one person the whole time' tests/Unit/RecordingOfAFilmTest.php
docker rm --force "$project-red" "$project-green" "$project-blue" >/dev/null
docker cp --quiet "$recorder:/media-work/." "$files/"
chmod -R a+rwX "$files"
film tests/Unit/FilmMakerContractTest.php
# Each picture as 160 by 90 points without a mix of two colors, and the sound with 8,000 numbers a second
docker cp --quiet "$films:/media-films/contractfilm0001/film.mp4" "$files/film.mp4"
docker run --rm --network none --user "$(id -u):$(id -g)" --volume "$root/$files:/files" "$ffmpeg_image" -loglevel error -i /files/film.mp4 \
  -map 0:v -vf scale=160:90:flags=neighbor -pix_fmt rgb24 -f rawvideo /files/film.rgb -map 0:a -ac 1 -ar 8000 -f s16le /files/film.pcm || fail 'the film does not play'
chmod -R a+rwX "$files"
film --filter 'no picture and no sound of the film' tests/Unit/RecordingOfAFilmTest.php
"${app[@]}" exec -T --user 1000:1000 app rm -r /media-films/contractfilm0001 </dev/null || fail 'the application cannot delete the film'

echo '== A stop by force leaves files that play'
"${pest[@]}" --fail-on-skipped --filter 'begins and goes on' tests/Unit/RecordingByForceTest.php </dev/null || fail 'no recording to stop'

echo '== While the media server is silent, nobody is stored'
# No packet of the media server comes to the recorder, and no connection is closed
recorder_address="$(docker inspect --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$recorder")"
route() { docker exec "$project-routes" ip route "$1" blackhole "$recorder_address/32"; }
state_becomes() {
  local state try
  for try in $(seq 1 "$2"); do
    state="$(curl --silent --max-time 5 --header "Authorization: Bearer $recorder_secret" "http://127.0.0.1:$recorder_port/recordings/forced0000001" || true)"
    [[ "$state" != *'"state":"recording"'*"$1"* ]] || return 0
    sleep 0.5
  done
  fail "the state is $state after ${2} looks, and not $1"
}
route add
state_becomes '"people":0,"away":true' 16
route del
state_becomes '"people":1,"away":false' 50
# What came after it goes to the disk too
sleep 7

echo '== The stop by force'
docker kill --signal KILL "$recorder" >/dev/null
"${media[@]}" up --detach --wait
rm -rf "$files"
mkdir -p "$files"
docker cp --quiet "$recorder:/media-work/." "$files/"
chmod -R a+rX "$files"
ROOMS_TEST_FILES="$files" "${pest[@]}" --fail-on-skipped --filter 'after the force' tests/Unit/RecordingByForceTest.php </dev/null || fail 'the list or the files are not good'
parts=0
for file in "$files"/recordings/forced0000001/*.mkv; do
  docker run --rm --network none --volume "$root/$files/recordings/forced0000001:/files:ro" "$ffmpeg_image" -v fatal -xerror -i "/files/${file##*/}" -f null - \
    || fail "a file does not play: ${file##*/}"
  parts=$((parts + 1))
done
[ "$parts" -ge 2 ] || fail 'the voice and the picture are not both there'

echo '== The recorder and the film maker have no way out, and the relay has no way in'
[ "$(docker network inspect --format '{{.Internal}}' "${project}_media")" = true ] || fail 'the network of the recorder has a way out'
for one in "$recorder" "$films"; do
  [ "$(docker inspect --format '{{len .NetworkSettings.Networks}} {{len .HostConfig.PortBindings}}' "$one")" = '1 0' ] || fail 'the recorder or the film maker has another network or a port'
done
# The film maker reads the recordings, and has one secret
[ "$(docker inspect --format '{{range .Mounts}}{{.Destination}} {{.RW}} {{end}}' "$films" | tr ' ' '\n' | paste -d ' ' - - | sort | tr '\n' ' ')" = '  /media-films true /media-work false ' ] || fail 'the film maker has other volumes'
if docker inspect --format '{{json .Config.Env}}' "$films" | grep --extended-regexp "$secret|$recorder_secret" >/dev/null; then
  fail 'the film maker has a secret of another program'
fi
if docker run --rm --network "container:$recorder" --entrypoint ip "$image" route | grep default; then
  fail 'the recorder has a way out'
fi
inside="$(docker inspect --format '{{range .NetworkSettings.Networks}}{{println .IPAddress}}{{println .Gateway}}{{end}}' "$container" "$recorder" "$("${app[@]}" ps --quiet app)" | grep --line-regexp --extended-regexp "$an_address" | tr '\n' ' ')"
# With the address that the .env names
inside="$inside 1.0.0.1"
place="$(docker run --rm --env LIVEKIT_API_KEY=rooms-test --env LIVEKIT_API_SECRET="$secret" --env LIVEKIT_LEGACY_AUTH=1 "$guest_image" \
  token create --join --room contract-recorded --identity rooms-test-relay --valid-for 5m --token-only)"
docker run --rm --network host --volume "$root/media:/src:ro" --workdir /src "${cache[@]}" \
  --env GOMODCACHE=/go-cache/modules --env GOCACHE=/go-cache/build --env GOFLAGS=-mod=readonly \
  --env RELAY_TEST_PLACE="ws://127.0.0.1:$port/rtc?protocol=15&access_token=$place" --env RELAY_TEST_ADDRESS="127.0.0.1:$relay_port" --env RELAY_TEST_INSIDE="$inside" \
  "$go_image" go test -count=1 -run TestTheRelayLeadsToNoAddressInside ./internal/room || fail 'the relay leads inside'

echo '== After an outage the recorder knows who is there now, and a guest sees nothing of what it writes'
docker run --rm --network host --volume "$root/media:/src:ro" --workdir /src "${cache[@]}" \
  --env GOMODCACHE=/go-cache/modules --env GOCACHE=/go-cache/build --env GOFLAGS=-mod=readonly \
  --env RESUME_TEST_URL="ws://127.0.0.1:$port" --env RESUME_TEST_KEY=rooms-test --env RESUME_TEST_SECRET="$secret" \
  "$go_image" go test -count=1 -run 'TestThePeopleAreOfNowWhenItIsBack|TestAGuestSeesNothingOfTheRecorder' ./internal/room || fail 'what was before counted after an outage, or a guest sees or writes too much'

echo '== The application deletes a recording'
"${app[@]}" exec -T --user 1000:1000 app rm -r /media-work/recordings/forced0000001 </dev/null || fail 'the application cannot delete the files'

echo '== An update of the application leaves the media server alone'
"${app[@]}" up --detach --wait --force-recreate --remove-orphans
[ "$("${media[@]}" ps --quiet livekit)" = "$container" ] || fail 'the container of the media server is another one'
[ "$("${media[@]}" ps --quiet recorder)" = "$recorder" ] || fail 'the container of the recorder is another one'
[ "$("${media[@]}" ps --quiet films)" = "$films" ] || fail 'the container of the film maker is another one'
for one in "$container" "$recorder" "$films"; do
  [ "$(docker inspect --format '{{.State.Running}} {{.RestartCount}}' "$one")" = 'true 0' ] || fail 'a media service stopped'
done

echo '== The logs name nobody and no room'
docker logs "$container" >"$folder/media.log" 2>&1 || fail 'the log of the media server could not be read'
docker logs "$recorder" >"$folder/recorder.log" 2>&1 || fail 'the log of the recorder could not be read'
docker logs "$films" >"$folder/films.log" 2>&1 || fail 'the log of the film maker could not be read'
grep --quiet forced0000001 "$folder/recorder.log" || fail 'the log of the recorder does not name the recording'
grep --quiet contractfilm0001 "$folder/films.log" || fail 'the log of the film maker does not name the film'
if grep --extended-regexp "rooms-test-|contract-|first|second|eyJ|$secret|$recorder_secret|$films_secret" "$folder/media.log" "$folder/recorder.log" "$folder/films.log"; then
  fail 'a log holds a person, a room or a secret'
fi

echo '== All good'
