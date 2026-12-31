#!/usr/bin/env bash
# knowii-update: the server fetches a new image of Knowii by itself (#1172, ADR 0046).
#
# A systemd timer runs this script every few minutes (knowii-update@.timer). Each run asks the registry for the digest
# of the followed tag. When it changed, the script notes the image that runs, pulls the new one, reads its commit, and
# downloads the files of that commit from the source repository. It copies the legal texts of the commit, starts the new
# image, waits for it and runs `php artisan app:health`. When a step fails, it puts the legal texts and the image of
# before back, and records the digest that failed, so that the next runs do not try it again. A run records an image as
# deployed only after its deep check passed. A run that stopped before its end is rolled back by the next one.
#
# The Compose file is the one of the server, and only a person changes it. The script compares it with the Compose file
# of the commit of the image that runs, and writes one line at each run while the two differ.
#
# The age of the logs (ADR 0030): a log goes with its container. The script recreates the containers of the project
# when the oldest one is older than LOG_DAILY_DAYS - 1 days (LOG_DAILY_DAYS of the .env of the project, the number that
# the privacy policy shows), at KNOWII_RENEW_HOUR, or at any hour once it is older than LOG_DAILY_DAYS days minus 12
# hours. The volumes stay.
#
# The media services (#1930, ADR 0092): with KNOWII_KIND=media, the script looks after the project of compose.media.yaml, with
# settings and a state folder of its own. No tag is followed: the Compose file names the version, and only a person changes
# it. Each run compares the file and its .env with the containers. When they differ, or when the logs are too old, the
# script asks the application if a live room is open, and waits for a later run while one is. Then it starts the new files.
# When they do not start, or when their media server does not answer the application, it starts the files that passed last,
# and does not try the same ones again. A problem elsewhere (`php artisan app:health --only=rooms`: a certificate, the DNS,
# the proxy, or an application that is away) is a warning with the exit code 1: the new files stay, and the next run checks
# again. A run for the application never names the media project.
#
# The settings come from the environment (the EnvironmentFile of the unit): see knowii-update.env.example. The script
# never writes the .env file or the override file of the project (it reads LOG_DAILY_DAYS from .env), and it never runs
# a file that it downloads.
#
# Exit codes:
#   0  nothing to do, a new image runs, or the containers were renewed (media: or a live room is open)
#   1  an error: a setting, the registry, a download, the renewal (the next run tries again)
#   2  the followed tag points at an image that failed before or that the script refused; the image of before runs
#   3  the new image failed, or a run stopped before its end, and the image of before runs again
#   4  the image of before could not be started again, or the image that runs is one that failed: act by hand
# With KNOWII_KIND=media, read "the files" for "the image" in 2, 3 and 4. A problem that is not in the files is a 1.
set -euo pipefail
umask 077

readonly RUNBOOK='documentation/runbooks/deploy-and-roll-back-acceptance.md'
# The default of LOG_DAILY_DAYS in config/logging.php (tests/Unit/ServerUpdateScriptTest.php ties the two)
readonly DEFAULT_LOG_DAYS=14

log() {
    printf 'knowii-update: %s\n' "$*"
}

fail() {
    printf 'knowii-update: %s\n' "$*" >&2
}

# --- Settings ---------------------------------------------------------------------------------------------------------

