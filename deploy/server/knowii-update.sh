#!/usr/bin/env bash
# knowii-update: the server fetches a new image of Knowii by itself (#1172, ADR 0046).
#
# A systemd timer runs this script every few minutes (knowii-update@.timer). Each run asks the registry for the digest
# of the followed tag. When it changed, the script notes the image that runs, pulls the new one, copies the Compose file
# and the legal texts of the same commit, starts the new image, waits for it and runs `php artisan app:health`. When a
# step fails, it puts the Compose file, the legal texts and the image of before back, and records the digest that
# failed, so that the next runs do not try it again.
#
# Once a day, at KNOWII_RENEW_HOUR, it also recreates the containers of the project when the oldest one is older than
# KNOWII_LOG_DAYS - 1 days: the log of a container goes with the container, so no log line stays longer than
# KNOWII_LOG_DAYS days (ADR 0030). The volumes stay.
#
# The settings come from the environment (the EnvironmentFile of the unit): see knowii-update.env.example. The script
# never writes the .env file or the override file of the project, and never runs a file that it downloads: it reads
# the Compose file of the commit and copies the legal texts.
#
# Exit codes:
#   0  nothing to do, a new image runs, or the containers were renewed
#   1  an error: a setting, the registry, a download, the renewal (the next run tries again)
#   2  the followed tag points at an image that failed before or that the script refused; the image of before runs
#   3  the new image failed and the image of before runs again
#   4  the image of before could not be started again either: act by hand (documentation/runbooks/)
set -euo pipefail
umask 077

readonly RUNBOOK='documentation/runbooks/deploy-and-roll-back-acceptance.md'

log() {
    printf 'knowii-update: %s\n' "$*"
}

fail() {
    printf 'knowii-update: %s\n' "$*" >&2
}

# --- Settings ---------------------------------------------------------------------------------------------------------

