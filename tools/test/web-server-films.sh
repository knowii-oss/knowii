#!/usr/bin/env bash
# The web server of the production image sends the stored films (#1937, ADR 0096), also the ones on another disk of the server
# (#1943, ADR 0100): the right bytes, only after an answer of PHP, and nothing outside the folders of the films. It runs
# docker/production/Caddyfile in the image, with a page of PHP that names the address of each check in place of the application.
#
# Usage: tools/test/web-server-films.sh <image>
set -euo pipefail

image="${1:?Usage: tools/test/web-server-films.sh <image>}"
root="$(cd "$(dirname "$0")/../.." && pwd)"
work="$(mktemp -d)"
name="films-check-$$"
failed=0
finish() {
    # The log of the web server says why a check failed
    if [ "$failed" != 0 ]; then docker logs --tail 40 "$name" 2>&1 || true; fi
    docker rm -f "$name" >/dev/null 2>&1 || true
    chmod -R u+rwX "$work" 2>/dev/null || true
    rm -rf "$work"
}
trap finish EXIT

mkdir -p "$work/public" "$work/storage/app/replays/films/community"
seq -w 1 100000 >"$work/storage/app/replays/films/community/one.mp4"
echo 'SECRET' >"$work/storage/app/replays/outside.mp4"
echo 'SECRET' >"$work/storage/app/outside.mp4"
echo 'SECRET' >"$work/storage/app/replays/films/community/closed.mp4"
cat >"$work/public/index.php" <<'PHP'
<?php
// The address comes from a header of this check, as the application would name it
$film = $_SERVER['HTTP_X_CHECK_FILM'] ?? null;
if ($film === null) {
    http_response_code(404);
    exit('NO PAGE');
}
header('Content-Type: video/mp4');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header('Accept-Ranges: bytes');
header('Content-Disposition: attachment; filename="Weekly review.mp4"');
header('X-Accel-Buffering: no');
header('X-Accel-Redirect: '.$film);
PHP
# Another disk: its films, its mark and the other files that it holds
mkdir -p "$work/storage/places/disk2/films/community" "$work/storage/places/disk2/FILMS/community" "$work/storage/places/disk2/course-materials/community"
seq -w 1 100000 | tac >"$work/storage/places/disk2/films/community/one.mp4"
echo 'FILM NINE' >"$work/storage/places/disk2/films/community/Film9.mp4"
for file in .knowii-place.json course-materials/community/one.mp4 course-materials/community/one.pdf films/one.mp4 films/community/closed.mp4 films/community/one.txt films/community/onexmp4 FILMS/community/one.mp4; do
    echo 'SECRET' >"$work/storage/places/disk2/$file"
done
echo 'SECRET' >"$work/storage/places/outside.mp4"
chmod -R a+rX "$work"
chmod 000 "$work/storage/app/replays/films/community/closed.mp4" "$work/storage/places/disk2/films/community/closed.mp4"

# The folder of the image, and not the one above it: the image has a volume there, which would hide the files of this check
docker run -d --name "$name" -p 127.0.0.1::8000 -e SERVER_PORT=8000 --entrypoint frankenphp \
    -v "$root/docker/production/Caddyfile:/etc/caddy/Caddyfile:ro" -v "$work/public:/app/public:ro" -v "$work/storage/app:/app/storage/app:ro" \
    -v "$work/storage/places:/app/storage/places:ro" \
    "$image" run --config /etc/caddy/Caddyfile --adapter caddyfile >/dev/null
# On a busy machine, Docker knows the port a moment later
for _ in $(seq 1 50); do
    port="$(docker port "$name" 8000/tcp 2>/dev/null | head -n 1 || true)"
    if [ -n "$port" ]; then break; fi
    sleep 0.2
done
if [ -z "$port" ]; then echo "FAIL  Docker gives no port for $name"; exit 1; fi
base="http://$port"
for _ in $(seq 1 50); do
    curl -s -o /dev/null "$base/" && break
    sleep 0.2
done

check() { # what, expected, found
    if [ "$2" = "$3" ]; then echo "OK    $1"; else echo "FAIL  $1: expected \"$2\", found \"$3\""; failed=1; fi
}
film() { curl -s --path-as-is -H "X-Check-Film: $1" "${@:2}" "$base/film"; }
status() { film "$1" -o /dev/null -w '%{http_code}' "${@:2}"; }

# Without these files in the container, a check that expects nothing would say nothing
for file in app/outside.mp4 app/replays/outside.mp4 places/outside.mp4 places/disk2/.knowii-place.json places/disk2/course-materials/community/one.mp4; do
    check "the container holds $file" SECRET "$(docker exec "$name" cat "/app/storage/$file" 2>&1)"
done