load_settings() {
    KNOWII_KIND="${KNOWII_KIND:-application}"
    KNOWII_DIR="${KNOWII_DIR:-}"
    local default_file=compose.production.yaml default_hour=04
    if [ "$KNOWII_KIND" = media ]; then
        default_file=compose.media.yaml
        default_hour=05
    fi
    KNOWII_COMPOSE_FILE="${KNOWII_COMPOSE_FILE:-$default_file}"
    KNOWII_COMPOSE_OVERRIDE_FILE="${KNOWII_COMPOSE_OVERRIDE_FILE:-}"
    KNOWII_IMAGE_REPOSITORY="${KNOWII_IMAGE_REPOSITORY:-ghcr.io/knowii-oss/knowii}"
    KNOWII_FOLLOW_TAG="${KNOWII_FOLLOW_TAG:-main}"
    KNOWII_SOURCE_REPOSITORY="${KNOWII_SOURCE_REPOSITORY:-knowii-oss/knowii}"
    KNOWII_LEGAL_DIR="${KNOWII_LEGAL_DIR:-}"
    KNOWII_BACKUP="${KNOWII_BACKUP:-}"
    KNOWII_WAIT_TIMEOUT="${KNOWII_WAIT_TIMEOUT:-300}"
    KNOWII_RENEW_CONTAINERS="${KNOWII_RENEW_CONTAINERS:-true}"
    # The media services come an hour later: the check of one project needs the other
    KNOWII_RENEW_HOUR="${KNOWII_RENEW_HOUR:-$default_hour}"
    # Only with KNOWII_KIND=media: the profiles that run, and the project of the application
    KNOWII_COMPOSE_PROFILES="${KNOWII_COMPOSE_PROFILES:-}"
    KNOWII_APP_DIR="${KNOWII_APP_DIR:-}"
    KNOWII_APP_COMPOSE_FILE="${KNOWII_APP_COMPOSE_FILE:-compose.production.yaml}"
    KNOWII_APP_COMPOSE_OVERRIDE_FILE="${KNOWII_APP_COMPOSE_OVERRIDE_FILE:-}"
    # systemd sets STATE_DIRECTORY from StateDirectory= in the unit; KNOWII_STATE_DIR is for the tests
    KNOWII_STATE_DIR="${STATE_DIRECTORY:-${KNOWII_STATE_DIR:-}}"

    local file_name='^[A-Za-z0-9_][A-Za-z0-9._-]*$'
    local relative_folder='^[A-Za-z0-9_][A-Za-z0-9._-]*(/[A-Za-z0-9_][A-Za-z0-9._-]*)*$'
    local repository='^[a-z0-9][a-z0-9._-]*(:[0-9]+)?(/[a-z0-9][a-z0-9._-]*)+$'
    local source_repository='^[A-Za-z0-9_][A-Za-z0-9_.-]*/[A-Za-z0-9_][A-Za-z0-9_.-]*$'
    local tag='^[A-Za-z0-9_][A-Za-z0-9._-]{0,127}$'

    if [[ "$KNOWII_KIND" != application && "$KNOWII_KIND" != media ]]; then
        fail "KNOWII_KIND must be application or media: $KNOWII_KIND"
        return 1
    fi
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
    if [[ -n "$KNOWII_BACKUP" && ! "$KNOWII_BACKUP" =~ ^[a-z0-9][a-z0-9_-]*$ ]]; then
        fail "KNOWII_BACKUP must be the name of a file of settings in /etc/knowii-backup, without .env: $KNOWII_BACKUP"
        return 1
    fi
    if [[ "$KNOWII_RENEW_CONTAINERS" != true && "$KNOWII_RENEW_CONTAINERS" != false ]]; then
        fail "KNOWII_RENEW_CONTAINERS must be true or false: $KNOWII_RENEW_CONTAINERS"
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

    local env_file="$KNOWII_DIR/.env"
    if [ "$KNOWII_KIND" = media ]; then
        load_media_settings "$file_name" || return 1
        env_file="$KNOWII_APP_DIR/.env"
    fi

    # The days of the logs: LOG_DAILY_DAYS of the .env of the application, the number that the privacy policy shows
    LOG_DAYS="$DEFAULT_LOG_DAYS"
    if [ -f "$env_file" ]; then
        local line value='' pattern='^[[:space:]]*LOG_DAILY_DAYS[[:space:]]*=[[:space:]]*([^#[:space:]]*)'
        while IFS= read -r line || [ -n "$line" ]; do
            if [[ "$line" =~ $pattern ]]; then
                value="${BASH_REMATCH[1]//[\"\']/}"
            fi
        done <"$env_file"
        if [ -n "$value" ]; then
            if [[ ! "$value" =~ ^[1-9][0-9]{0,2}$ ]] || [ "$value" -lt 2 ]; then
                fail "LOG_DAILY_DAYS of $env_file must be a number of days, 2 or more: $value"
                return 1
            fi
            LOG_DAYS="$value"
        fi
    fi
}

