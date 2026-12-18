#!/usr/bin/env bash
# Only the back-end tests that a change touches (#1740). Run it where PHP runs (in the container), from any folder.
#
#   bash tools/test/affected.sh            the changes against origin/main (the commits of the branch and the files
#                                          that are not committed yet)
#   bash tools/test/affected.sh <base>     against another branch or commit
#   bash tools/test/affected.sh --fresh    and record the map of the tests again (about 5 minutes)
#
# What it runs, in this order. When it cannot know which tests a change reaches, it runs more, and says why: a test that
# does not run when it should is worse than a slower run.
#   1. The full suite (tools/test/run.sh), when a change can reach every test: Composer, the PHPUnit configuration,
#      config/, routes/, database/migrations/, database/schema/, app/Providers/, bootstrap/, tests/Pest.php,
#      tests/TestCase.php, tests/Fixtures/, tools/test/, .env files; a file of resources/ other than a view (the
#      application reads them: the map cannot see them); a page of apps/knowii/src/Pages that is gone, also by a rename (the
#      Inertia tests check that a page exists); a file outside the PHP code of the application that the code or the test setup names.
#      The script stops there.
#   2. Always: all of tests/Unit, and the feature tests that read the files of the tree (the mail classes, the
#      architecture, the legal texts, the OpenAPI document, the Bruno collection...). Also the feature tests that name a
#      changed file that the map cannot see (a file outside app/, database/, lang/, resources/ and tests/: the front end,
#      public/, deploy/, docker/, the documentation...): a search of its name and of its folders, by their path or by
#      their name (a common name such as public or src only by its path).
#   3. The other tests that the change touches, with the test impact analysis of Pest (`--tia --filtered`). Pest keeps a
#      map of the files that each test runs (recorded with PCOV) and runs the tests of the PHP files and of the views that
#      changed since the commit of its record and its last run (not since <base>: a test that passed on the same content
#      does not run again; a test that failed does), the changed and the new test files, and every test for a change
#      that its map cannot place (a language file or a view that no test loaded, a file of app/ that is not PHP). A
#      change of comments or of white space only runs nothing: Pest compares the code without them, on purpose.
#      The map is in ~/.pest/tia of the container user, one for each clone or worktree: a new container has none. The
#      first run records it: every test runs once with PCOV, about 5 minutes. A map with no record for the branch (made
#      on another branch, and the default branch has no record either) would see only the files that are not committed:
#      the script records it again. After a rebase, Pest records it again itself.
#
# A pull request still runs the full suite in CI: this command is for the work before it.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$root"

fresh=()
base="origin/main"
for argument in "$@"; do
  case "$argument" in
    --fresh) fresh=(--fresh) ;;
    *) base="$argument" ;;
  esac
done

# A git worktree inside the development container: its .git file points to the path of the host, which the container
# does not have. Point git to the same folder under the mount of the main clone.
if ! git rev-parse --git-dir > /dev/null 2>&1 && [ -f .git ]; then
  gitdir="$(sed -n 's/^gitdir: //p' .git)"
  worktree_name="$(basename "$gitdir")"
  folder="$root"
  while [ "$folder" != "/" ]; do
    folder="$(dirname "$folder")"
    if [ -d "$folder/.git/worktrees/$worktree_name" ]; then
      export GIT_DIR="$folder/.git/worktrees/$worktree_name"
      export GIT_WORK_TREE="$root"
      break
    fi
  done
fi

if ! merge_base="$(git merge-base "$base" HEAD 2>/dev/null)"; then
  echo "affected.sh: no common commit with $base (git fetch origin first?)" >&2
  exit 2
fi

mapfile -t changed < <({
  # --no-renames: a renamed file gives its old path too (the old path is gone). core.quotePath=false: git writes a
  # name with other characters than ASCII as it is, so the rules below can read it.
  git -c core.quotePath=false diff --no-renames --name-only "$merge_base"
  git -c core.quotePath=false ls-files --others --exclude-standard
} | sort -u)

echo "affected.sh: ${#changed[@]} changed file(s) against $base ($(git rev-parse --short "$merge_base"))"

# The PHP code of the application and of the test setup: a file that it names can reach any test
code_paths=(app bootstrap config database lang resources/views routes tests/Pest.php tests/TestCase.php)

