#!/usr/bin/env bash
# Encrypted snapshots of one Knowii instance, away from its server, and their restore (#1182, ADR 0030, ADR 0105).
#
#   knowii-backup init <name>                  makes the repository: once
#   knowii-backup run [--before-update] <name> one snapshot; without the option also the clean-up of the old ones
#   knowii-backup list <name>                  the snapshots; exit code 1 when the newest one is too old
#   knowii-backup restore <name> [<snapshot>]  puts a snapshot back (the newest one), and deletes nothing
#   knowii-backup test-restore <name>          restores the newest snapshot in a project of its own, then removes it
#   knowii-backup clean <name>                 deletes what a run left on this server when it was stopped by force
#
# <name> is the file of settings /etc/knowii-backup/<name>.env. The script needs Docker with Compose, flock and curl, and
# nothing of the application: it works while the application is broken. SELF_HOSTING.md, "Backup", is the guide.
# Exit codes: 0 done, 1 failed. A failed run also says so in storage/app/backups.json, which `app:health` reads.
set -euo pipefail
umask 077

readonly GUIDE='SELF_HOSTING.md, "Backup"'
# One version for every server. Read the notes of a new one before you change it
readonly RESTIC_IMAGE='restic/restic:0.20.0@sha256:93999df80d4ac6cb148e82d2ef1fe6a81996f17ff535e772723538211b31555a'
# The defaults of config/retention.php, and the hours of App\Constants (tests/Feature/ServerBackupScriptTest.php ties them)
readonly DEFAULT_DAILY=7 DEFAULT_WEEKLY=4 DEFAULT_MONTHLY=12 STALE_HOURS=26
# Rows that no snapshot keeps: a restore must not open a session that a person ended since
readonly SKIPPED_TABLES='cache cache_locks sessions'
readonly CHECK_FAILED="the check of the storage did not pass. When the next night says it too, make a new repository ($GUIDE)"

log() {
    printf 'knowii-backup: %s\n' "$*"
}

fail() {
    printf 'knowii-backup: %s\n' "$*" >&2
}

# --- Settings ---------------------------------------------------------------------------------------------------------