load_media_settings() {
    local file_name="$1" profiles='^[a-z0-9][a-z0-9_-]*(,[a-z0-9][a-z0-9_-]*)*$'
    if [[ ! "$KNOWII_COMPOSE_PROFILES" =~ $profiles ]]; then
        fail "KNOWII_COMPOSE_PROFILES must be the profiles that run, separated by commas, for example rooms: $KNOWII_COMPOSE_PROFILES"
        return 1
    fi
    KNOWII_APP_DIR="${KNOWII_APP_DIR%/}"
    if [[ "$KNOWII_APP_DIR" != /?* || "/$KNOWII_APP_DIR/" == */../* || "/$KNOWII_APP_DIR/" == */./* || ! -d "$KNOWII_APP_DIR" || "$KNOWII_APP_DIR" -ef "$KNOWII_DIR" ]]; then
        fail "KNOWII_APP_DIR must be the absolute path of the folder of the application, another one than KNOWII_DIR: $KNOWII_APP_DIR"
        return 1
    fi
    local file
    for file in "$KNOWII_APP_COMPOSE_FILE" ${KNOWII_APP_COMPOSE_OVERRIDE_FILE:+"$KNOWII_APP_COMPOSE_OVERRIDE_FILE"}; do
        if [[ ! "$file" =~ $file_name || ! -f "$KNOWII_APP_DIR/$file" ]]; then
            fail "KNOWII_APP_COMPOSE_FILE and KNOWII_APP_COMPOSE_OVERRIDE_FILE must be names of files in KNOWII_APP_DIR: $file"
            return 1
        fi
    done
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

# The Compose file of the server is the one that runs; only a person changes it. The script keeps the Compose file of
# the commit of the deployed image in the state folder (the file "commit-compose", with "commit-image": the image and
# its commit), only to compare, and writes one line at each run while the file of the server differs from it.
check_compose_file() {
    local image="$1" recorded revision
    [ -f "$KNOWII_STATE_DIR/commit-compose" ] && [ -s "$KNOWII_STATE_DIR/commit-image" ] || return 0
    read -r recorded revision <"$KNOWII_STATE_DIR/commit-image" || true
    [ "$recorded" = "$image" ] || return 0
    if ! cmp -s -- "$KNOWII_STATE_DIR/commit-compose" "$KNOWII_DIR/$KNOWII_COMPOSE_FILE"; then
        log "the Compose file of the commit $revision of the image that runs differs from $KNOWII_DIR/$KNOWII_COMPOSE_FILE. Update it by hand ($RUNBOOK, \"Update the Compose file\"): the script never changes it"
    fi
}

# --- Deployment -------------------------------------------------------------------------------------------------------

work=''

cleanup() {
    if [ -n "$work" ]; then
        rm -rf -- "$work"
    fi
}

# Refuses a new image before anything stops: the image of before keeps running, and the digest is not tried again
refuse() {
    record_failed "$1" || fail "the record of the digest that failed could not be written"
    fail "refused $KNOWII_IMAGE_REPOSITORY@$1: $2. The image of before runs. To try it again, delete $KNOWII_STATE_DIR/failed"
}

# Downloads the archive of one commit of the source repository and takes out only the Compose file (to compare) and the
# folder of the legal texts. Returns 1 when the archive could not be downloaded or read (the next run tries again), 2 when it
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

# The last lines of each container of the image $1 that did not start, for the journal: the way back removes the container with its log.
# It never stops the way back
show_what_did_not_start() {
    local container facts
    while IFS= read -r container; do
        [ -n "$container" ] || continue
        facts="$(docker inspect --format '{{index .Config.Labels "com.docker.compose.service"}} {{.State.Status}} {{if .State.Health}}{{.State.Health.Status}}{{end}}' "$container" 2>/dev/null)" || continue
        case "$facts" in
        # It works, or it waits for the one that did not start
        *' running ' | *' running healthy' | *' created '*) continue ;;
        esac
        fail "the last lines of ${facts%% *} (${facts#* }):"
        docker logs --tail 20 "$container" >&2 2>&1 || true
    done <<<"$(compose_with "$1" ps --all --quiet 2>/dev/null || true)"
}

# Starts the image $1 with the files in place, waits for every health check, then runs the deep check
failed_step=''
start_and_check() {
    if ! compose_with "$1" up --detach --remove-orphans --wait --wait-timeout "$KNOWII_WAIT_TIMEOUT"; then
        show_what_did_not_start "$1"
        failed_step='the start (a service did not become healthy)'
        return 1
    fi
    if ! compose_with "$1" exec -T app php artisan app:health; then
        failed_step='php artisan app:health'
        return 1
    fi
}

# Puts the legal texts and the image of before back. Exit code 3 when they run and pass the deep check; 4 otherwise,
# and the next runs stop until a person acts (the file "blocked")
roll_back() {
    local previous="$1" saved_legal="$2" ready=true
    fail "the new image failed at $failed_step: going back to $previous"
    failed_step='the copy of the legal texts of before'
    if [ -n "$saved_legal" ] && ! restore_legal_texts "$previous" "$saved_legal"; then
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
# go back to the image of before, with the legal texts of before
finish_stopped_run() {
    local key value target='' previous='' saved_legal=''
    while IFS='=' read -r key value; do
        case "$key" in
        target) target="$value" ;;
        previous) previous="$value" ;;
        legal) saved_legal="$value" ;;
        esac
    done <"$KNOWII_STATE_DIR/deploying"
    if ! is_image_by_digest "$target" || ! is_image_by_digest "$previous" ||
        [[ -n "$saved_legal" && "$saved_legal" != "$KNOWII_STATE_DIR/legal.previous.tar" ]]; then
        write_state blocked "the record of a run that stopped before its end cannot be read" || true
        fail "the record $KNOWII_STATE_DIR/deploying cannot be read. The next runs do nothing. Act by hand ($RUNBOOK), then delete $KNOWII_STATE_DIR/blocked and $KNOWII_STATE_DIR/deploying"
        return 4
    fi
    fail "a run stopped before its end while it started $target"
    record_failed "${target#"$KNOWII_IMAGE_REPOSITORY@"}" || fail "the record of the digest that failed could not be written"
    failed_step='a run that stopped before its end'
    local status=0
    roll_back "$previous" "$saved_legal" || status=$?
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

    # The new image starts with the Compose file of this server, which only a person changes
    if ! cmp -s -- "$commit_compose" "$installed"; then
        log "the Compose file of the commit $revision differs from $installed: the new image starts with the file of this server. Update it by hand ($RUNBOOK, \"Update the Compose file\"): the script never changes it"
    fi

    local legal_texts=''
    if [ -n "$KNOWII_LEGAL_DIR" ]; then
        legal_texts="$commit_files/$KNOWII_LEGAL_DIR"
        if [ ! -d "$legal_texts" ] || [ -L "$legal_texts" ] || [ -z "$(find "$legal_texts" -mindepth 1 -type f -print -quit)" ] || [ -n "$(find "$legal_texts" -mindepth 1 ! -type f ! -type d -print -quit)" ]; then
            refuse "$digest" "the folder $KNOWII_LEGAL_DIR of the commit $revision is missing, empty, or holds something else than files"
            return 2
        fi
    fi

    # Keep the legal texts of before, for the roll back
    local saved_legal=''
    if [ -n "$legal_texts" ]; then
        saved_legal="$KNOWII_STATE_DIR/legal.previous.tar"
        if ! save_legal_texts "$previous" "$saved_legal"; then
            fail "the copy of the legal texts that run now failed: nothing changed, the next run tries again"
            return 1
        fi
    fi

    # A snapshot of the database and the files of before: the way back when a migration goes wrong (#1182)
    if [ -n "$KNOWII_BACKUP" ]; then
        if [ -n "$(find "$KNOWII_STATE_DIR/backup-failed" -mmin -60 2>/dev/null)" ]; then
            fail "waits, because the backup before the update failed in the last hour. To try it now, delete $KNOWII_STATE_DIR/backup-failed"
            return 1
        fi
        if ! knowii-backup run --before-update "$KNOWII_BACKUP"; then
            write_state backup-failed "$digest" || true
            fail "the backup before the update failed: nothing changed, the next try is in an hour"
            return 1
        fi
    fi

    # From here the stack changes. The record "deploying" lets the next run finish a run that stops before its end
    write_state deploying "$(printf 'target=%s\nprevious=%s\nlegal=%s' "$target" "$previous" "$saved_legal")"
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
        roll_back "$previous" "$saved_legal" || status=$?
        return "$status"
    fi

    # The new image passed its deep check: only now is it the deployed one
    write_state deployed "$target"
    rm -f -- "$KNOWII_STATE_DIR/deploying" "$KNOWII_STATE_DIR/failed"
    # The Compose file of its commit, to compare at the next runs (never used)
    if ! install -m 0600 -- "$commit_compose" "$KNOWII_STATE_DIR/commit-compose" || ! write_state commit-image "$target $revision"; then
        fail "the Compose file of the commit $revision could not be kept for the comparison"
    fi
    log "deployed $target (commit $revision)"
    remove_old_images "$target" "$previous"
}

# --- The age of the container logs ------------------------------------------------------------------------------------

# Whether the oldest container of the project is older than LOG_DAYS - 1 days at KNOWII_RENEW_HOUR, or older than LOG_DAYS
# days minus 12 hours at any hour. Exit code 0: renew now, 1: not now, 2: the age could not be read
renewal_is_due() {
    [ "$KNOWII_RENEW_CONTAINERS" = true ] || return 1
    local now
    # KNOWII_NOW (seconds since 1970) is for the tests
    now="${KNOWII_NOW:-$(date +%s)}"

    local listed containers=() created oldest='' started
    listed="$(compose ps --all --quiet)" || return 2
    mapfile -t containers < <(printf '%s\n' "$listed" | grep -v '^$' || true)
    [ "${#containers[@]}" -gt 0 ] || return 1
    while IFS= read -r created; do
        [ -n "$created" ] || continue
        started="$(date -d "$created" +%s)" || return 2
        if [ -z "$oldest" ] || [ "$started" -lt "$oldest" ]; then
            oldest="$started"
        fi
    done < <(docker inspect --format '{{.Created}}' "${containers[@]}")
    [ -n "$oldest" ] || return 2

    local at_hour=$((now - (LOG_DAYS - 1) * 86400)) overdue=$((now - LOG_DAYS * 86400 + 43200))
    if [ "$oldest" -gt "$overdue" ] && { [ "$(date -d "@$now" +%H)" != "$KNOWII_RENEW_HOUR" ] || [ "$oldest" -gt "$at_hour" ]; }; then
        return 1
    fi
}

# Recreates every container of the project, with the same image and the same volumes, when their logs are old enough. The
# application services wait for the app service, which builds its caches and checks the migrations before it is healthy.
renew_containers_if_due() {
    local image="$1" due=0
    renewal_is_due || due=$?
    [ "$due" -ne 2 ] || return 1
    [ "$due" -eq 0 ] || return 0

    log "renewing the containers: the oldest one is older than $((LOG_DAYS - 1)) days, and no log line stays longer than $LOG_DAYS days. The application stops for up to a minute or two."
    if compose_with "$image" up --detach --force-recreate --wait --wait-timeout "$KNOWII_WAIT_TIMEOUT" && compose_with "$image" exec -T app php artisan app:health; then
        log "renewed the containers of $image"
        return 0
    fi
    fail "the renewal of the containers failed: act by hand ($RUNBOOK)"
    return 1
}

# --- The media services (KNOWII_KIND=media) ---------------------------------------------------------------------------

# docker compose for the media project: with its files, or with the ones that passed last (kept in the state folder with
# every value filled in)
media_source=files
media_compose() {
    local flags=() profile
    while IFS= read -r profile; do
        flags+=(--profile "$profile")
    done < <(tr ',' '\n' <<<"$KNOWII_COMPOSE_PROFILES")
    if [ "$media_source" = passed ]; then
        docker compose --project-directory "$KNOWII_DIR" -f "$KNOWII_STATE_DIR/passed.yaml" "${flags[@]}" "$@"
    else
        compose "${flags[@]}" "$@"
    fi
}

app_compose() {
    local files=(-f "$KNOWII_APP_DIR/$KNOWII_APP_COMPOSE_FILE")
    if [ -n "$KNOWII_APP_COMPOSE_OVERRIDE_FILE" ]; then
        files+=(-f "$KNOWII_APP_DIR/$KNOWII_APP_COMPOSE_OVERRIDE_FILE")
    fi
    docker compose --project-directory "$KNOWII_APP_DIR" "${files[@]}" "$@"
}

project_name() {
    sed -n 's/^name: *//p' <<<"$1"
}

# What the containers run: "<service> <hash>" for each service of $1, as Compose writes it on a container
running_media() {
    local service container
    while read -r service _; do
        container="$(compose ps --all --quiet "$service" 2>/dev/null)" || container=''
        container="${container%%$'\n'*}"
        if [ -n "$container" ]; then
            printf '%s %s\n' "$service" "$(docker inspect --format '{{index .Config.Labels "com.docker.compose.config-hash"}}' "$container")"
        fi
    done <<<"$1"
}

# Whether a service of the media project works now. Exit code 0: one works, 1: none does, 2: Docker gave no answer
media_works() {
    local listed container state
    listed="$(compose ps --all --quiet)" || return 2
    while IFS= read -r container; do
        [ -n "$container" ] || continue
        state="$(docker inspect --format '{{.State.Status}} {{if .State.Health}}{{.State.Health.Status}}{{end}}' "$container")" || return 2
        if [[ "$state" == running* && "$state" != *unhealthy ]]; then
            return 0
        fi
    done <<<"$listed"
    return 1
}

# Asks the application about the media server. Exit code 0: no room is open, 3: a room is open, 4: the media server does not
# answer the application, or refuses its key, 1: the application itself cannot say (it is away, or a setting is wrong)
ask_rooms() {
    local answer=0
    app_compose exec -T app php artisan rooms:idle || answer=$?
    case "$answer" in
    0 | 3 | 4) return "$answer" ;;
    *) return 1 ;;
    esac
}