for film in films/community/one.mp4 places/disk2/films/community/one.mp4; do
    one="/_$film"
    file="$work/storage/$film"
    if [ ! -f "$file" ]; then file="$work/storage/app/replays/$film"; fi
    size="$(stat -c %s "$file")"
    check "$one, whole" "$(md5sum <"$file")" "$(film "$one" | md5sum)"
    check "$one, a part: its status" 206 "$(status "$one" -r 6000-6009)"
    check "$one, a part: its bytes" "$(dd if="$file" bs=1 skip=6000 count=10 status=none | base64)" "$(film "$one" -r 6000-6009 | base64)"
    check "$one, a part after the end" 416 "$(status "$one" -r "$size-")"
    headers="$(film "$one" -r 0-9 -D - -o /dev/null | tr -d '\r' | tr '[:upper:]' '[:lower:]')"
    check "$one, the length of a HEAD" "content-length: $size" "$(film "$one" -I | tr -d '\r' | tr '[:upper:]' '[:lower:]' | grep '^content-length')"
    for header in 'content-type: video/mp4' 'x-content-type-options: nosniff' 'cache-control: private, no-store' "content-range: bytes 0-9/$size" 'accept-ranges: bytes'; do
        check "$one, the header $header" "$header" "$(grep -F "$header" <<<"$headers" || true)"
    done
    check "$one, the address of the film stays inside" '' "$(grep '^x-accel-redirect' <<<"$headers" || true)"
done

check 'a film with a capital letter and a digit' 'FILM NINE' "$(film /_places/disk2/films/community/Film9.mp4)"

# The address from outside is a page of the application that does not exist
for address in /_films/community/one.mp4 //_films/community/one.mp4 /_films/%2e%2e/outside.mp4 /_films/../storage/app/outside.mp4 \
    /_places/disk2/films/community/one.mp4 //_places/disk2/films/community/one.mp4 /_places/disk2/.knowii-place.json /_places/%2e%2e/places/outside.mp4; do
    check "from outside, $address" 'NO PAGE' "$(curl -s --path-as-is "$base$address")"
done

# Whatever address PHP names, nothing outside the folders of the films goes out
for address in /_films/../outside.mp4 /_films/community/../../outside.mp4 /_films/%2e%2e/outside.mp4 /_films/%2e%2e%2foutside.mp4 /_films/..%2foutside.mp4 \
    /_films/%252e%252e/outside.mp4 /_films//../outside.mp4 /_films//app/storage/app/outside.mp4 '/_films/..\outside.mp4' /_films/ /_films/community/ /_films/community/none.mp4 \
    /_places/disk2/.knowii-place.json /_places/disk2/films/../.knowii-place.json /_places/disk2/course-materials/community/one.mp4 /_places/disk2/course-materials/community/one.pdf \
    /_places/disk2/films/one.mp4 /_places/disk2/films/community/one.txt /_places/disk2/films/community/onexmp4 /_places/disk2/FILMS/community/one.mp4 /_places/disk2/films/community/../../course-materials/community/one.mp4 \
    /_places/disk2/films/%2e%2e/course-materials/community/one.mp4 /_places/disk2/films/..%2fcourse-materials/community/one.mp4 /_places/disk2/films/community%2f..%2f..%2f.knowii-place.json \
    /_places/outside.mp4 /_places/../app/outside.mp4 /_places/disk2/../outside.mp4 /_places//disk2/films/one.mp4 /_places/ /_places/disk2/ /_places/disk2/films/community/ /_places/disk2/films/community/none.mp4; do
    answer="$(film "$address")"
    check "PHP names $address" 'nothing' "$(grep -c 'SECRET\|one.mp4' <<<"$answer" | sed 's/^0$/nothing/')"
done

# A film that is not there answers as every address that does not exist: an empty 404
for address in /_films/community/none.mp4 /_films/community/closed.mp4; do
    for range in '' 0-9; do
        answer="$(film "$address" ${range:+-r "$range"} -D - | tr -d '\r' | tr '[:upper:]' '[:lower:]')"
        check "no film at $address ${range:+(a part)}" 'http/1.1 404 not found' "$(head -n 1 <<<"$answer")"
        check "that answer is only a 404" '' "$(grep -E '^(x-accel|accept-ranges|content-range|content-disposition|content-type: video)|secret' <<<"$answer" || true)"
    done
done

# The application saw a film on another disk a moment ago. When the web server has none, the disk went away: 503, and never "not there".
# An address of another form, which the application never names, has the same answer
for address in /_places/disk2/.knowii-place.json /_places/disk2/films/community/none.mp4 /_places/disk2/films/community/closed.mp4 /_places/disk3/films/community/one.mp4; do
    for range in '' 0-9; do
        answer="$(film "$address" ${range:+-r "$range"} -D - | tr -d '\r')"
        check "no disk at $address ${range:+(a part)}" 'HTTP/1.1 503 Service Unavailable' "$(head -n 1 <<<"$answer")"
        check "that answer says it, and that nobody keeps it" $'cache-control: no-store\ncontent-type: text/plain; charset=utf-8\nretry-after: 300' \
            "$(tr '[:upper:]' '[:lower:]' <<<"$answer" | grep -E '^(cache-control|content-type|retry-after|x-accel|accept-ranges|content-range|content-disposition)|secret' | sort)"
        check "its words" 'We cannot open this file at the moment. Try again in a few minutes.' "$(tail -n 1 <<<"$answer")"
    done
done
exit "$failed"