# The value of the setting $2 in the file $1, as Docker and systemd read it: the last line wins, quotes around it go away
read_setting() {
    local line value='' pattern="^[[:space:]]*(export[[:space:]]+)?$2[[:space:]]*=[[:space:]]*(.*)\$"
    [ -f "$1" ] || return 0
    while IFS= read -r line || [ -n "$line" ]; do
        [[ "$line" =~ $pattern ]] || continue
        value="${BASH_REMATCH[2]%$'\r'}"
        if [[ "$value" =~ ^\"([^\"]*)\" || "$value" =~ ^\'([^\']*)\' ]]; then
            value="${BASH_REMATCH[1]}"
        else
            value="${value%%[[:space:]]#*}"
            value="${value%"${value##*[![:space:]]}"}"
        fi
    done <"$1"
    printf '%s' "$value"
}

# A number of config/retention.php: no number is the default, and 0 is 1
read_period() {
    local value
    value="$(read_setting "$KNOWII_DIR/.env" "RETENTION_BACKUPS_$1")"
    [[ "$value" =~ ^[0-9]{1,4}$ ]] || value="$2"
    value=$((10#$value))
    printf '%s' "$((value > 0 ? value : 1))"
}

# What tells a person about wrong settings comes first: the address outside, and the state folder for app:health
load_settings() {
    NAME="$1"
    if [[ ! "$NAME" =~ ^[a-z0-9][a-z0-9_-]{0,40}$ ]]; then
        problem="the name of the instance has small letters, digits, - and _: $NAME"
        return 1
    fi
    local file="${KNOWII_BACKUP_SETTINGS:-/etc/knowii-backup}/$NAME.env" mode
    local not_private="the settings must be a file of this user that nobody else can read (chmod 600): $file"
    mode="$(stat -c '%a' -- "$file" 2>/dev/null || true)"
    # No value counts in a file that another person can write
    if [ ! -f "$file" ] || [ "$(stat -c '%u' -- "$file")" != "$(id -u)" ] || [ $((8#$mode & 8#22)) -ne 0 ]; then
        problem="$not_private"
        return 1
    fi
    KNOWII_DIR="$(read_setting "$file" KNOWII_DIR)"
    KNOWII_DIR="${KNOWII_DIR%/}"
    COMPOSE_FILE_NAME="$(read_setting "$file" KNOWII_COMPOSE_FILE)"
    COMPOSE_FILE_NAME="${COMPOSE_FILE_NAME:-compose.production.yaml}"
    OVERRIDE_FILE_NAME="$(read_setting "$file" KNOWII_COMPOSE_OVERRIDE_FILE)"
    REPOSITORY="$(read_setting "$file" RESTIC_REPOSITORY)"
    PASSWORD="$(read_setting "$file" RESTIC_PASSWORD)"
    KEY_ID="$(read_setting "$file" AWS_ACCESS_KEY_ID)"
    KEY_SECRET="$(read_setting "$file" AWS_SECRET_ACCESS_KEY)"
    PING_URL="$(read_setting "$file" BACKUP_PING_URL)"
    # Not STATE_DIRECTORY: knowii-update calls this script too, and its unit has another one. Mode 700, from the umask
    local state="${KNOWII_BACKUP_STATE:-/var/lib/knowii-backup}/$NAME"
    [ -e "$state" ] || mkdir -p -- "$state" || true
    if [ ! -d "$state" ] || [ -L "$state" ] || [ "$(stat -c '%u %a' -- "$state")" != "$(id -u) 700" ]; then
        problem="the state folder must be a folder of this user with the mode 700: $state"
        return 1
    fi
    STATE="$state"
    [ -s "$STATE/since" ] || date -u +%FT%TZ >"$STATE/since"

    if [[ "$mode" != ?00 ]]; then
        problem="$not_private"
        return 1
    fi
    local file_name='^[A-Za-z0-9_][A-Za-z0-9._-]*$'
    if [[ "$KNOWII_DIR" != /?* || "$KNOWII_DIR" == *:* || "/$KNOWII_DIR/" == */../* ]]; then
        problem="KNOWII_DIR must be the absolute path of the folder of the Compose project: $KNOWII_DIR"
        return 1
    fi
    if [[ ! "$COMPOSE_FILE_NAME" =~ $file_name || ! "${OVERRIDE_FILE_NAME:-none}" =~ $file_name ]]; then
        problem='KNOWII_COMPOSE_FILE and KNOWII_COMPOSE_OVERRIDE_FILE must be names of files in KNOWII_DIR'
        return 1
    fi
    if [[ ! "$REPOSITORY" =~ ^s3:https?://[^/@[:space:]]+/[^[:space:]]+$ && ! "$REPOSITORY" =~ ^/[^:]+$ ]]; then
        problem='RESTIC_REPOSITORY must be s3:https://<host>/<bucket>, or the absolute path of a folder on another disk'
        return 1
    fi
    if [ "${#PASSWORD}" -lt 20 ]; then
        problem='RESTIC_PASSWORD needs 20 characters or more. Make one with: openssl rand -hex 32'
        return 1
    fi
    if [[ "$REPOSITORY" == s3:* && ( -z "$KEY_ID" || -z "$KEY_SECRET" ) ]]; then
        problem='a storage with S3 needs AWS_ACCESS_KEY_ID and AWS_SECRET_ACCESS_KEY'
        return 1
    fi
}

# What the .env of the application says: the project, and where the files are
load_application() {
    local env_file="$KNOWII_DIR/.env"
    if [ ! -f "$env_file" ] || [ ! -f "$KNOWII_DIR/$COMPOSE_FILE_NAME" ]; then
        fail "$KNOWII_DIR does not hold .env and $COMPOSE_FILE_NAME"
        return 1
    fi
    PROJECT="$(read_setting "$env_file" COMPOSE_PROJECT_NAME)"
    if [[ ! "$PROJECT" =~ ^[a-z0-9][a-z0-9_-]*$ ]]; then
        fail "COMPOSE_PROJECT_NAME of $env_file is missing or wrong"
        return 1
    fi
    ANSWER_VOLUME="${PROJECT}_storage"
    PLACES="$(read_setting "$env_file" KNOWII_PLACES_DIR)"
    PLACES="${PLACES:-places}"
    case "$PLACES" in
    /*) ;;
    ./* | ../*) PLACES="$KNOWII_DIR/$PLACES" ;;
    *) PLACES="${PROJECT}_$PLACES" ;;
    esac
}

# --- Docker -----------------------------------------------------------------------------------------------------------

compose() {
    local files=(-f "$KNOWII_DIR/$COMPOSE_FILE_NAME")
    [ -z "$OVERRIDE_FILE_NAME" ] || files+=(-f "$KNOWII_DIR/$OVERRIDE_FILE_NAME")
    docker compose --progress quiet -p "$PROJECT" --project-directory "$KNOWII_DIR" "${files[@]}" "$@"
}

# A program in the container of restic: container [<options of docker run>] -- <command>. The name of the container lets the
# next run find what a killed run left. Docker keeps no log of it, because its output can hold data. The site goes first when
# the processor is busy
container() {
    local options=()
    while [ "$1" != -- ]; do
        options+=("$1")
        shift
    done
    shift
    docker run --rm --name "knowii-backup-$NAME-$$-$RANDOM" --label "knowii-backup=$NAME" --log-driver none \
        --security-opt no-new-privileges --cpu-shares 128 "${options[@]}" "$RESTIC_IMAGE" "$@"
}

# restic with the options of Docker in the array "mounts". The secrets go through the environment, by their names only: no
# argument of a process holds one. With PATIENCE, it stops after that many seconds: alone, it asks a storage again for 15 minutes
mounts=()
restic() {
    local program=(restic) options=(-e RESTIC_REPOSITORY -e RESTIC_PASSWORD -e AWS_ACCESS_KEY_ID -e AWS_SECRET_ACCESS_KEY -v "$STATE/cache:/cache")
    [ -z "${PATIENCE:-}" ] || program=(timeout "$PATIENCE" restic)
    [[ "$REPOSITORY" != /* ]] || options+=(--mount "type=bind,src=$REPOSITORY,dst=$REPOSITORY")
    RESTIC_REPOSITORY="$REPOSITORY" RESTIC_PASSWORD="$PASSWORD" AWS_ACCESS_KEY_ID="$KEY_ID" AWS_SECRET_ACCESS_KEY="$KEY_SECRET" \
        container --entrypoint "${program[0]}" "${options[@]}" "${mounts[@]}" -- "${program[@]:1}" --cache-dir /cache --quiet "$@"
}

# A command that only reads. A lock that a dead server left must never stop a restore, so it asks for none
restic_read() {
    restic --no-lock "$@"
}

# Whether the storage answers, before any work. A key that ended is a wrong key
open_repository() {
    local status=0
    PATIENCE="${KNOWII_BACKUP_PATIENCE:-120}" restic_read cat config >/dev/null || status=$?
    case "$status" in
    0) return 0 ;;
    10) problem="there is no repository at RESTIC_REPOSITORY ($GUIDE)" ;;
    12) problem='RESTIC_PASSWORD is not the password of the repository' ;;
    *) problem='the storage does not answer, or it refuses the key: see the lines above' ;;
    esac
    return 1
}

# The newest snapshot of this instance: its "id" or its "time". With "whole", only one that has every disk. A time that is still to come
# is of a clock that was wrong: such a snapshot would stay the newest one, and hide each later one
newest() {
    local tags=(--tag knowii)
    [ "${2:-}" != whole ] || tags=(--tag 'knowii,night' --tag 'knowii,update')
    restic_read snapshots --host "$NAME" "${tags[@]}" --json | grep -oE '"(time|id)":"[^"]*"' | cut -d '"' -f 4 | paste -d ' ' - - |
        awk -v now="$(date -u -d '+1 hour' +%FT%TZ)" -v field="$1" '$1 <= now && $1 > time { time = $1; id = $2 } END { print field == "id" ? id : time }' || true
}

# Puts the folder $2/$3 of the snapshot $1 at $4. No such folder is no fault, but a storage that does not answer is one
restore_folder() {
    local list
    list="$(restic_read ls "$1" "$2")" || return 1
    ! grep -qxF -- "$2/$3" <<<"$list" || restic_read restore "$1:$2/$3" --target "$4" --overwrite if-changed
}

remove_containers() {
    local left
    left="$(docker ps --all --quiet --filter "label=knowii-backup=$NAME" 2>/dev/null || true)"
    # shellcheck disable=SC2086 # one word for each container
    [ -z "$left" ] || docker rm --force $left >/dev/null 2>&1 || true
}

# The project of a test, and nothing else: an instance can have the same name, and only a test leaves the file "testing"
remove_test_project() {
    local project="$NAME-restore-test" of_test=(--filter "label=com.docker.compose.project=$NAME-restore-test") volumes
    [ -e "$STATE/testing" ] || return 0
    docker compose -p "$project" down --volumes --remove-orphans --timeout 5 >/dev/null 2>&1 || true
    volumes="$(docker volume ls --quiet "${of_test[@]}")"
    # shellcheck disable=SC2086 # one word for each volume
    if [ -z "$volumes" ] || docker volume rm $volumes >/dev/null; then
        rm -f -- "$STATE/testing"
    else
        fail "the test project $project could not be removed: it holds a copy of the data"
    fi
}

# SQL from the standard input, in the database $1 (empty: the one of the application)
# shellcheck disable=SC2016 # the shell of the container fills them in
sql() {
    compose exec -T -e DATABASE="$1" postgres sh -c 'exec psql --no-psqlrc --quiet --tuples-only --no-align --set=ON_ERROR_STOP=1 --username="$POSTGRES_USER" --dbname="${DATABASE:-$POSTGRES_DB}"'
}

# The number of rows of each table but the skipped ones, one line each: "posts|120"
count_rows() {
    printf '%s\n' "SELECT format('SELECT %L, count(*) FROM %I.%I;', tablename, schemaname, tablename) FROM pg_tables
        WHERE schemaname = 'public' AND tablename <> ALL (string_to_array('$SKIPPED_TABLES', ' ')) ORDER BY tablename \\gexec"
}

# --- The state --------------------------------------------------------------------------------------------------------

# shellcheck disable=SC2317,SC2329 # a trap calls it
stop_here() {
    exit 1
}

# One run at a time. The lock goes with this process, whatever ends it
start_work() {
    exec 9>"$STATE/lock"
    if ! flock --wait "${KNOWII_BACKUP_WAIT:-600}" 9; then
        problem="another run of $NAME works: nothing was done"
        return 1
    fi
    LOCKED=true
    remove_containers
    WORK="$STATE/work"
    rm -rf -- "$WORK"
    mkdir -p -- "$WORK/database" "$WORK/settings" "$STATE/cache"
    trap stop_here INT TERM HUP
    # What a test left that a power cut stopped
    remove_test_project
}

# shellcheck disable=SC2317,SC2329 # a trap calls it
end_work() {
    local status=$?
    trap - EXIT INT TERM HUP
    # Without the lock, the containers are the ones of another run
    [ "$status" -eq 0 ] || [ -z "${LOCKED:-}" ] || remove_containers
    [ -z "${WORK:-}" ] || rm -rf -- "$WORK"
    [ -z "${TEST_PROJECT:-}" ] || remove_test_project
    if [ "$status" -ne 0 ]; then
        [ -n "$problem" ] || [ "$COMMAND" = restore ] || problem="knowii-backup $COMMAND stopped before its end"
        [ -z "$problem" ] || fail "FAILED: $problem"
        if [ "$COMMAND" = restore ] && [ -s "$STATE/restoring" ]; then
            fail "the restore is not finished. Run it again: knowii-backup restore $NAME goes on with the snapshot $(<"$STATE/restoring")"
        fi
        # Without the lock, nothing was done that could fail
        [ -z "${LOCKED:-}" ] || [[ "$COMMAND" != run && "$COMMAND" != test-restore ]] || printf '%s\n' "$problem" >"$STATE/${COMMAND%-restore}-failed"
        [[ "$COMMAND" != run && "$COMMAND" != test-restore ]] || say_result "$problem"
    fi
    exit "$status"
}

# Tells the application what happened. $1: the problem, or nothing
tell_application() {
    local whole='null' failed='null' problem_text='null'
    said="$1"
    # Each of these stays until the same work passes: a good night says nothing about a restore, and the other way round
    [ -n "$said" ] || [ ! -s "$STATE/run-failed" ] || said="$(<"$STATE/run-failed")"
    [ -n "$said" ] || [ ! -s "$STATE/clean-failed" ] || said="$(<"$STATE/clean-failed")"
    [ -n "$said" ] || [ ! -s "$STATE/check-failed" ] || said="$CHECK_FAILED"
    [ -n "$said" ] || [ ! -s "$STATE/test-failed" ] || said="the last test of the restore failed: $(<"$STATE/test-failed")"
    [ ! -s "$STATE/complete" ] || whole="\"$(<"$STATE/complete")\""
    [ -z "$said" ] || failed="\"$(date -u +%FT%TZ)\"" problem_text="\"${said//[\"\\]/}\""
    if [ -n "$ANSWER_VOLUME" ] && docker volume inspect "$ANSWER_VOLUME" >/dev/null 2>&1; then
        printf '{"since": "%s", "complete_at": %s, "failed_at": %s, "problem": %s}\n' "$(<"$STATE/since")" "$whole" "$failed" "$problem_text" |
            container --interactive --entrypoint sh -v "$ANSWER_VOLUME:/storage" -- -c 'cat >/storage/backups.json.new && chmod 644 /storage/backups.json.new && mv /storage/backups.json.new /storage/backups.json' ||
            fail 'the result could not be written for app:health'
    fi
}

# Tells the application, and the service outside
say_result() {
    local said address
    tell_application "$1"
    address="${PING_URL:+$PING_URL${said:+/fail}}"
    # The address is a secret of its own, so it is no argument
    if [ -n "$address" ]; then
        printf 'url = "%s"\n' "$address" | curl --config - --fail --silent --output /dev/null --max-time 20 --retry 3 2>/dev/null || fail 'the call of BACKUP_PING_URL failed'
    fi
}

# --- A snapshot ------------------------------------------------------------------------------------------------------

problem='' ANSWER_VOLUME='' STATE='' PING_URL=''

# The dump and the number of rows of the same moment. People write on while it works
dump_database() {
    local size free
    if ! size="$(sql '' <<<'SELECT pg_database_size(current_database());')" || [[ ! "$size" =~ ^[0-9]+$ ]]; then
        problem='the database does not answer'
        return 1
    fi
    free="$(df --output=avail -B1 -- "$WORK" | tail -n 1)"
    if [ "$free" -lt $((size * 2 + 1024 * 1024 * 1024)) ]; then
        problem="the disk of $STATE has too little space for the dump: it needs twice the database and 1 GB"
        return 1
    fi

    local skipped='' table
    for table in $SKIPPED_TABLES; do
        skipped+=" --exclude-table-data=public.$table"
    done
    # The dump goes to the output, everything else to the errors, and "complete" is the last word only when each step worked
    if ! {
        printf '%s\n' 'BEGIN ISOLATION LEVEL REPEATABLE READ;' "SELECT pg_export_snapshot() AS moment \\gset" '\setenv MOMENT :moment' '\o /dev/stderr'
        count_rows
        printf '%s\n' "\\! pg_dump --username=\"\$POSTGRES_USER\" --dbname=\"\$POSTGRES_DB\" --format=custom --compress=0 --snapshot=\"\$MOMENT\"$skipped" \
            '\if :SHELL_ERROR' 'SELECT 1 / 0;' '\endif' "SELECT 'complete';"
    } | sql '' >"$WORK/database/knowii.dump" 2>"$WORK/said" || [ "$(tail -n 1 "$WORK/said")" != complete ]; then
        grep -vE '^[a-z0-9_]+\|[0-9]+$' "$WORK/said" >&2 || true
        problem='the dump of the database failed'
        return 1
    fi
    # Docker says that all is well when the disk was full while it wrote, so the whole file is read again
    if ! compose exec -T postgres pg_restore --file=/dev/null <"$WORK/database/knowii.dump"; then
        problem='the dump of the database is not whole'
        return 1
    fi
    if ! grep -E '^[a-z0-9_]+\|[0-9]+$' "$WORK/said" >"$WORK/database/rows"; then
        problem='the database has no tables'
        return 1
    fi
}

copy_settings() {
    local file running name
    for file in .env "$COMPOSE_FILE_NAME" ${OVERRIDE_FILE_NAME:+"$OVERRIDE_FILE_NAME"}; do
        cp -- "$KNOWII_DIR/$file" "$WORK/settings/$file" || { problem="$file could not be copied"; return 1; }
    done
    running="$(compose ps --all --quiet app 2>/dev/null | head -n 1 || true)"
    [ -n "$running" ] || return 0
    name="$(docker inspect --format '{{.Config.Image}}' "$running")" || return 1
    # First the digest: a tag such as "main" is another image after an update, and a restore must start the one of the snapshot
    [[ "$name" == *@* ]] || docker image inspect --format '{{range .RepoDigests}}{{println .}}{{end}}' "$(docker inspect --format '{{.Image}}' "$running")" 2>/dev/null |
        grep . | head -n 1 >"$WORK/settings/image" || true
    printf '%s\n' "$name" >>"$WORK/settings/image"
}

# The image of the snapshot, before anything stops. The value of the person who restores wins. Without an image, .env decides
choose_image() {
    local image images=("${KNOWII_IMAGE:-}")
    [ -n "${images[0]}" ] || mapfile -t images < <(cat -- "$WORK/settings/image" 2>/dev/null)
    unset KNOWII_IMAGE
    [ "${#images[@]}" -gt 0 ] || return 0
    for image in "${images[@]}"; do
        if docker image inspect "$image" >/dev/null 2>&1 || docker pull --quiet "$image" >/dev/null; then
            export KNOWII_IMAGE="$image"
            return 0
        fi
    done
    problem="the image of the snapshot is not on this server, and no registry gives it: ${images[*]}. When you build the image yourself, build it again, and name it: KNOWII_IMAGE=<image> knowii-backup $COMMAND $NAME"
    return 1
}

# Every place of the files must be there: Docker makes an empty volume for a name that does not exist
find_files() {
    if ! docker volume inspect "${PROJECT}_storage" >/dev/null 2>&1; then
        problem="the volume ${PROJECT}_storage does not exist"
        return 1
    fi
    mounts=(-v "$WORK/database:/knowii/database:ro" -v "$WORK/settings:/knowii/settings:ro" -v "${PROJECT}_storage:/knowii/storage:ro")
    local names name type has_places=false
    names="$(read_setting "$KNOWII_DIR/.env" STORAGE_PLACES)"
    if [[ "$PLACES" == /* && -d "$PLACES" ]] || { [[ "$PLACES" != /* ]] && docker volume inspect "$PLACES" >/dev/null 2>&1; }; then
        has_places=true
        mounts+=(-v "$PLACES:/knowii/places:ro")
    fi
    # A place that is away does not stop the snapshot of the others. The run fails at its end
    for name in ${names//,/ }; do
        type="$(read_setting "$KNOWII_DIR/.env" "STORAGE_${name^^}_TYPE")"
        if [ "$type" != local ]; then
            missing+=("$name (its type is $type: this version copies the disks of the server only)")
        elif [ "$has_places" = false ] || ! container --entrypoint test "${mounts[@]}" -- -f "/knowii/places/$name/.knowii-place.json"; then
            missing+=("$name (its disk is not mounted, or was never checked)")
        fi
    done
}

# One snapshot, at most three tries: a file that people delete while restic reads makes it say 3, and the next try is short
make_snapshot() {
    local tag="$1" status try app_name excludes=(--exclude /knowii/storage/exports --exclude /knowii/storage/backup-temp --exclude '/knowii/storage/backups.json*' --exclude lost+found)
    app_name="$(read_setting "$KNOWII_DIR/.env" APP_NAME)"
    # The archives of backup:run would keep deleted data for longer than the policy says
    [[ -z "$app_name" || "$app_name" == */* ]] || excludes+=(--exclude "/knowii/storage/${app_name//[*?[\\]/?}/*.zip")
    for try in 1 2 3; do
        status=0
        restic backup --host "$NAME" --tag "knowii,$tag" --group-by host "${excludes[@]}" --json /knowii >"$WORK/summary" || status=$?
        [ "$status" -eq 3 ] || break
        log "some files could not be read (try $try of 3)"
    done
    SNAPSHOT="$(grep -o '"snapshot_id":"[0-9a-f]*"' "$WORK/summary" | tail -n 1 | cut -d '"' -f 4 || true)"
    case "$status" in
    0) ;;
    3) missing+=('files that cannot be read: see the lines above') ;;
    11) problem='another program holds the lock of the repository. A lock that a stopped run left ends after 30 minutes' ;;
    *) problem='the snapshot could not be sent to the storage' ;;
    esac
    [ -z "$problem" ] || return 1
    # Ask the storage: a snapshot counts when it is in the list
    if [ -z "$SNAPSHOT" ] || [[ "$(restic_read snapshots --json "$SNAPSHOT" || true)" != *"\"id\":\"$SNAPSHOT\""* ]]; then
        problem='the storage does not have the snapshot that was just made'
        return 1
    fi
}

# By default, restic leaves up to 5% of data that no snapshot has: what people deleted would stay in the storage
forget() {
    restic forget --host "$NAME" --group-by '' --prune --max-unused 0 "$@" >/dev/null
}

# The old snapshots go: the numbers of the privacy policy, and nothing older than its longest period. A snapshot without one of the disks never
# takes the place of a whole one: it has numbers of its own, and it stays for days only
clean_up() {
    local daily weekly monthly longest weeks status=0
    # $1: the time of the snapshot before this one. The clock of a server can be wrong for a night, and then each snapshot looks old
    if [ -n "$1" ] && [[ "$1" < "$(date -u -d '-32 days' +%FT%TZ)" ]]; then
        log "the snapshot before this one is of $1. The old ones stay until the next night: is the clock of this server right?"
        return 0
    fi
    daily="$(read_period DAILY "$DEFAULT_DAILY")"
    weekly="$(read_period WEEKLY "$DEFAULT_WEEKLY")"
    monthly="$(read_period MONTHLY "$DEFAULT_MONTHLY")"
    # As App\Support\Retention: the days and the weeks can be longer than the months
    weeks=$(((daily + 7 * weekly + 27) / 28))
    longest=$((monthly > weeks ? monthly : weeks))
    # --keep-monthly counts the months that have a snapshot, so it alone keeps older ones after a pause
    forget --tag knowii --keep-within "${longest}m" &&
        forget --tag knowii,night --tag knowii,update --keep-daily "$daily" --keep-weekly "$weekly" --keep-monthly "$monthly" &&
        forget --tag knowii,partial --keep-daily "$daily" || status=$?
    if [ "$status" -eq 0 ]; then
        touch -- "$STATE/cleaned"
        rm -f -- "$STATE/clean-failed"
        log "no snapshot is older than $longest months. The numbers: $daily daily, $weekly weekly, $monthly monthly"
    elif [ -z "$(find "$STATE/cleaned" -mtime -3 2>/dev/null)" ]; then
        problem='the old snapshots could not be deleted, for 3 days or longer'
        printf '%s\n' "$problem" >"$STATE/clean-failed"
        return 1
    else
        fail 'the old snapshots could not be deleted now: the next night tries again'
    fi
}

# Once a week, one part of 52 of the data is read again, so a year reads all of it. A part with a fault is read each night
check_storage() {
    local part
    part="$(cat -- "$STATE/check-failed" 2>/dev/null || true)"
    if [ -z "$part" ]; then
        [ "$(date +%u)" -eq 7 ] || return 0
        part="$(((10#$(date +%V) - 1) % 52 + 1))/52"
    fi
    if restic check --read-data-subset="$part" >/dev/null; then
        rm -f -- "$STATE/check-failed"
    else
        printf '%s\n' "$part" >"$STATE/check-failed"
        problem="$CHECK_FAILED"
        return 1
    fi
}

run() {
    local tag=night missing=() before
    [ "$BEFORE_UPDATE" = false ] || tag=update
    load_application || return 1
    start_work || return 1
    if [ -e "$STATE/restoring" ]; then
        problem="a restore is not finished, so nothing was copied. Run it again, or delete $STATE/restoring when the instance is good"
        return 1
    fi
    open_repository || return 1
    dump_database || return 1
    copy_settings || return 1
    find_files || return 1
    # Only the locks that a stopped run left for 30 minutes
    restic unlock || true
    before="$(newest time)"
    [ "${#missing[@]}" -eq 0 ] || tag=partial
    make_snapshot "$tag" || return 1
    if [ "${#missing[@]}" -gt 0 ]; then
        [ "$BEFORE_UPDATE" = true ] || clean_up "$before" || true
        printf -v problem '%s, and ' "${missing[@]}"
        problem="the snapshot ${SNAPSHOT:0:8} is there, but without: ${problem%, and }"
        return 1
    fi
    date -u +%FT%TZ >"$STATE/complete"
    log "snapshot ${SNAPSHOT:0:8} of $NAME is in the storage"
    if [ "$BEFORE_UPDATE" = false ]; then
        clean_up "$before" || return 1
        check_storage || return 1
    fi
    rm -f -- "$STATE/run-failed"
    say_result ''
}

# The units call it when a run ended: only a run that was stopped by force leaves the dump, the settings, a container or a test project.
# The lock says that nobody works with them now, and a restore that is not finished keeps what it has
clean() {
    [ ! -e "$STATE/restoring" ] || return 0
    KNOWII_BACKUP_WAIT=0 start_work || problem=''
}

# The name of the file of settings is the name in the storage, and a person on a new server can have taken another one
no_snapshot() {
    printf 'there is no whole snapshot of %s. ' "$NAME"
    printf 'The storage has snapshots of: %s' "$(restic_read snapshots --tag knowii --json | grep -o '"hostname":"[^"]*"' | cut -d '"' -f 4 | sort -u | paste -s -d ' ' || true)"
}

list() {
    open_repository || return 1
    restic_read snapshots --host "$NAME" --tag knowii
    local newest
    newest="$(newest time whole)"
    if [ -z "$newest" ]; then
        problem="$(no_snapshot)"
        return 1
    fi
    if [ "$(date -d "$newest" +%s)" -lt $(($(date +%s) - STALE_HOURS * 3600)) ]; then
        problem="the newest whole snapshot of $NAME is older than $STALE_HOURS hours: $newest"
        return 1
    fi
}

init() {
    load_application || return 1
    start_work || return 1
    restic init || return 1
    date -u +%FT%TZ >"$STATE/since"
    say_result ''
    log "the repository is ready. Keep a copy of ${KNOWII_BACKUP_SETTINGS:-/etc/knowii-backup}/$NAME.env in your password manager: without RESTIC_PASSWORD, nobody can read a snapshot"
}

# --- A restore -------------------------------------------------------------------------------------------------------

# The dump, the settings and the numbers of the snapshot $1, in the work folder
fetch_snapshot() {
    log "reads the snapshot $1"
    mounts=(-v "$WORK:/target")
    restic_read restore "$1:/knowii/database" --target /target/database && restic_read restore "$1:/knowii/settings" --target /target/settings
}

# The database is there, also after a stop between the new name of the one of before and the new one. template0 is the one that nobody uses
make_database() {
    printf '%s\n' '\getenv database POSTGRES_DB' "SELECT format('CREATE DATABASE %I TEMPLATE template0', :'database') WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = :'database') \gexec" | sql template1
}

# Starts the database. The image makes a new one with a server that listens on no address, and stops that one again
start_database() {
    local try
    compose up --detach --wait postgres || return 1
    for try in $(seq 1 120); do
        # shellcheck disable=SC2016 # the shell of the container fills it in
        ! compose exec -T postgres sh -c 'pg_isready --quiet --host=127.0.0.1 --username="$POSTGRES_USER"' || return 0
        sleep "${KNOWII_BACKUP_PAUSE:-1}"
    done
    fail 'the database does not start'
    return 1
}

# Loads the dump into the database of the project, which must be empty, and compares the rows of each table
load_database() {
    log 'loads the database'
    # shellcheck disable=SC2016 # the shell of the container fills them in
    if ! compose exec -T postgres sh -c 'exec pg_restore --username="$POSTGRES_USER" --dbname="$POSTGRES_DB" --exit-on-error --single-transaction --no-owner --no-acl' <"$WORK/database/knowii.dump"; then
        fail 'the dump could not be loaded'
        return 1
    fi
    count_rows | sql '' >"$WORK/rows"
    if ! diff -- "$WORK/database/rows" "$WORK/rows" >&2; then
        fail 'the rows of the database are not the ones of the snapshot: see the lines above'
        return 1
    fi
    log "every row is back: $(awk -F '|' '{ tables++; rows += $2 } END { printf "%d rows in %d tables", rows, tables }' "$WORK/rows")"
    # A question of that day about a new owner can be taken back since: the owner asks again
    # A version without this table is restored too
    sql '' <<<"SELECT 'DELETE FROM ownership_offers' WHERE to_regclass('public.ownership_offers') IS NOT NULL \\gexec"
}

# A disk was away when the snapshot $1 was made: its files come from the newest snapshot that has every disk
fill_places() {
    local names name whole
    [[ "$(restic_read snapshots --json "$1")" == *'"partial"'* ]] || return 0
    whole="$(newest id whole)"
    names="$(read_setting "$KNOWII_DIR/.env" STORAGE_PLACES)"
    for name in ${names//,/ }; do
        [[ "$(restic_read ls "$1" "/knowii/places/$name" 2>/dev/null || true)" != *"/$name/.knowii-place.json"* ]] || continue
        if [ -z "$whole" ]; then
            log "no snapshot has the files of $name"
        else
            log "the disk $name was away when this snapshot was made: its files come from the snapshot ${whole:0:8}"
            # With --include, the folder of the disk gets its owner back too
            restic_read restore "$whole:/knowii/places" --target /target/places --include "/$name" --overwrite if-changed || return 1
        fi
    done
}

# Before a worker starts: the emails of the snapshot went out since, so none goes twice. The jobs of the other queues stay. A reminder
# of the end of an access whose moment came after the snapshot has no mark in it: its line is written now, and its email goes with the others.
# The image is the one of the snapshot: a version without the command or without the table has nothing to do there
drop_emails() {
    local gone
    # shellcheck disable=SC2016 # the shell of the container fills it in
    compose run --rm --no-deps -T -e MAIL_MAILER=log -e MAIL_QUEUE=mail --entrypoint sh app -c 'php artisan migrate --force --quiet && commands="$(php artisan list --raw)" &&
        case "$commands" in *access:remind*) php artisan access:remind ;; esac' || return 1
    gone="$(sql '' <<<"WITH gone AS (DELETE FROM jobs WHERE queue = 'mail' RETURNING 1) SELECT count(*) FROM gone;
        SELECT CASE WHEN to_regclass('public.notification_mail_waits') IS NULL THEN 'SELECT 0' ELSE 'WITH gone AS (DELETE FROM notification_mail_waits RETURNING 1) SELECT count(*) FROM gone' END \\gexec")" || return 1
    log "${gone%%$'\n'*} emails in the queue and ${gone##*$'\n'} planned ones are deleted, so that none goes out twice. The notifications stay in the application"
}

# The files of the snapshot $1 into the volumes of the project. Files that are there stay
load_files() {
    local id
    log 'copies the files back'
    # Compose makes the volumes, so that they belong to the project
    compose create --no-build app >/dev/null || return 1
    mounts=(-v "${PROJECT}_storage:/target/storage" -v "$PLACES:/target/places")
    restore_folder "$1" /knowii storage /target/storage || return 1
    restore_folder "$1" /knowii places /target/places || return 1
    fill_places "$1" || return 1
    # What people had removed from a film stays removed, whatever the day of the database is. With --include, the folder gets its
    # owner back too: a target that restic makes itself belongs to root
    id="$(newest id)"
    [ -n "$id" ] || return 1
    restic_read restore "$id:/knowii/storage" --target /target/storage --include /removals --overwrite if-changed
}

# A disk of the files that is not mounted: its files would go to the disk of the server, and nobody would see it
check_places() {
    local names name folder
    [[ "$PLACES" == /* ]] || return 0
    names="$(read_setting "$KNOWII_DIR/.env" STORAGE_PLACES)"
    for name in ${names//,/ }; do
        folder="$PLACES/$name"
        [ "$(read_setting "$KNOWII_DIR/.env" "STORAGE_${name^^}_TYPE")" = local ] || continue
        if [ ! -e "$folder/.knowii-place.json" ] && ! mountpoint -q -- "$folder"; then
            fail "no disk is mounted at $folder. Mount it. When this server has no such disk: mkdir -p $folder && touch $folder/.knowii-place.json. Nothing changed"
            return 1
        fi
    done
}

restore() {
    local wanted="${1:-latest}" id answer database old folder key keys
    start_work || return 1
    open_repository || return 1
    # A newer snapshot could hold the half state of a restore that stopped
    [ "$wanted" != latest ] || [ ! -s "$STATE/restoring" ] || wanted="$(<"$STATE/restoring")"
    if [ "$wanted" = latest ]; then
        wanted="$(newest id)"
        [ -n "$wanted" ] || { problem="$(no_snapshot)"; return 1; }
    fi
    id="$wanted"
    restic_read snapshots "$id" || return 1
    fetch_snapshot "$id" || return 1

    local file
    for file in .env "$COMPOSE_FILE_NAME" ${OVERRIDE_FILE_NAME:+"$OVERRIDE_FILE_NAME"}; do
        if [ ! -e "$KNOWII_DIR/$file" ]; then
            install -D -m 0600 -- "$WORK/settings/$file" "$KNOWII_DIR/$file"
            log "$KNOWII_DIR/$file is back"
        fi
    done
    # The settings of now stay. They read the snapshot when they have its key, also as one of the keys of before
    key="$(read_setting "$WORK/settings/.env" APP_KEY)"
    keys="$(read_setting "$KNOWII_DIR/.env" APP_KEY),$(read_setting "$KNOWII_DIR/.env" APP_PREVIOUS_KEYS)"
    if [ -z "$key" ] || [[ ",$keys," != *",$key,"* ]]; then
        fail "APP_KEY of $KNOWII_DIR/.env is not the one of the snapshot, and APP_PREVIOUS_KEYS does not have it, so two-factor codes and invite links could not be read. Add the key of the snapshot to APP_PREVIOUS_KEYS, or move your .env away to get the one of the snapshot. Nothing changed"
        return 1
    fi
    load_application || return 1
    check_places || return 1
    # An empty folder gets the .env of the snapshot, with the name of the project: never the containers of another folder
    for folder in $(docker ps --all --filter "label=com.docker.compose.project=$PROJECT" --format '{{.Label "com.docker.compose.project.working_dir"}}' | sort -u); do
        if [ -d "$folder" ] && [ ! "$folder" -ef "$KNOWII_DIR" ]; then
            fail "the project $PROJECT runs from $folder, and KNOWII_DIR is $KNOWII_DIR. To try a restore beside an instance: knowii-backup test-restore $NAME. Nothing of the instance changed"
            return 1
        fi
    done
    printf '%s\n' "This stops $PROJECT, puts its database and its files back to this snapshot, and starts it again." \
        'The database of now gets another name. A file that is not in the snapshot stays, and a file that changed since (a legal text, for example) gets the content of the snapshot.' \
        'When this server updates itself, stop that first: systemctl stop "knowii-update@*.timer". It would put the newest version back.'
    if [ "$ASSUME_YES" = false ]; then
        read -r -p "Type the name of the instance ($NAME) to go on: " answer || true
        [ "$answer" = "$NAME" ] || { fail 'stopped: nothing changed'; return 1; }
    fi

    choose_image || return 1
    log "starts the database, and stops the rest. The image of the application: ${KNOWII_IMAGE:-the one of .env}"
    # Until the end: no snapshot of a half instance, and no update
    printf '%s\n' "$id" >"$STATE/restoring" || return 1
    # shellcheck disable=SC2046 # one word for each service
    compose stop $(compose config --services | grep -vx postgres) || return 1
    start_database || return 1
    make_database || return 1
    if [ -n "$(sql '' <<<"SELECT 1 FROM pg_tables WHERE schemaname = 'public' LIMIT 1;")" ]; then
        database="$(sql '' <<<'SELECT current_database();')"
        old="${database}_before_$(date -u +%Y%m%d_%H%M%S)"
        printf 'ALTER DATABASE "%s" RENAME TO "%s";\n' "$database" "$old" | sql template1 || return 1
        make_database || return 1
        log "the database of before is \"$old\""
    fi
    load_database || return 1
    load_files "$id" || return 1
    drop_emails || return 1
    log 'starts the application'
    if ! compose up --detach --wait --wait-timeout 600; then
        compose ps --all >&2 || true
        fail "the application does not start. The reason: cd $KNOWII_DIR && docker compose -f $COMPOSE_FILE_NAME logs --tail 50 app"
        return 1
    fi
    check_health || return 1
    check_sign_in || return 1
    compose exec -T app php artisan storage:compare --with-new || true
    log "$NAME is back. Rows without a file are files that people deleted during the snapshot, or added after it"
    log 'Now sign in yourself, open a page with an image, and look at the two-factor code of your account'
    [ -z "${KNOWII_IMAGE:-}" ] || [ "$KNOWII_IMAGE" = "$(read_setting "$KNOWII_DIR/.env" KNOWII_IMAGE)" ] ||
        log "It runs the image of the snapshot. To stay on it, write in $KNOWII_DIR/.env: KNOWII_IMAGE=$KNOWII_IMAGE"
    # A restore that began twice leaves two
    for old in $(sql '' <<<"SELECT datname FROM pg_database WHERE starts_with(datname, current_database() || '_before_') ORDER BY 1;"); do
        log "When you are sure, delete the database of before: cd $KNOWII_DIR && docker compose -f $COMPOSE_FILE_NAME exec postgres sh -c 'dropdb --username=\"\$POSTGRES_USER\" $old'"
    done
    rm -f -- "$STATE/restoring"
    tell_application ''
    systemctl is-enabled --quiet "knowii-backup@$NAME.timer" 2>/dev/null || log "The backups do not run by themselves on this server: start their timers ($GUIDE)"
}

# The scheduler and the mail worker say that they run a moment after their start, and nothing in the snapshot says it for them
check_health() {
    local try
    for try in $(seq 1 12); do
        ! compose exec -T app php artisan app:health || return 0
        [ "$try" -eq 12 ] || log 'not every part runs yet: looks again in 10 seconds'
        sleep "${KNOWII_BACKUP_PAUSE:-10}"
    done
    return 1
}

# The sign-in page opens, and a wrong password gets the usual answer: the session, APP_KEY and the table of the accounts work
check_sign_in() {
    if ! compose exec -T app sh -s <<'SH'; then
set -eu
page="$(mktemp)" answer="$(mktemp)"
host="${APP_URL#*://}"
ask() { curl --silent --output "$answer" --max-time 20 --header "Host: ${host%%/*}" --header 'X-Forwarded-Proto: https' --dump-header "$page" "$@"; }
ask http://127.0.0.1:8000/login
cookies="$(sed -n 's/^[Ss]et-[Cc]ookie: \([^;]*\).*/\1/p' "$page" | paste -s -d ';')"
token="$(printf '%s' "$cookies" | tr ';' '\n' | sed -n 's/^XSRF-TOKEN=//p' | sed 's/%3D/=/g')"
ask --header "Cookie: $cookies" --header "X-XSRF-TOKEN: $token" --header 'Accept: application/json' --data 'email=nobody@example.invalid&password=not-a-password' http://127.0.0.1:8000/login
grep -q '"validationIssue"' "$answer"
SH
        fail 'the sign-in page does not answer as it should'
        return 1
    fi
    log 'the sign-in works: a wrong password gets the usual answer'
}

# Nothing of a test may reach the instance: each volume and network belongs to the test, and it writes in no folder of the server
check_test_project() {
    local config
    config="$(compose config)" || return 1
    # A volume with a "device" is a folder of the server under another name
    if grep -E '^    (name|external|container_name|network_mode): |^      device: ' <<<"$config" | grep -vE "^    name: \"?${TEST_PROJECT}_" >&2 ||
        ! awk '/^ ? ? ? ? ? ?[^ ]/ { open += bind; bind = /^      - type: bind$/ } /^        read_only: true$/ { bind = 0 } END { exit open + bind > 0 }' <<<"$config"; then
        problem="the test cannot use $COMPOSE_FILE_NAME: it has a volume, a network or a container with a fixed name, or a folder of the server without :ro"
        return 1
    fi
}

test_restore() {
    local id begin=$SECONDS size free
    start_work || return 1
    open_repository || return 1
    [ ! -f "$KNOWII_DIR/.env" ] || load_application || return 1
    id="$(newest id)"
    [ -n "$id" ] || { problem="$(no_snapshot)"; return 1; }
    size="$(restic_read stats "$id" --mode restore-size --json | grep -o '"total_size":[0-9]*' | cut -d : -f 2)"
    free="$(($(container --entrypoint df -- -Pk / | awk 'NR == 2 { print $4 }') * 1024))"
    if [ "$free" -lt $((size + size / 5 + 2 * 1024 * 1024 * 1024)) ]; then
        problem="the disk of Docker has too little space for a test of $((size / 1024 / 1024)) MB. Run it on another computer"
        return 1
    fi
    fetch_snapshot "$id" || return 1

    # From here, everything belongs to a project of its own, with the settings of the snapshot
    TEST_PROJECT="$NAME-restore-test"
    KNOWII_DIR="$WORK/settings" PROJECT="$TEST_PROJECT" PLACES="${TEST_PROJECT}_places"
    # The values of this server (ports, folders) stay out: the test never touches a folder of the instance
    OVERRIDE_FILE_NAME=''
    export COMPOSE_PROJECT_NAME="$TEST_PROJECT" KNOWII_PLACES_DIR=places KNOWII_APP_PORT=0 KNOWII_REVERB_PORT=0
    choose_image || return 1
    check_test_project || return 1
    if [ -n "$(docker ps --all --quiet --filter "label=com.docker.compose.project=$PROJECT")$(docker volume ls --quiet --filter "label=com.docker.compose.project=$PROJECT")" ]; then
        problem="there is a Compose project $PROJECT that no test made. A test needs this name for itself, so nothing was done"
        return 1
    fi
    touch -- "$STATE/testing"
    start_database || return 1
    load_database || return 1
    load_files "$id" || return 1
    drop_emails || return 1
    # Without the start of the image: no page is asked, so no cache is needed. No mail leaves
    compose run --rm --no-deps -T -e MAIL_MAILER=log --entrypoint sh app -c 'php artisan app:health --only=database,migrations,cache,queue && { php artisan storage:compare --with-new || true; }' || return 1
    rm -f -- "$STATE/test-failed"
    tell_application ''
    log "the snapshot ${id:0:8} can be restored: $((size / 1024 / 1024)) MB in $((SECONDS - begin)) seconds"
}

usage() {
    fail 'usage: knowii-backup init|run|list|restore|test-restore|clean [--before-update] [--yes] <name> [<snapshot>]'
    exit 1
}

main() {
    COMMAND="${1:-}" BEFORE_UPDATE=false ASSUME_YES=false
    [ $# -eq 0 ] || shift
    local words=() word
    for word in "$@"; do
        case "$word" in
        --before-update) BEFORE_UPDATE=true ;;
        --yes) ASSUME_YES=true ;;
        -*) usage ;;
        *) words+=("$word") ;;
        esac
    done
    [ "${#words[@]}" -ge 1 ] || usage
    # Compose must never find the file of another project in the folder where a person stands
    cd /
    unset COMPOSE_FILE COMPOSE_PROFILES
    trap end_work EXIT
    if ! load_settings "${words[0]}"; then
        # The volume where app:health reads the problem. The settings that are wrong can be others
        [ -z "$STATE" ] || load_application 2>/dev/null || true
        exit 1
    fi
    case "$COMMAND" in
    init) init ;;
    run) run ;;
    list) list ;;
    restore) restore "${words[1]:-}" ;;
    test-restore) test_restore ;;
    clean) clean ;;
    *) usage ;;
    esac
    # Bash reads a script while it runs: without this line, a new version of the file could end a run
    exit
}

main "$@"