# Checks the media services that run. Exit code:
#   0  all is well
#   4  the media server does not answer the application, or refuses its key: the files can be the cause
#   2  it answers, and `app:health --only=rooms` finds a problem elsewhere (the certificate, the DNS, the proxy, a clock)
#   3  the application cannot say: nobody knows yet
# $problem holds the cause. An update of the application can run at the same moment, so the first answer gets a minute
problem=''
check_media() {
    local try answer output
    for try in 1 2 3 4 5 6; do
        answer=0
        ask_rooms || answer=$?
        if [ "$answer" -eq 0 ] || [ "$answer" -eq 3 ]; then
            break
        fi
        # KNOWII_RETRY_SECONDS is for the tests
        [ "$try" -eq 6 ] || sleep "${KNOWII_RETRY_SECONDS:-10}"
    done
    if [ "$answer" -eq 4 ]; then
        problem='the media server does not answer the application, or refuses its key: see the message above'
        return 4
    fi
    if [ "$answer" -eq 1 ]; then
        problem='the application does not answer or cannot check the media server: see the message above'
        return 3
    fi
    if output="$(app_compose exec -T app php artisan app:health --only=rooms)"; then
        return 0
    fi
    problem="${output#*FAIL rooms: }"
    problem="${problem:-php artisan app:health --only=rooms gave no answer}"
    return 2
}