load_settings() {
    KNOWII_DIR="${KNOWII_DIR:-}"
    KNOWII_COMPOSE_FILE="${KNOWII_COMPOSE_FILE:-compose.production.yaml}"
    KNOWII_COMPOSE_OVERRIDE_FILE="${KNOWII_COMPOSE_OVERRIDE_FILE:-}"
    KNOWII_IMAGE_REPOSITORY="${KNOWII_IMAGE_REPOSITORY:-ghcr.io/knowii-oss/knowii}"
    KNOWII_FOLLOW_TAG="${KNOWII_FOLLOW_TAG:-main}"
    KNOWII_SYNC_COMPOSE_FILE="${KNOWII_SYNC_COMPOSE_FILE:-true}"
    KNOWII_LEGAL_DIR="${KNOWII_LEGAL_DIR:-}"
    KNOWII_WAIT_TIMEOUT="${KNOWII_WAIT_TIMEOUT:-300}"
    KNOWII_RENEW_CONTAINERS="${KNOWII_RENEW_CONTAINERS:-true}"
    KNOWII_LOG_DAYS="${KNOWII_LOG_DAYS:-14}"
    KNOWII_RENEW_HOUR="${KNOWII_RENEW_HOUR:-04}"
    # systemd sets STATE_DIRECTORY from StateDirectory= in the unit
    KNOWII_STATE_DIR="${KNOWII_STATE_DIR:-${STATE_DIRECTORY:-}}"

    local file_name='^[A-Za-z0-9_][A-Za-z0-9._-]*$'
    local relative_folder='^[A-Za-z0-9_][A-Za-z0-9._-]*(/[A-Za-z0-9_][A-Za-z0-9._-]*)*$'
    local repository='^[a-z0-9][a-z0-9._-]*(:[0-9]+)?(/[a-z0-9][a-z0-9._-]*)+$'
    local tag='^[A-Za-z0-9_][A-Za-z0-9._-]{0,127}$'

    if [ -z "$KNOWII_DIR" ]; then
        fail "KNOWII_DIR is not set: the folder of the Compose project"
        return 1
    fi
    if [[ "$KNOWII_DIR" != /* || "$KNOWII_DIR" == *..* || ! -d "$KNOWII_DIR" ]]; then
        fail "KNOWII_DIR must be the absolute path of an existing folder: $KNOWII_DIR"
        return 1
    fi
    if [[ ! "$KNOWII_COMPOSE_FILE" =~ $file_name || ! -f "$KNOWII_DIR/$KNOWII_COMPOSE_FILE" ]]; then
        fail "KNOWII_COMPOSE_FILE must be the name of a file in KNOWII_DIR: $KNOWII_COMPOSE_FILE"
        return 1
    fi
    if [ -n "$KNOWII_COMPOSE_OVERRIDE_FILE" ] && [[ ! "$KNOWII_COMPOSE_OVERRIDE_FILE" =~ $file_name || ! -f "$KNOWII_DIR/$KNOWII_COMPOSE_OVERRIDE_FILE" || "$KNOWII_COMPOSE_OVERRIDE_FILE" == "$KNOWII_COMPOSE_FILE" ]]; then
        fail "KNOWII_COMPOSE_OVERRIDE_FILE must be the name of another file in KNOWII_DIR: $KNOWII_COMPOSE_OVERRIDE_FILE"
        return 1
    fi
    if [[ ! "$KNOWII_IMAGE_REPOSITORY" =~ $repository ]]; then
        fail "KNOWII_IMAGE_REPOSITORY is not an image name: $KNOWII_IMAGE_REPOSITORY"
        return 1
    fi
    if [[ ! "$KNOWII_FOLLOW_TAG" =~ $tag ]]; then
        fail "KNOWII_FOLLOW_TAG is not an image tag: $KNOWII_FOLLOW_TAG"
        return 1
    fi
    if [ -n "$KNOWII_LEGAL_DIR" ] && [[ ! "$KNOWII_LEGAL_DIR" =~ $relative_folder || "/$KNOWII_LEGAL_DIR/" == */../* || "/$KNOWII_LEGAL_DIR/" == */./* ]]; then
        fail "KNOWII_LEGAL_DIR must be a folder of the repository, without '..': $KNOWII_LEGAL_DIR"
        return 1
    fi
    local name
    for name in KNOWII_SYNC_COMPOSE_FILE KNOWII_RENEW_CONTAINERS; do
        if [[ "${!name}" != true && "${!name}" != false ]]; then
            fail "$name must be true or false: ${!name}"
            return 1
        fi
    done
    if [[ ! "$KNOWII_WAIT_TIMEOUT" =~ ^[1-9][0-9]{0,4}$ ]]; then
        fail "KNOWII_WAIT_TIMEOUT must be a number of seconds: $KNOWII_WAIT_TIMEOUT"
        return 1
    fi
    if [[ ! "$KNOWII_LOG_DAYS" =~ ^[1-9][0-9]{0,2}$ ]] || [ "$KNOWII_LOG_DAYS" -lt 2 ]; then
        fail "KNOWII_LOG_DAYS must be a number of days, 2 or more: $KNOWII_LOG_DAYS"
        return 1
    fi
    if [[ ! "$KNOWII_RENEW_HOUR" =~ ^([01][0-9]|2[0-3])$ ]]; then
        fail "KNOWII_RENEW_HOUR must be an hour with two digits, 00 to 23: $KNOWII_RENEW_HOUR"
        return 1
    fi
    if [[ "$KNOWII_STATE_DIR" != /* || "$KNOWII_STATE_DIR" == *..* ]]; then
        fail "KNOWII_STATE_DIR must be an absolute path (the unit sets it with StateDirectory=): $KNOWII_STATE_DIR"
        return 1
    fi
}

# --- Docker -----------------------------------------------------------------------------------------------------------

# docker compose with the files of the project (the override file last, so that its values win)
compose() {
    local files=(-f "$KNOWII_DIR/$KNOWII_COMPOSE_FILE")
    if [ -n "$KNOWII_COMPOSE_OVERRIDE_FILE" ]; then
        files+=(-f "$KNOWII_DIR/$KNOWII_COMPOSE_OVERRIDE_FILE")
    fi
    docker compose --project-directory "$KNOWII_DIR" "${files[@]}" "$@"
}

# docker compose with one image for the application services (KNOWII_IMAGE of the Compose file)
compose_with() {
    local image="$1"
    shift
    KNOWII_IMAGE="$image" compose "$@"
}

# An image of the repository, by digest
is_image_by_digest() {
    [[ "$1" == "$KNOWII_IMAGE_REPOSITORY@sha256:"* && "${1#"$KNOWII_IMAGE_REPOSITORY@"}" =~ ^sha256:[0-9a-f]{64}$ ]]
}

# The digest (sha256:...) by which the local image $1 came from the repository
repository_digest_of() {
    local line
    while IFS= read -r line; do
        if is_image_by_digest "$line"; then
            printf '%s\n' "${line#"$KNOWII_IMAGE_REPOSITORY@"}"
            return 0
        fi
    done < <(docker image inspect --format '{{range .RepoDigests}}{{println .}}{{end}}' "$1" 2>/dev/null || true)
    return 1
}

# The digest of the followed tag in the registry. With the buildx plugin, the registry answers without a pull; with
# Docker Engine and the Compose plugin only, a pull of the tag (which fetches nothing when the tag did not change)
remote_digest() {
    local reference="$KNOWII_IMAGE_REPOSITORY:$KNOWII_FOLLOW_TAG" answer
    if docker buildx version >/dev/null 2>&1; then
        local pattern='"digest": *"(sha256:[0-9a-f]{64})"'
        answer="$(docker buildx imagetools inspect "$reference" --format '{{json .Manifest}}')" || return 1
        [[ "$answer" =~ $pattern ]] || return 1
        printf '%s\n' "${BASH_REMATCH[1]}"
        return 0
    fi
    docker pull --quiet "$reference" >/dev/null || return 1
    repository_digest_of "$reference"
}

# The image that runs now: the one of the app container (also after a roll back by hand), else the one that this
# script started last (the stack is stopped)
running_image() {
    local image container id digest
    container="$(compose ps --quiet app 2>/dev/null)" || container=''
    container="${container%%$'\n'*}"
    if [ -z "$container" ]; then
        [ -s "$KNOWII_STATE_DIR/deployed" ] || return 1
        image="$(<"$KNOWII_STATE_DIR/deployed")"
        is_image_by_digest "$image" || return 1
        printf '%s\n' "$image"
        return 0
    fi
    image="$(docker inspect --format '{{.Config.Image}}' "$container")" || return 1
    if is_image_by_digest "$image"; then
        printf '%s\n' "$image"
        return 0
    fi
    # Started with a tag (the first start by hand): its digest
    id="$(docker inspect --format '{{.Image}}' "$container")" || return 1
    digest="$(repository_digest_of "$id")" || return 1
    printf '%s\n' "$KNOWII_IMAGE_REPOSITORY@$digest"
}

image_label() {
    docker image inspect --format "{{ index .Config.Labels \"$2\" }}" "$1" 2>/dev/null || true
}

# Removes the images of the repository, except the two given (the one that runs and the one before). Never an image
# of another repository. An image that a container uses is not removed (docker refuses it).
remove_old_images() {
    local keep=() reference id repository tag digest kept
    for reference in "$@"; do
        if id="$(docker image inspect --format '{{.Id}}' "$reference" 2>/dev/null)"; then
            keep+=("$id")
        fi
    done
    while read -r id repository tag digest; do
        [ "$repository" = "$KNOWII_IMAGE_REPOSITORY" ] || continue
        for kept in "${keep[@]}"; do
            if [ "$id" = "$kept" ]; then
                continue 2
            fi
        done
        if [ "$tag" != '<none>' ]; then
            reference="$repository:$tag"
        elif [ "$digest" != '<none>' ]; then
            reference="$repository@$digest"
        else
            reference="$id"
        fi
        if docker image rm "$reference" >/dev/null 2>&1; then
            log "removed the old image $reference"
        fi
    done < <(docker image ls --no-trunc --digests --format '{{.ID}} {{.Repository}} {{.Tag}} {{.Digest}}' "$KNOWII_IMAGE_REPOSITORY" 2>/dev/null || true)
}

# --- State ------------------------------------------------------------------------------------------------------------

write_state() {
    printf '%s\n' "$2" >"$KNOWII_STATE_DIR/$1.new"
    mv -f "$KNOWII_STATE_DIR/$1.new" "$KNOWII_STATE_DIR/$1"
}

record_failed() {
    write_state failed "$1"
}

# --- Legal texts (storage/app/legal in the volume, SELF_HOSTING.md, "Update") ----------------------------------------

copy_legal_texts() {
    tar -c -C "$2" . | compose_with "$1" run --rm --no-deps -T --entrypoint sh app -c 'mkdir -p /app/storage/app/legal && tar -x -C /app/storage/app/legal'
}

save_legal_texts() {
    compose_with "$1" run --rm --no-deps -T --entrypoint sh app -c 'mkdir -p /app/storage/app/legal && tar -c -C /app/storage/app/legal .' >"$2"
}

# Puts back exactly the texts that were there: a file that only the new version added goes away
restore_legal_texts() {
    compose_with "$1" run --rm --no-deps -T --entrypoint sh app -c 'mkdir -p /app/storage/app/legal && find /app/storage/app/legal -mindepth 1 -delete && tar -x -C /app/storage/app/legal' <"$2"
}

# --- Deployment -------------------------------------------------------------------------------------------------------

work=''
candidate=''

cleanup() {
    if [ -n "$candidate" ]; then
        rm -f -- "$candidate"
    fi
    if [ -n "$work" ]; then
        rm -rf -- "$work"
    fi
}

# Refuses a new image before anything stops: the image of before keeps running, and the digest is not tried again
refuse() {
    record_failed "$1"
    fail "refused $KNOWII_IMAGE_REPOSITORY@$1: $2. The image of before runs. To try it again, delete $KNOWII_STATE_DIR/failed"
}

# Downloads the files of one commit (a public archive of the source repository) and takes out only what the script
# needs: the Compose file and the folder of the legal texts. Returns 1 when the download fails (the next run tries
# again), 2 when the archive does not hold the files.
download_commit_files() {
    local source="$1" revision="$2" destination="$3" archive="$work/source.tar.gz" members=()
    if ! curl --fail --silent --show-error --location --proto '=https' --proto-redir '=https' --max-time 300 --output "$archive" "$source/archive/$revision.tar.gz"; then
        return 1
    fi
    local prefix="${source##*/}-$revision"
    if [ "$KNOWII_SYNC_COMPOSE_FILE" = true ]; then
        members+=("$prefix/compose.production.yaml")
    fi
    if [ -n "$KNOWII_LEGAL_DIR" ]; then
        members+=("$prefix/$KNOWII_LEGAL_DIR")
    fi
    if ! tar -x -z -f "$archive" -C "$destination" --strip-components=1 --no-same-owner --no-same-permissions -- "${members[@]}" 2>/dev/null; then
        return 2
    fi
}

# Starts the image $1 with the files in place, waits for every health check, then runs the deep check
failed_step=''
start_and_check() {
    if ! compose_with "$1" up --detach --remove-orphans --wait --wait-timeout "$KNOWII_WAIT_TIMEOUT"; then
        failed_step='the start (a service did not become healthy)'
        return 1
    fi
    if ! compose_with "$1" exec -T app php artisan app:health; then
        failed_step='php artisan app:health'
        return 1
    fi
}

roll_back() {
    local previous="$1" saved_compose="$2" saved_legal="$3" ready=true
    fail "the new image failed at $failed_step: going back to $previous"
    failed_step='the copy of the files of before'
    if [ -n "$saved_compose" ] && ! install -m 0644 -- "$saved_compose" "$KNOWII_DIR/$KNOWII_COMPOSE_FILE"; then
        ready=false
    fi
    if [ "$ready" = true ] && [ -n "$saved_legal" ] && ! restore_legal_texts "$previous" "$saved_legal"; then
        ready=false
    fi
    if [ "$ready" = true ] && start_and_check "$previous"; then
        fail "rolled back: $previous runs again. The migrations of the new image stay in the database (ADR 0046)."
        fail "the digest that failed is recorded and not tried again. To try it again, delete $KNOWII_STATE_DIR/failed"
        return 3
    fi
    fail "the roll back failed at $failed_step: $previous does not run. Act by hand: $RUNBOOK"
    return 4
}

deploy() {
    local digest="$1" previous="$2"
    local target="$KNOWII_IMAGE_REPOSITORY@$digest"
    local revision='' source='' commit_files=''
    log "new image $target for the tag $KNOWII_FOLLOW_TAG; $previous runs now"

    if ! docker pull --quiet "$target" >/dev/null; then
        fail "the pull of $target failed: the next run tries again"
        return 1
    fi
    revision="$(image_label "$target" org.opencontainers.image.revision)"
    source="$(image_label "$target" org.opencontainers.image.source)"

    # The files of the same commit, checked before anything stops
    if [ "$KNOWII_SYNC_COMPOSE_FILE" = true ] || [ -n "$KNOWII_LEGAL_DIR" ]; then
        if [[ ! "$revision" =~ ^[0-9a-f]{40}$ ]]; then
            refuse "$digest" 'the image has no commit in its label org.opencontainers.image.revision'
            return 2
        fi
        if [[ ! "$source" =~ ^https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]]; then
            refuse "$digest" 'the image has no GitHub repository in its label org.opencontainers.image.source'
            return 2
        fi
        commit_files="$work/files"
        mkdir -p "$commit_files"
        local status=0
        download_commit_files "$source" "$revision" "$commit_files" || status=$?
        if [ "$status" -eq 1 ]; then
            fail "the download of the files of the commit $revision failed: the next run tries again"
            return 1
        fi
        if [ "$status" -ne 0 ]; then
            refuse "$digest" "the archive of the commit $revision does not hold the files that the settings name"
            return 2
        fi
    fi
    if [ "$KNOWII_SYNC_COMPOSE_FILE" = true ]; then
        candidate="$KNOWII_DIR/.knowii-update-next.yaml"
        install -m 0644 -- "$commit_files/compose.production.yaml" "$candidate"
        local check=(-f "$candidate")
        if [ -n "$KNOWII_COMPOSE_OVERRIDE_FILE" ]; then
            check+=(-f "$KNOWII_DIR/$KNOWII_COMPOSE_OVERRIDE_FILE")
        fi
        if ! KNOWII_IMAGE="$target" docker compose --project-directory "$KNOWII_DIR" "${check[@]}" config --quiet; then
            refuse "$digest" "the Compose file of the commit $revision is not valid with the settings of this server"
            return 2
        fi
    fi
    local legal_texts=''
    if [ -n "$KNOWII_LEGAL_DIR" ]; then
        legal_texts="$commit_files/$KNOWII_LEGAL_DIR"
        if [ ! -d "$legal_texts" ] || [ -z "$(find "$legal_texts" -mindepth 1 -type f -print -quit)" ] || [ -n "$(find "$legal_texts" -mindepth 1 ! -type f ! -type d -print -quit)" ]; then
            refuse "$digest" "the folder $KNOWII_LEGAL_DIR of the commit $revision is missing, empty, or holds something else than files"
            return 2
        fi
    fi

    # Keep the files of before, for the roll back
    local saved_compose='' saved_legal=''
    if [ "$KNOWII_SYNC_COMPOSE_FILE" = true ]; then
        saved_compose="$KNOWII_STATE_DIR/compose.previous.yaml"
        install -m 0600 -- "$KNOWII_DIR/$KNOWII_COMPOSE_FILE" "$saved_compose"
    fi
    if [ -n "$legal_texts" ]; then
        saved_legal="$KNOWII_STATE_DIR/legal.previous.tar"
        if ! save_legal_texts "$previous" "$saved_legal"; then
            fail "the copy of the legal texts that run now failed: nothing changed, the next run tries again"
            return 1
        fi
    fi

    # From here the stack changes
    if [ -n "$candidate" ]; then
        mv -f -- "$candidate" "$KNOWII_DIR/$KNOWII_COMPOSE_FILE"
        candidate=''
    fi
    local started=true
    if [ -n "$legal_texts" ] && ! copy_legal_texts "$target" "$legal_texts"; then
        failed_step='the copy of the legal texts'
        started=false
    fi
    if [ "$started" = true ] && ! start_and_check "$target"; then
        started=false
    fi
    if [ "$started" = false ]; then
        record_failed "$digest"
        local status=0
        roll_back "$previous" "$saved_compose" "$saved_legal" || status=$?
        return "$status"
    fi

    write_state deployed "$target"
    rm -f -- "$KNOWII_STATE_DIR/failed"
    log "deployed $target${revision:+ (commit $revision)}"
    remove_old_images "$target" "$previous"
}

# --- The age of the container logs ------------------------------------------------------------------------------------

# Recreates every container of the project when the oldest one is older than KNOWII_LOG_DAYS - 1 days, at
# KNOWII_RENEW_HOUR only. Same image, same volumes: the application stops for some seconds.
renew_containers_if_due() {
    local image="$1"
    [ "$KNOWII_RENEW_CONTAINERS" = true ] || return 0
    local now
    # KNOWII_NOW (seconds since 1970) is for the tests
    now="${KNOWII_NOW:-$(date +%s)}"
    [ "$(date -d "@$now" +%H)" = "$KNOWII_RENEW_HOUR" ] || return 0

    local listed containers=() container created started oldest=''
    listed="$(compose ps --all --quiet)" || return 1
    mapfile -t containers <<<"$listed"
    for container in "${containers[@]}"; do
        [ -n "$container" ] || continue
        created="$(docker inspect --format '{{.Created}}' "$container")" || return 1
        started="$(date -d "$created" +%s)" || return 1
        if [ -z "$oldest" ] || [ "$started" -lt "$oldest" ]; then
            oldest="$started"
        fi
    done
    [ -n "$oldest" ] || return 0
    if [ "$oldest" -gt "$((now - (KNOWII_LOG_DAYS - 1) * 86400))" ]; then
        return 0
    fi

    log "renewing the containers: the oldest one is older than $((KNOWII_LOG_DAYS - 1)) days, and no log line stays longer than $KNOWII_LOG_DAYS days. The application stops for some seconds."
    if compose_with "$image" up --detach --force-recreate --wait --wait-timeout "$KNOWII_WAIT_TIMEOUT" && compose_with "$image" exec -T app php artisan app:health; then
        log "renewed the containers of $image"
        return 0
    fi
    fail "the renewal of the containers failed: act by hand: $RUNBOOK"
    return 1
}

# --- Main -------------------------------------------------------------------------------------------------------------

main() {
    load_settings
    mkdir -p -- "$KNOWII_STATE_DIR"
    chmod 0700 -- "$KNOWII_STATE_DIR"

    # One run at a time
    exec 9>"$KNOWII_STATE_DIR/lock"
    if ! flock --nonblock 9; then
        log 'another run is busy: nothing to do'
        return 0
    fi

    work="$(mktemp -d)"
    trap cleanup EXIT

    local previous digest
    if ! previous="$(running_image)"; then
        fail "no image of $KNOWII_IMAGE_REPOSITORY runs in $KNOWII_DIR: start the stack by hand first ($RUNBOOK)"
        return 1
    fi
    if ! digest="$(remote_digest)"; then
        fail "the registry gave no digest for $KNOWII_IMAGE_REPOSITORY:$KNOWII_FOLLOW_TAG: the next run tries again"
        return 1
    fi

    if [ "$KNOWII_IMAGE_REPOSITORY@$digest" = "$previous" ]; then
        if [ ! -s "$KNOWII_STATE_DIR/deployed" ] || [ "$(<"$KNOWII_STATE_DIR/deployed")" != "$previous" ]; then
            write_state deployed "$previous"
        fi
        renew_containers_if_due "$previous" || return 1
        return 0
    fi

    if [ -s "$KNOWII_STATE_DIR/failed" ] && [ "$(<"$KNOWII_STATE_DIR/failed")" = "$digest" ]; then
        fail "skipped $KNOWII_IMAGE_REPOSITORY@$digest: this image failed before, and $previous runs. To try it again, delete $KNOWII_STATE_DIR/failed"
        renew_containers_if_due "$previous" || true
        return 2
    fi

    deploy "$digest" "$previous"
}

# Called as a plain command, so that an unexpected error stops the script (set -e); each known failure returns its
# own exit code
main "$@"
