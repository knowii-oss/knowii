#!/usr/bin/env bash
# knowii-update: the server fetches a new image of Knowii by itself (#1172, ADR 0046).
#
# A systemd timer runs this script every few minutes (knowii-update@.timer). Each run asks the registry for the digest
# of the followed tag. When it changed, the script notes the image that runs, pulls the new one, reads its commit, and
# downloads the files of that commit from the source repository. It copies the legal texts of the commit, starts the new
# image, waits for it and runs `php artisan app:health`. When a step fails, it puts the files and the image of before
# back, and records the digest that failed, so that the next runs do not try it again. A run records an image as
# deployed only after its deep check passed. A run that stopped before its end is rolled back by the next one.
#
# The Compose file stays the one of the server by default: the script only says when the file of the commit differs.
# With KNOWII_SYNC_COMPOSE_FILE=true it installs the file of the commit, unless that file gives a container more rights
# on the server than the installed one.
#
# The age of the logs (ADR 0030): a log goes with its container. The script recreates the containers of the project
# when the oldest one is older than LOG_DAILY_DAYS - 1 days (LOG_DAILY_DAYS of the .env of the project, the number that
# the privacy policy shows), at KNOWII_RENEW_HOUR, or at any hour once it is older than LOG_DAILY_DAYS days minus 12
# hours. The volumes stay.
#
# The settings come from the environment (the EnvironmentFile of the unit): see knowii-update.env.example. The script
# never writes the .env file or the override file of the project (it reads LOG_DAILY_DAYS from .env), and it never runs
# a file that it downloads.
#
# Exit codes:
#   0  nothing to do, a new image runs, or the containers were renewed
#   1  an error: a setting, the registry, a download, the renewal (the next run tries again)
#   2  the followed tag points at an image that failed before or that the script refused; the image of before runs
#   3  the new image failed, or a run stopped before its end, and the image of before runs again
#   4  the image of before could not be started again, or the image that runs is one that failed: act by hand
set -euo pipefail
umask 077

readonly RUNBOOK='documentation/runbooks/deploy-and-roll-back-acceptance.md'
# The default of LOG_DAILY_DAYS in config/logging.php (tests/Unit/ServerUpdateScriptTest.php ties the two)
readonly DEFAULT_LOG_DAYS=14