# Starts the media services, then checks them: the exit codes of check_media, or 1 for services that do not start. Without
# the application, that is a 3 too: even its network can be missing. With an open room it is a 3 until the room ends
start_media() {
    if media_compose up --detach --wait --wait-timeout "$KNOWII_WAIT_TIMEOUT" "$@"; then
        check_media
        return
    fi
    problem='a service did not start, or did not become healthy'
    local answer=0
    ask_rooms || answer=$?
    if [ "$answer" -eq 1 ]; then
        problem="$problem, and the application does not answer"
        return 3
    fi
    # A busy media server can fail its health check while people talk, and a way back now ends their session
    if [ "$answer" -eq 3 ]; then
        problem="$problem, but a live room is open"
        return 3
    fi
    return 1
}

# The way back of a later start: files whose media server answered the application, with every value filled in
keep_way_back() {
    printf '%s\n' "$1" >"$KNOWII_STATE_DIR/passed.yaml.new" && mv -f -T -- "$KNOWII_STATE_DIR/passed.yaml.new" "$KNOWII_STATE_DIR/passed.yaml"
}

# The new files do not work: starts the ones that passed last. Exit code 3 when they run, 4 when nothing starts, 1 when
# neither the new ones nor these answer the application, but these start: then the application is the cause
roll_back_media() {
    local wanted="$1" result=1
    # Before the start, so that a run that stops here goes on with the way back
    write_state failed "$wanted"
    if [ -s "$KNOWII_STATE_DIR/passed.yaml" ]; then
        fail "the new files failed: $problem. Going back to the ones that passed last"
        media_source=passed
        result=0
        start_media || result=$?
    fi
    case "$result" in
    1)
        write_state blocked "the media services failed: $problem" || true
        rm -f -- "$KNOWII_STATE_DIR/deploying"
        fail "the media services failed: $problem. The next runs do nothing. Act by hand ($RUNBOOK), then delete $KNOWII_STATE_DIR/blocked"
        return 4
        ;;
    4)
        rm -f -- "$KNOWII_STATE_DIR/deploying" "$KNOWII_STATE_DIR/failed"
        fail "warning: the files that passed last run again, and $problem. So look at the settings of the application. The next run tries again"
        return 1
        ;;
    0) write_state passed "$(media_compose config --hash '*' | sort)" ;;
    *) fail "warning: $problem. This is not a fault of the files: the next run checks again" ;;
    esac
    [ "$result" -eq 3 ] || rm -f -- "$KNOWII_STATE_DIR/deploying"
    fail "the files that passed last run again. The new ones are not tried again until they change, or until you delete $KNOWII_STATE_DIR/failed"
    return 3
}