# 1. A change that can reach every test
full_suite='^(composer\.(json|lock)|phpunit\.xml(\.dist)?|\.env(\..*)?|config/.*|routes/.*|database/migrations/.*|database/schema/.*|app/Providers/.*|bootstrap/.*|tests/Pest\.php|tests/TestCase\.php|tests/Fixtures/.*|tools/test/.*)$'
full_reason=""
blind=()
for file in "${changed[@]}"; do
  if [[ "$file" =~ $full_suite ]]; then
    full_reason="$file changed"
    break
  fi
  case "$file" in
    resources/views/*) ;;
    resources/*)
      full_reason="$file changed: the application reads the files of resources/, the map cannot see them"
      break
      ;;
    apps/knowii/src/Pages/*)
      if [ ! -e "$file" ]; then
        full_reason="$file is gone: the Inertia tests check that their page exists"
        break
      fi
      ;;
    app/* | database/* | lang/* | tests/*) ;;
    *) blind+=("$file") ;;
  esac
done

# A file that the map cannot see: the code that names it can reach any test. It names it with its whole path (not as
# the end of a longer path), or with its name between quotes or after a slash ('humans.txt', '.well-known/security.txt')
if [ -z "$full_reason" ]; then
  for file in "${blind[@]}"; do
    path_pattern="$(printf '%s' "$file" | sed 's/[][\.*^$+?(){}|]/\\&/g')"
    name_pattern="$(basename "$file" | sed 's/[][\.*^$+?(){}|]/\\&/g')"
    code_pattern="(^|[^[:alnum:]_./-])$path_pattern([^[:alnum:]_./-]|\$)|['\"/]$name_pattern['\"]"
    mapfile -t naming < <(grep -rlE "$code_pattern" "${code_paths[@]}" 2> /dev/null || true)
    if [ "${#naming[@]}" -gt 0 ]; then
      full_reason="$file changed: the code names it (${naming[*]:0:3})"
      break
    fi
  done
fi

if [ -n "$full_reason" ]; then
  echo "affected.sh: $full_reason: the full suite runs"
  exec bash tools/test/run.sh
fi

# 2. The tests that always run: tests/Unit and the feature tests that read files of the tree
guard_pattern='applicationPhpFiles\(|applicationMailClasses\(|applicationMailSendsWithoutAClass\(|RecursiveDirectoryIterator|File::allFiles\(|Finder|file_get_contents\((base_path|app_path|resource_path|database_path)|scramble:export|[Bb]runo'
mapfile -t guards < <(grep -l -E "$guard_pattern" tests/Feature/*.php | sort)

# And the feature tests that name a changed file that the map cannot see: its name, or one of its folders. A folder is
# named with its path from the root ("deploy/knowii.net/", 'deploy/knowii.net'), or with its own name ("legal/", 'legal'
# or "legal"). A name that is a common word (public, src, lib...) names a folder only with its path from the root
# ("public/", "libs/common/src/") or as the argument of a path function (base_path('public'), public_path(...)): alone,
# 'public' is also the name of a disk or of a visibility, and "src/" is in the path of every file of the front end.
common_folder_names=' app apps lib libs public resources src tests '
feature_tests_that_name() {
  local file="$1" folder name needles
  needles=(-e "$(basename "$file")")
  folder="$(dirname "$file")"
  while [ "$folder" != "." ]; do
    name="$(basename "$folder")"
    needles+=(-e "$folder/")
    if [[ "$common_folder_names" != *" $name "* ]]; then
      needles+=(-e "$name/" -e "'$name'" -e "\"$name\"")
    fi
    if [[ "$folder" == */* ]]; then
      needles+=(-e "'$folder'" -e "\"$folder\"")
    else
      needles+=(-e "_path('$folder'" -e "_path(\"$folder\"" -e "${folder}_path(")
    fi
    folder="$(dirname "$folder")"
  done
  grep -rlF "${needles[@]}" tests/Feature --include='*.php' || true
}
named=()
for file in "${blind[@]}"; do
  mapfile -t found < <(feature_tests_that_name "$file")
  if [ "${#found[@]}" -gt 0 ]; then
    echo "affected.sh: $file is not in the map: ${#found[@]} feature file(s) name it"
    named+=("${found[@]}")
  else
    echo "affected.sh: $file is not in the map, and no test or PHP code names it"
  fi
done
mapfile -t extra < <(printf '%s\n' "${named[@]}" | grep -v '^$' | sort -u | comm -23 - <(printf '%s\n' "${guards[@]}"))

mkdir -p tmp
always_config="tmp/phpunit-affected-always.xml"
{
  sed -n '1,/<testsuites>/p' phpunit.xml | sed 's#bootstrap="vendor/#bootstrap="../vendor/#; s#"vendor/phpunit/#"../vendor/phpunit/#'
  echo '        <testsuite name="Always">'
  echo '            <directory>../tests/Unit</directory>'
  for file in "${guards[@]}" "${extra[@]}"; do
    echo "            <file>../$file</file>"
  done
  echo '        </testsuite>'
  sed -n '/<\/testsuites>/,$p' phpunit.xml | sed 's#<directory>app</directory>#<directory>../app</directory>#'
} > "$always_config"

echo "affected.sh: tests/Unit, ${#guards[@]} feature file(s) that read the tree and ${#extra[@]} that name a changed file"
bash tools/test/run.sh --configuration "$always_config"

# 3. The tests that the change touches (Pest needs a coverage driver to keep its map)
if [ "${#changed[@]}" -eq 0 ] && [ "${#fresh[@]}" -eq 0 ]; then
  echo "affected.sh: no change against $base"
  exit 0
fi

state="$(php tools/test/tia-state.php 2>&1 || echo "error")"
case "$state" in
  none*)
    echo "affected.sh: no map of the tests yet (${state#none }): this run records it, every test runs once with PCOV (about 5 minutes)"
    ;;
  unrecorded*)
    echo "affected.sh: the map has no record for this ${state#unrecorded }: Pest would see only the files that are not committed. The map is recorded again: every test runs once with PCOV (about 5 minutes)"
    fresh=(--fresh)
    ;;
  unreachable*)
    echo "affected.sh: the map is for an old history (${state#unreachable }): Pest records it again, every test runs once with PCOV (about 5 minutes)"
    ;;
  ok*)
    echo "affected.sh: the tests that the change touches, from the map (${state#ok })"
    ;;
  *)
    echo "affected.sh: the state of the map cannot be read (${state}): the map is recorded again, every test runs once with PCOV (about 5 minutes)"
    fresh=(--fresh)
    ;;
esac
TEST_COVERAGE=1 bash tools/test/run.sh --tia --filtered "${fresh[@]}"