# The rights that a Compose file gives a container on the server, one line each, from `docker compose config --format
# json`: privileged, a host namespace, an added capability, a device, a security option, a bind mount outside the folder
# of the project, the Docker socket, a named volume with driver options.
# shellcheck disable=SC2016
readonly RIGHTS_FILTER='
  ((.services // {}) | to_entries[] | .key as $service | .value as $s
    | (if $s.privileged == true then "service \($service): privileged" else empty end),
      (("network_mode", "pid", "ipc", "userns_mode", "uts", "cgroup") as $key
        | ($s[$key] // "") | tostring | select(. != "") | "service \($service): \($key) \(.)"),
      (($s.cap_add // [])[] | "service \($service): cap_add \(.)"),
      (($s.devices // [])[] | "service \($service): device \(if type == "object" then (.source // "") else (tostring | split(":")[0]) end)"),
      (($s.security_opt // [])[] | "service \($service): security_opt \(.)"),
      (($s.volumes // [])[] | select(type == "object" and .type == "bind") | .source as $source
        | if ($source | test("(^|/)docker\\.sock$")) then "service \($service): the Docker socket \($source)"
          elif ($source == $dir or ($source | startswith($dir + "/"))) then empty
          else "service \($service): a bind mount of \($source)" end)),
  ((.volumes // {}) | to_entries[]
    | select((.value.driver_opts // {}) != {} or ((.value.driver // "local") != "local"))
    | "volume \(.key): a driver or driver options")
'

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
    KNOWII_SOURCE_REPOSITORY="${KNOWII_SOURCE_REPOSITORY:-knowii-oss/knowii}"
    KNOWII_SYNC_COMPOSE_FILE="${KNOWII_SYNC_COMPOSE_FILE:-false}"
    KNOWII_LEGAL_DIR="${KNOWII_LEGAL_DIR:-}"
    KNOWII_WAIT_TIMEOUT="${KNOWII_WAIT_TIMEOUT:-300}"
    KNOWII_RENEW_CONTAINERS="${KNOWII_RENEW_CONTAINERS:-true}"
    KNOWII_RENEW_HOUR="${KNOWII_RENEW_HOUR:-04}"
    # systemd sets STATE_DIRECTORY from StateDirectory= in the unit; KNOWII_STATE_DIR is for the tests
    KNOWII_STATE_DIR="${STATE_DIRECTORY:-${KNOWII_STATE_DIR:-}}"

    local file_name='^[A-Za-z0-9_][A-Za-z0-9._-]*$'
    local relative_folder='^[A-Za-z0-9_][A-Za-z0-9._-]*(/[A-Za-z0-9_][A-Za-z0-9._-]*)*$'
    local repository='^[a-z0-9][a-z0-9._-]*(:[0-9]+)?(/[a-z0-9][a-z0-9._-]*)+$'
    local source_repository='^[A-Za-z0-9_][A-Za-z0-9_.-]*/[A-Za-z0-9_][A-Za-z0-9_.-]*$'
    local tag='^[A-Za-z0-9_][A-Za-z0-9._-]{0,127}$'

    if [ -z "$KNOWII_DIR" ]; then
        fail "KNOWII_DIR is not set: the folder of the Compose project"
        return 1
    fi
    KNOWII_DIR="${KNOWII_DIR%/}"
    if [[ "$KNOWII_DIR" != /?* || "/$KNOWII_DIR/" == */../* || "/$KNOWII_DIR/" == */./* || ! -d "$KNOWII_DIR" ]]; then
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
    if [[ ! "$KNOWII_SOURCE_REPOSITORY" =~ $source_repository || "/$KNOWII_SOURCE_REPOSITORY/" == */../* ]]; then
        fail "KNOWII_SOURCE_REPOSITORY must be <owner>/<repository> on GitHub: $KNOWII_SOURCE_REPOSITORY"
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
    if [ "$KNOWII_SYNC_COMPOSE_FILE" = true ] && ! command -v jq >/dev/null 2>&1; then
        fail "KNOWII_SYNC_COMPOSE_FILE=true needs jq, to read the rights that the Compose file gives the containers"
        return 1
    fi
    if [[ ! "$KNOWII_WAIT_TIMEOUT" =~ ^[1-9][0-9]{0,4}$ ]]; then
        fail "KNOWII_WAIT_TIMEOUT must be a number of seconds: $KNOWII_WAIT_TIMEOUT"
        return 1
    fi
    if [[ ! "$KNOWII_RENEW_HOUR" =~ ^([01][0-9]|2[0-3])$ ]]; then
        fail "KNOWII_RENEW_HOUR must be an hour with two digits, 00 to 23: $KNOWII_RENEW_HOUR"
        return 1
    fi
    if [[ "$KNOWII_STATE_DIR" != /?* || "/$KNOWII_STATE_DIR/" == */../* ]]; then
        fail "the state folder must be an absolute path (the unit sets it with StateDirectory=): $KNOWII_STATE_DIR"
        return 1
    fi

    # The days of the logs: LOG_DAILY_DAYS of the .env of the project, the number that the privacy policy shows
    LOG_DAYS="$DEFAULT_LOG_DAYS"
    if [ -f "$KNOWII_DIR/.env" ]; then
        local line value='' pattern='^[[:space:]]*LOG_DAILY_DAYS[[:space:]]*=[[:space:]]*([^#[:space:]]*)'
        while IFS= read -r line || [ -n "$line" ]; do
            if [[ "$line" =~ $pattern ]]; then
                value="${BASH_REMATCH[1]//[\"\']/}"
            fi
        done <"$KNOWII_DIR/.env"
        if [ -n "$value" ]; then
            if [[ ! "$value" =~ ^[1-9][0-9]{0,2}$ ]] || [ "$value" -lt 2 ]; then
                fail "LOG_DAILY_DAYS of $KNOWII_DIR/.env must be a number of days, 2 or more: $value"
                return 1
            fi
            LOG_DAYS="$value"
        fi
    fi
}

# The state folder: made by systemd (StateDirectory=, mode 0700) or by this script. A folder that exists must belong to
# this user and have the mode 700: the script never changes the mode of a folder that it did not make.
prepare_state_dir() {
    if [ ! -e "$KNOWII_STATE_DIR" ]; then
        mkdir -m 0700 -- "$KNOWII_STATE_DIR"
    fi
    if [ ! -d "$KNOWII_STATE_DIR" ] || [ -L "$KNOWII_STATE_DIR" ] || [ "$(stat -c '%u %a' -- "$KNOWII_STATE_DIR")" != "$(id -u) 700" ]; then
        fail "the state folder must be a folder of this user with the mode 700: $KNOWII_STATE_DIR"
        return 1
    fi
}

# --- Docker -----------------------------------------------------------------------------------------------------------

# docker compose with the files of the project (the override file last, so that its values win). $1: the Compose file
compose_files() {
    local compose_file="$1"
    shift
    local files=(-f "$compose_file")
    if [ -n "$KNOWII_COMPOSE_OVERRIDE_FILE" ]; then
        files+=(-f "$KNOWII_DIR/$KNOWII_COMPOSE_OVERRIDE_FILE")
    fi
    docker compose --project-directory "$KNOWII_DIR" "${files[@]}" "$@"
}

compose() {
    compose_files "$KNOWII_DIR/$KNOWII_COMPOSE_FILE" "$@"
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

# The digest of the followed tag in the registry. With the buildx plugin, the registry answers without a pull; without
# it, or when it gives no answer, a pull of the tag (which fetches nothing when the tag did not change)
remote_digest() {
    local reference="$KNOWII_IMAGE_REPOSITORY:$KNOWII_FOLLOW_TAG" answer
    local pattern='"digest": *"(sha256:[0-9a-f]{64})"'
    if docker buildx version >/dev/null 2>&1; then
        if answer="$(docker buildx imagetools inspect "$reference" --format '{{json .Manifest}}')" && [[ "$answer" =~ $pattern ]]; then
            printf '%s\n' "${BASH_REMATCH[1]}"
            return 0
        fi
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

# --- State ------------------------------------------------------------------------------------------------------------

write_state() {
    printf '%s\n' "$2" >"$KNOWII_STATE_DIR/$1.new" || return 1
    mv -f -T -- "$KNOWII_STATE_DIR/$1.new" "$KNOWII_STATE_DIR/$1"
}

record_failed() {
    write_state failed "$1"
}

# The digests that this instance pulled: the clean-up removes only these
record_pulled() {
    local file="$KNOWII_STATE_DIR/pulled"
    if [ ! -f "$file" ] || ! grep -qxF -- "$1" "$file"; then
        printf '%s\n' "$1" >>"$file"
    fi
}

# Removes the images that this instance pulled, except the one that runs and the one before ($1 and $2). An image that
# a container uses stays (docker refuses it), and so does every image that this instance did not pull.
remove_old_images() {
    local file="$KNOWII_STATE_DIR/pulled" digest reference kept=()
    [ -s "$file" ] || return 0
    while IFS= read -r digest; do
        [[ "$digest" =~ ^sha256:[0-9a-f]{64}$ ]] || continue
        reference="$KNOWII_IMAGE_REPOSITORY@$digest"
        if [ "$reference" = "$1" ] || [ "$reference" = "$2" ]; then
            kept+=("$digest")
        elif docker image rm "$reference" >/dev/null 2>&1; then
            log "removed the old image $reference"
        elif docker image inspect "$reference" >/dev/null 2>&1; then
            kept+=("$digest")
        fi
    done <"$file"
    if [ "${#kept[@]}" -gt 0 ]; then
        printf '%s\n' "${kept[@]}" >"$file.new"
    else
        : >"$file.new"
    fi
    mv -f -- "$file.new" "$file"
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

# --- The Compose file of a commit -------------------------------------------------------------------------------------

# The rights that the Compose file $1 (with the override file) gives the containers, sorted, one line each
compose_rights() {
    KNOWII_IMAGE="$2" compose_files "$1" config --format json | jq -r --arg dir "$KNOWII_DIR" "$RIGHTS_FILTER" | LC_ALL=C sort -u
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
    record_failed "$1" || fail "the record of the digest that failed could not be written"
    fail "refused $KNOWII_IMAGE_REPOSITORY@$1: $2. The image of before runs. To try it again, delete $KNOWII_STATE_DIR/failed"
}

# Downloads the archive of one commit of the source repository and takes out only the Compose file and the folder of
# the legal texts. Returns 1 when the archive could not be downloaded or read (the next run tries again), 2 when it
# does not hold the files.
download_commit_files() {
    local revision="$1" destination="$2" archive="$work/source.tar.gz"
    if ! curl --fail --silent --show-error --location --proto '=https' --proto-redir '=https' --connect-timeout 30 --max-time 300 --max-filesize 209715200 --output "$archive" "https://github.com/$KNOWII_SOURCE_REPOSITORY/archive/$revision.tar.gz"; then
        return 1
    fi
    if ! tar -t -z -f "$archive" >/dev/null 2>&1; then
        return 1
    fi
    local prefix="${KNOWII_SOURCE_REPOSITORY#*/}-$revision"
    local members=("$prefix/compose.production.yaml")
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

# Puts the Compose file, the legal texts and the image of before back. Exit code 3 when they run and pass the deep
# check; 4 otherwise, and the next runs stop until a person acts (the file "blocked")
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
        rm -f -- "$KNOWII_STATE_DIR/deploying"
        fail "rolled back: $previous runs again. The migrations of the new image stay in the database (ADR 0046, $RUNBOOK)."
        fail "the digest that failed is recorded and not tried again. To try it again, delete $KNOWII_STATE_DIR/failed"
        return 3
    fi
    write_state blocked "the roll back to $previous failed at $failed_step" || true
    rm -f -- "$KNOWII_STATE_DIR/deploying"
    fail "the roll back failed at $failed_step: $previous does not run. The next runs do nothing. Act by hand ($RUNBOOK), then delete $KNOWII_STATE_DIR/blocked"
    return 4
}

# A run that stopped before its end (a reboot, a stop of Docker, the time limit of the unit) left the file "deploying":
# go back to the image of before, with the files of before
finish_stopped_run() {
    local key value target='' previous='' saved_compose='' saved_legal=''
    while IFS='=' read -r key value; do
        case "$key" in
        target) target="$value" ;;
        previous) previous="$value" ;;
        compose) saved_compose="$value" ;;
        legal) saved_legal="$value" ;;
        esac
    done <"$KNOWII_STATE_DIR/deploying"
    if ! is_image_by_digest "$target" || ! is_image_by_digest "$previous" ||
        [[ -n "$saved_compose" && "$saved_compose" != "$KNOWII_STATE_DIR/compose.previous.yaml" ]] ||
        [[ -n "$saved_legal" && "$saved_legal" != "$KNOWII_STATE_DIR/legal.previous.tar" ]]; then
        write_state blocked "the record of a run that stopped before its end cannot be read" || true
        fail "the record $KNOWII_STATE_DIR/deploying cannot be read. The next runs do nothing. Act by hand ($RUNBOOK), then delete $KNOWII_STATE_DIR/blocked and $KNOWII_STATE_DIR/deploying"
        return 4
    fi
    fail "a run stopped before its end while it started $target"
    record_failed "${target#"$KNOWII_IMAGE_REPOSITORY@"}" || fail "the record of the digest that failed could not be written"
    failed_step='a run that stopped before its end'
    local status=0
    roll_back "$previous" "$saved_compose" "$saved_legal" || status=$?
    return "$status"
}

deploy() {
    local digest="$1" previous="$2"
    local target="$KNOWII_IMAGE_REPOSITORY@$digest"
    local installed="$KNOWII_DIR/$KNOWII_COMPOSE_FILE"
    log "new image $target for the tag $KNOWII_FOLLOW_TAG; $previous runs now"

    if ! docker pull --quiet "$target" >/dev/null; then
        fail "the pull of $target failed: the next run tries again"
        return 1
    fi
    record_pulled "$digest"

    # The files of the same commit, checked before anything stops
    local revision
    revision="$(image_label "$target" org.opencontainers.image.revision)"
    if [[ ! "$revision" =~ ^[0-9a-f]{40}$ ]]; then
        refuse "$digest" 'the image has no commit in its label org.opencontainers.image.revision'
        return 2
    fi
    local commit_files="$work/files" status=0
    mkdir -p -- "$commit_files"
    download_commit_files "$revision" "$commit_files" || status=$?
    if [ "$status" -eq 1 ]; then
        fail "the download of the files of the commit $revision failed: the next run tries again"
        return 1
    fi
    if [ "$status" -ne 0 ]; then
        refuse "$digest" "the archive of the commit $revision does not hold the files that the settings name"
        return 2
    fi
    local commit_compose="$commit_files/compose.production.yaml"
    if [ ! -f "$commit_compose" ] || [ -L "$commit_compose" ]; then
        refuse "$digest" "compose.production.yaml of the commit $revision is not a file"
        return 2
    fi

    if [ "$KNOWII_SYNC_COMPOSE_FILE" = true ]; then
        candidate="$KNOWII_DIR/.knowii-update-next.yaml"
        install -m 0644 -- "$commit_compose" "$candidate"
        if ! KNOWII_IMAGE="$target" compose_files "$candidate" config --quiet; then
            refuse "$digest" "the Compose file of the commit $revision is not valid with the settings of this server"
            return 2
        fi
        local rights_now rights_new added
        if ! rights_now="$(compose_rights "$installed" "$previous")" || ! rights_new="$(compose_rights "$candidate" "$target")"; then
            refuse "$digest" "the rights of the Compose file of the commit $revision could not be read"
            return 2
        fi
        added="$(LC_ALL=C comm -13 <(printf '%s\n' "$rights_now") <(printf '%s\n' "$rights_new"))"
        if [ -n "$added" ]; then
            refuse "$digest" "the Compose file of the commit $revision gives a container more than the installed one: ${added//$'\n'/; }"
            return 2
        fi
    elif ! cmp -s -- "$commit_compose" "$installed"; then
        log "the Compose file of the commit $revision differs from $installed: this server keeps its file. Update it by hand ($RUNBOOK, \"Update the Compose file\")"
    fi

    local legal_texts=''
    if [ -n "$KNOWII_LEGAL_DIR" ]; then
        legal_texts="$commit_files/$KNOWII_LEGAL_DIR"
        if [ ! -d "$legal_texts" ] || [ -L "$legal_texts" ] || [ -z "$(find "$legal_texts" -mindepth 1 -type f -print -quit)" ] || [ -n "$(find "$legal_texts" -mindepth 1 ! -type f ! -type d -print -quit)" ]; then
            refuse "$digest" "the folder $KNOWII_LEGAL_DIR of the commit $revision is missing, empty, or holds something else than files"
            return 2
        fi
    fi

    # Keep the files of before, for the roll back
    local saved_compose='' saved_legal=''
    if [ -n "$candidate" ]; then
        saved_compose="$KNOWII_STATE_DIR/compose.previous.yaml"
        install -m 0600 -- "$installed" "$saved_compose"
    fi
    if [ -n "$legal_texts" ]; then
        saved_legal="$KNOWII_STATE_DIR/legal.previous.tar"
        if ! save_legal_texts "$previous" "$saved_legal"; then
            fail "the copy of the legal texts that run now failed: nothing changed, the next run tries again"
            return 1
        fi
    fi

    # From here the stack changes. The record "deploying" lets the next run finish a run that stops before its end
    write_state deploying "$(printf 'target=%s\nprevious=%s\ncompose=%s\nlegal=%s' "$target" "$previous" "$saved_compose" "$saved_legal")"
    if [ -n "$candidate" ]; then
        mv -f -- "$candidate" "$installed"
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
        record_failed "$digest" || fail "the record of the digest that failed could not be written"
        status=0
        roll_back "$previous" "$saved_compose" "$saved_legal" || status=$?
        return "$status"
    fi

    # The new image passed its deep check: only now is it the deployed one
    write_state deployed "$target"
    rm -f -- "$KNOWII_STATE_DIR/deploying" "$KNOWII_STATE_DIR/failed"
    log "deployed $target (commit $revision)"
    remove_old_images "$target" "$previous"
}

# --- The age of the container logs ------------------------------------------------------------------------------------

# Recreates every container of the project, with the same image and the same volumes, when the oldest one is older
# than LOG_DAYS - 1 days at KNOWII_RENEW_HOUR, or older than LOG_DAYS days minus 12 hours at any hour. The application
# services wait for the app service, which builds its caches and checks the migrations before it is healthy.
renew_containers_if_due() {
    local image="$1"
    [ "$KNOWII_RENEW_CONTAINERS" = true ] || return 0
    local now
    # KNOWII_NOW (seconds since 1970) is for the tests
    now="${KNOWII_NOW:-$(date +%s)}"

    local listed containers=() created oldest='' started
    listed="$(compose ps --all --quiet)" || return 1
    mapfile -t containers < <(printf '%s\n' "$listed" | grep -v '^$' || true)
    [ "${#containers[@]}" -gt 0 ] || return 0
    while IFS= read -r created; do
        [ -n "$created" ] || continue
        started="$(date -d "$created" +%s)" || return 1
        if [ -z "$oldest" ] || [ "$started" -lt "$oldest" ]; then
            oldest="$started"
        fi
    done < <(docker inspect --format '{{.Created}}' "${containers[@]}")
    [ -n "$oldest" ] || return 1

    local at_hour=$((now - (LOG_DAYS - 1) * 86400)) overdue=$((now - LOG_DAYS * 86400 + 43200))
    if [ "$oldest" -gt "$overdue" ] && { [ "$(date -d "@$now" +%H)" != "$KNOWII_RENEW_HOUR" ] || [ "$oldest" -gt "$at_hour" ]; }; then
        return 0
    fi

    log "renewing the containers: the oldest one is older than $((LOG_DAYS - 1)) days, and no log line stays longer than $LOG_DAYS days. The application stops for up to a minute or two."
    if compose_with "$image" up --detach --force-recreate --wait --wait-timeout "$KNOWII_WAIT_TIMEOUT" && compose_with "$image" exec -T app php artisan app:health; then
        log "renewed the containers of $image"
        return 0
    fi
    fail "the renewal of the containers failed: act by hand ($RUNBOOK)"
    return 1
}

# --- Main -------------------------------------------------------------------------------------------------------------

main() {
    load_settings
    prepare_state_dir

    # One run at a time
    exec 9>"$KNOWII_STATE_DIR/lock"
    if ! flock --nonblock 9; then
        log 'another run is busy: nothing to do'
        return 0
    fi

    work="$(mktemp -d)"
    trap cleanup EXIT

    if [ -e "$KNOWII_STATE_DIR/blocked" ]; then
        fail "a roll back failed before: the script does nothing until a person acts. Act by hand ($RUNBOOK), then delete $KNOWII_STATE_DIR/blocked"
        return 4
    fi
    if [ -e "$KNOWII_STATE_DIR/deploying" ]; then
        finish_stopped_run
        return
    fi

    local previous digest
    if ! previous="$(running_image)"; then
        fail "no image of $KNOWII_IMAGE_REPOSITORY runs in $KNOWII_DIR: start the stack by hand first ($RUNBOOK)"
        return 1
    fi
    if [ -s "$KNOWII_STATE_DIR/failed" ] && [ "$previous" = "$KNOWII_IMAGE_REPOSITORY@$(<"$KNOWII_STATE_DIR/failed")" ]; then
        fail "the image that runs, $previous, is the one that failed. Act by hand ($RUNBOOK)"
        return 4
    fi
    if [ ! -s "$KNOWII_STATE_DIR/deployed" ] || [ "$(<"$KNOWII_STATE_DIR/deployed")" != "$previous" ]; then
        write_state deployed "$previous"
    fi

    # The age of the logs comes first: a registry that does not answer never delays it
    renew_containers_if_due "$previous" || return 1

    if ! digest="$(remote_digest)"; then
        fail "the registry gave no digest for $KNOWII_IMAGE_REPOSITORY:$KNOWII_FOLLOW_TAG: the next run tries again"
        return 1
    fi
    if [ "$KNOWII_IMAGE_REPOSITORY@$digest" = "$previous" ]; then
        return 0
    fi
    if [ -s "$KNOWII_STATE_DIR/failed" ] && [ "$(<"$KNOWII_STATE_DIR/failed")" = "$digest" ]; then
        fail "skipped $KNOWII_IMAGE_REPOSITORY@$digest: this image failed before, and $previous runs. To try it again, delete $KNOWII_STATE_DIR/failed"
        return 2
    fi

    deploy "$digest" "$previous"
}

# Called as a plain command, so that an unexpected error stops the script (set -e); each known failure returns its
# own exit code
main "$@"