# The files in the state folder:
#   passed.yaml  the files whose media server answered last: the way back
#   passed       the hashes of the files that passed every check: they are not checked again
#   deploying    a start of this script without an answer of the media server yet: the next run goes on with it
#   failed       the hashes of the files that failed: they are not tried again
update_media() {
    local config wanted running app_config
    if ! config="$(media_compose config)" || ! wanted="$(media_compose config --hash '*' | sort)" || [ -z "$wanted" ]; then
        fail "the files of $KNOWII_DIR cannot be read: see the message above. What runs stays as it is"
        return 1
    fi
    app_config="$(app_compose config)" || return 1
    if [ "$(project_name "$config")" = "$(project_name "$app_config")" ]; then
        fail "the media services need a project of their own, and $KNOWII_DIR gives them the name of the application. Is COMPOSE_PROJECT_NAME set in its .env?"
        return 1
    fi

    local reason='' status=0 due=0 pending=false result=0 force=()
    [ ! -e "$KNOWII_STATE_DIR/deploying" ] || pending=true
    running="$(running_media "$wanted" | sort)"
    if [ "$pending" = false ] && [ "$running" = "$wanted" ]; then
        # A person started the files that failed before, so they are checked again
        rm -f -- "$KNOWII_STATE_DIR/failed"
    fi
    if [ -s "$KNOWII_STATE_DIR/failed" ] && [ "$(<"$KNOWII_STATE_DIR/failed")" = "$wanted" ]; then
        fail "skipped the files of $KNOWII_DIR: they failed before. Change them, or delete $KNOWII_STATE_DIR/failed to try again"
        status=2
        # Without a way back, there is nothing else to look after
        [ -s "$KNOWII_STATE_DIR/passed.yaml" ] || return 2
        media_source=passed
        config="$(<"$KNOWII_STATE_DIR/passed.yaml")"
        wanted="$(media_compose config --hash '*' | sort)" || return 1
        running="$(running_media "$wanted" | sort)"
    fi
    if [ -z "$running" ] && [ "$pending" = false ]; then
        fail "no media service runs in $KNOWII_DIR: start it by hand first ($RUNBOOK)"
        return 1
    fi

    if [ "$running" != "$wanted" ]; then
        if [ "$status" -eq 0 ]; then
            reason="the files of $KNOWII_DIR changed"
        elif [ "$pending" = true ]; then
            reason='the way back did not come to its end'
        fi
    fi
    renewal_is_due || due=$?
    if [ "$due" -eq 2 ]; then
        fail 'the age of the containers could not be read'
        return 1
    fi
    if [ "$due" -eq 0 ]; then
        force=(--force-recreate)
        reason="${reason:-the logs are old: no log line stays longer than $LOG_DAYS days}"
    fi

    if [ -n "$reason" ]; then
        if ! media_compose pull --quiet; then
            fail 'the pull failed: the next run tries again'
            return 1
        fi
        # Nobody loses a session for an update. Without an answer, only media services that do not work at all are started: a
        # busy one can fail its health check while people talk, so the question comes first
        local idle=0 works=0
        ask_rooms || idle=$?
        if [ "$idle" -eq 3 ]; then
            log "$reason: a live room is open, so a later run does it"
            return "$status"
        fi
        if [ "$idle" -ne 0 ]; then
            media_works || works=$?
            if [ "$works" -ne 1 ]; then
                fail "the application could not say if a live room is open, so nothing changed. After a change of the key or the secret, start the media services by hand ($RUNBOOK)"
                return 1
            fi
        fi
        log "$reason: starting the media services"
        rm -f -- "$KNOWII_STATE_DIR/passed"
        write_state deploying "$wanted"
        start_media "${force[@]}" || result=$?
    elif [ "$pending" = true ]; then
        # The containers have these files already, so this start changes nothing that runs
        start_media || result=$?
    elif [ -s "$KNOWII_STATE_DIR/passed" ] && [ "$(<"$KNOWII_STATE_DIR/passed")" = "$wanted" ]; then
        return "$status"
    else
        # Files that a person started, or a problem elsewhere at the last check
        check_media || result=$?
    fi

    case "$result" in
    0)
        keep_way_back "$config" && write_state passed "$wanted"
        rm -f -- "$KNOWII_STATE_DIR/deploying"
        [ "$status" -ne 0 ] || rm -f -- "$KNOWII_STATE_DIR/failed"
        log 'the media services run, and they passed every check'
        return "$status"
        ;;
    2)
        keep_way_back "$config"
        rm -f -- "$KNOWII_STATE_DIR/deploying" "$KNOWII_STATE_DIR/passed"
        fail "warning: the media services run and answer the application, but there is a problem elsewhere, and people may not come in: $problem"
        fail 'the services stay as they are. The next run checks again'
        return 1
        ;;
    3)
        fail "warning: $problem. The next run checks again"
        return 1
        ;;
    esac

    # Only files that this script started and that never worked go away
    if [ -e "$KNOWII_STATE_DIR/deploying" ] && [ "$status" -eq 0 ] && { [ ! -s "$KNOWII_STATE_DIR/passed.yaml" ] || [ "$config" != "$(<"$KNOWII_STATE_DIR/passed.yaml")" ]; }; then
        result=0
        roll_back_media "$wanted" || result=$?
        return "$result"
    fi
    fail "the media services do not work: $problem. These files worked before, or a person started them, so they stay. The next run tries again ($RUNBOOK)"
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
    if [ "$KNOWII_KIND" = media ]; then
        update_media
        return
    fi
    if [ -n "$KNOWII_BACKUP" ] && [ -e "${KNOWII_BACKUP_STATE:-/var/lib/knowii-backup}/$KNOWII_BACKUP/restoring" ]; then
        log "a restore of $KNOWII_BACKUP is not finished: nothing to do"
        return 0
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
    check_compose_file "$previous"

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
