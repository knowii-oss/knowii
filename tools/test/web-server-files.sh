#!/usr/bin/env bash
# The web server of the production image sends the images of the members (#1945, ADR 0098): the ones of the public folder alone and
# with a time to keep them, and every other address goes to the application. Nothing outside the folder goes out. It runs
# docker/production/Caddyfile in the image, with a page of PHP that says that it was asked in place of the application.
#
# Usage: tools/test/web-server-files.sh <image>
set -euo pipefail

image="${1:?Usage: tools/test/web-server-files.sh <image>}"
root="$(cd "$(dirname "$0")/../.." && pwd)"
work="$(mktemp -d)"
name="files-check-$$"
failed=0
finish() {
    # The log of the web server says why a check failed
    if [ "$failed" != 0 ]; then docker logs --tail 40 "$name" 2>&1 || true; fi
    docker rm -f "$name" >/dev/null 2>&1 || true
    chmod -R u+rwX "$work" 2>/dev/null || true
    rm -rf "$work"
}
trap finish EXIT

check() { # what, expected, found
    if [ "$2" = "$3" ]; then echo "OK    $1"; else echo "FAIL  $1: expected \"$2\", found \"$3\""; failed=1; fi
}

# The step of the entrypoint makes the link in the image, and no other one: the application answers for the addresses of before
check 'the links of the image' 'public/files -> /app/storage/app/public' \
    "$(docker run --rm -e MAIL_FROM_ADDRESS=ci@example.com --entrypoint sh "$image" -c 'php artisan storage:link --force >/dev/null && for link in $(find public -maxdepth 1 -type l | sort); do echo "$link -> $(readlink "$link")"; done' | grep -- '->')"

folder=uploads/community/2026/12
mkdir -p "$work/public" "$work/storage/app/public/$folder" "$work/storage/app/private"
head -c 100000 /dev/urandom >"$work/storage/app/public/$folder/one.webp"
echo 'SECRET' >"$work/storage/app/private/outside.webp"
echo 'SECRET' >"$work/storage/app/outside.webp"
mkdir -p "$work/public/build"
for program in "$work/storage/app/public/$folder/page.php" "$work/storage/app/public/$folder/PAGE.PHP" "$work/storage/app/public/$folder/index.php" \
    "$work/public/other.php" "$work/public/build/index.php"; do
    echo "<?php echo 'ANOTHER PROGRAM';" >"$program"
done
ln -s /app/storage/app/public "$work/public/files"
cat >"$work/public/index.php" <<'PHP'
<?php
http_response_code(404);
header('Cache-Control: no-store');
exit('THE APPLICATION');
PHP
chmod -R a+rX "$work"

docker run -d --name "$name" -p 127.0.0.1::8000 -e SERVER_PORT=8000 --entrypoint frankenphp \
    -v "$root/docker/production/Caddyfile:/etc/caddy/Caddyfile:ro" -v "$work/public:/app/public:ro" -v "$work/storage/app:/app/storage/app:ro" \
    "$image" run --config /etc/caddy/Caddyfile --adapter caddyfile >/dev/null
base="http://$(docker port "$name" 8000/tcp | head -n 1)"
for _ in $(seq 1 50); do
    curl -s -o /dev/null "$base/" && break
    sleep 0.2
done

headers() { curl -s --path-as-is -D - -o /dev/null "${@:2}" "$base$1" | tr -d '\r' | tr '[:upper:]' '[:lower:]'; }
file="$work/storage/app/public/$folder/one.webp"
one="/files/$folder/one.webp"
keep='cache-control: public, max-age=2592000, s-maxage=86400'

# Without this file in the container, a check that expects nothing would say nothing
check 'the container holds a file outside the folder' SECRET "$(docker exec "$name" cat /app/storage/app/outside.webp 2>&1)"

check 'an image: its bytes' "$(sha256sum <"$file")" "$(curl -s "$base$one" | sha256sum)"
check 'an image: how long to keep it' "$keep" "$(headers "$one" | grep '^cache-control')"
check 'an image: its type' 'content-type: image/webp' "$(headers "$one" | grep '^content-type')"
check 'an image: no cookie' '' "$(headers "$one" | grep '^set-cookie' || true)"
check 'a part: its bytes' "$(dd if="$file" bs=1 skip=6000 count=10 status=none | base64)" "$(curl -s -r 6000-6009 "$base$one" | base64)"
tag="$(headers "$one" | sed -n 's/^etag: //p')"
check 'the same image again' 'http/1.1 304 not modified' "$(headers "$one" -H "If-None-Match: $tag" | head -n 1)"
check 'the same image again: how long to keep it' "$keep" "$(headers "$one" -H "If-None-Match: $tag" | grep '^cache-control')"

# An image that is not in the public folder: the application answers, and nobody keeps its "no"
for address in "/files/$folder/none.webp" /files/avatars/none/a.webp /files/none; do
    check "$address goes to the application" 'THE APPLICATION' "$(curl -s "$base$address")"
    check "$address is not kept" 'cache-control: no-store' "$(headers "$address" | grep '^cache-control')"
done

# An address of before: no link leads to the folder any more, so the application answers (it leads to the address of now)
for address in "/storage/$folder/one.webp" "/storage/$folder/none.webp" /storage/../storage/app/outside.webp /storage/%2e%2e/outside.webp /storage; do
    check "$address goes to the application" 'THE APPLICATION' "$(curl -s --path-as-is "$base$address")"
done

# Only the front page of the application runs as a program
for address in "/files/$folder/page.php" "/files/$folder/PAGE.PHP" "/files/$folder/page.php/more" "/files/$folder/page%2ephp" "/files/$folder/index.php" \
    "/files/$folder/" "/files/$folder" /other.php /OTHER.PHP /other.php/more /build/index.php /build /index.php /index.php/more; do
    check "$address goes to the front page" 'THE APPLICATION' "$(curl -s "$base$address")"
    # The names of the build are kept for a year, whatever is there
    [ "$address" = /build/index.php ] || check "$address has the time of the front page" 'cache-control: no-store' "$(headers "$address" | grep '^cache-control')"
done

# A folder has no list, and nobody keeps that answer
for address in /files /files/ "/files/$folder" "/files/$folder/"; do
    check "the folder $address has no list" 'nothing' "$(curl -sL "$base$address" | grep -q 'one\.webp\|uploads' && echo 'a list' || echo 'nothing')"
    check "the folder $address is not kept" '' "$(headers "$address" | grep '^cache-control: public' || true)"
done

for address in /files/../outside.webp /files/%2e%2e/outside.webp /files/..%2foutside.webp /files/%2e%2e%2foutside.webp /files/%252e%252e/outside.webp \
    /files//../outside.webp '/files/..\outside.webp' /files/../storage/app/outside.webp /files/../private/outside.webp /files//app/storage/app/outside.webp; do
    check "$address gives nothing" 'nothing' "$(curl -s --path-as-is "$base$address" | grep -q SECRET && echo 'a file' || echo 'nothing')"
done
exit "$failed"
