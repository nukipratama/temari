#!/bin/sh
#   ./vendor/bin/sail composer gate          # fast pre-push gate
#   ./vendor/bin/sail composer check:full    # everything CI runs
#
# POSIX sh, not bash: the dev image is Alpine and ships no bash.
set -eu

cd "$(dirname "$0")/.."

MODE=fast
case "${1:-}" in
  --full) MODE=full ;;
  "") ;;
  *) echo "Usage: $0 [--full]" >&2; exit 1 ;;
esac

GATE_STARTED_AT=$(date +%s)
GATE_LOG=storage/logs/gate.log
STEP_DIR=storage/logs/gate-steps
: > "$GATE_LOG"
rm -rf "$STEP_DIR"
mkdir -p "$STEP_DIR"
STEP_IDS=""
STEP_COUNT=0
GATE_FAILED=""
FAILED_IDS=""

trap 'trap - INT TERM; kill 0' INT TERM

# Every checkout's app container mounts the same composer-cache volume, so locks
# here queue gates across all worktrees: a fast gate takes one permit, a full
# gate takes them all.
GATE_PERMITS=2
GATE_QUEUE_WAIT=300
GATE_QUEUE_DIR=/var/cache/composer/temari-gate-queue
VITEST_CHANGED_MAX_FILES=40
HELD_PERMITS=""

held_count() {
  # shellcheck disable=SC2086
  set -- $HELD_PERMITS
  echo $#
}

gate_holder() {
  checkout=main
  [ ! -f .claude-worktree-slot ] || checkout="slot $(cat .claude-worktree-slot)"
  echo "$checkout, branch $(git branch --show-current 2>/dev/null), since $(date +%H:%M:%S)"
}

try_permit() {
  fd=$((7 + $1))
  eval "exec $fd>>\"\$GATE_QUEUE_DIR/permit-$1.lock\""
  if flock -n "$fd"; then
    gate_holder > "$GATE_QUEUE_DIR/permit-$1.holder"
    HELD_PERMITS="$HELD_PERMITS $1"
    return 0
  fi
  eval "exec $fd>&-"
  return 1
}

holders_of() {
  for permit in "$@"; do
    echo "      $(cat "$GATE_QUEUE_DIR/permit-$permit.holder" 2>/dev/null)"
  done
}

acquire_gate_permits() {
  mkdir -p "$GATE_QUEUE_DIR"
  wanted=1
  [ "$MODE" = fast ] || wanted=$GATE_PERMITS
  queued_at=$(date +%s)
  announced=""
  while :; do
    busy=""
    # A full gate takes permits in order, so two full gates never each hold one.
    for permit in $(seq 1 "$GATE_PERMITS"); do
      case " $HELD_PERMITS " in *" $permit "*) continue ;; esac
      [ "$(held_count)" -lt "$wanted" ] || break
      try_permit "$permit" && continue
      busy="$busy $permit"
      [ "$MODE" = fast ] || break
    done
    waited=$(($(date +%s) - queued_at))
    if [ "$(held_count)" -ge "$wanted" ]; then
      [ -z "$announced" ] || echo "    got a gate permit after ${waited}s"
      return 0
    fi
    if [ "$waited" -ge "$GATE_QUEUE_WAIT" ]; then
      echo "    gate permits held by:"
      holders_of $busy
      echo "GATE: BUSY after ${waited}s"
      echo "GATE: BUSY after ${waited}s" >&2
      exit 1
    fi
    if [ -z "$announced" ]; then
      echo "    waiting for a gate permit, held by:"
      holders_of $busy
      announced=1
    fi
    sleep 2
  done
}

# Each step runs in the background into its own log; report waits for all of
# them and prints one line per step, and finish prints only the failing steps'
# tails, so the gate's own output is short enough to read unpiped.
step() {
  STEP_COUNT=$((STEP_COUNT + 1))
  id=$(printf '%02d' "$STEP_COUNT")
  STEP_IDS="$STEP_IDS $id"
  printf '%s\n' "$1" > "$STEP_DIR/$id.name"
  shift
  (
    started=$(date +%s)
    step_status=0
    "$@" > "$STEP_DIR/$id.log" 2>&1 || step_status=$?
    echo "$step_status $(($(date +%s) - started))" > "$STEP_DIR/$id.result"
  ) &
}

report() {
  wait
  for id in $STEP_IDS; do
    name=$(cat "$STEP_DIR/$id.name")
    read -r step_status seconds < "$STEP_DIR/$id.result"
    { echo ">>> $name"; cat "$STEP_DIR/$id.log"; } >> "$GATE_LOG"
    if [ "$step_status" -eq 0 ]; then
      echo "    $name ok (${seconds}s)"
    else
      echo "    $name FAIL (${seconds}s)"
      GATE_FAILED="${GATE_FAILED:+$GATE_FAILED, }$name"
      FAILED_IDS="$FAILED_IDS $id"
    fi
  done
  STEP_IDS=""
}

finish() {
  elapsed=$(($(date +%s) - GATE_STARTED_AT))
  if [ -z "$GATE_FAILED" ]; then
    echo "GATE: PASS (${elapsed}s, mode=$MODE)"
    exit 0
  fi
  for id in $FAILED_IDS; do
    echo ">>> $(cat "$STEP_DIR/$id.name")"
    tail -n 40 "$STEP_DIR/$id.log"
  done
  echo "    full output: $GATE_LOG"
  echo "GATE: FAIL at $GATE_FAILED (${elapsed}s)"
  echo "GATE: FAIL at $GATE_FAILED (${elapsed}s)" >&2
  exit 1
}

dependencies_current() {
  npm ls --depth=0 >/dev/null 2>&1 \
    || { echo "node_modules does not satisfy package.json; run ./vendor/bin/sail npm ci"; return 1; }
  composer install --dry-run --no-interaction --no-scripts 2>&1 | grep -q 'Nothing to install' \
    || { echo "vendor/ is out of date with composer.lock; run ./vendor/bin/sail composer install"; return 1; }
}

# The page-props snapshot is checked by two tests no basename pairs with a
# controller, so a props change selects them explicitly; a page edit selects
# the Vitest one, which type-checks every page's Props.
props_changed() {
  changed_paths "$1" | grep -qE '^(app/Http/Controllers/|app/Http/Resources/|app/Http/Middleware/HandleInertiaRequests\.php$|database/seeders/Demo/|resources/js/types/|tests/fixtures/inertia-)'
}

# A change to a widely imported module selects most of the suite, which is CI's
# job; the gate runs Vitest only for a narrow selection.
vitest_changed() {
  base=$(sh scripts/vitest-changed-base.sh) || return 1
  props_exclude=""
  if props_changed "$base" || changed_paths "$base" | grep -q '^resources/js/pages/'; then
    npx vitest run resources/js/types/inertia.test.ts --maxWorkers=1 || return 1
    props_exclude="--exclude=resources/js/types/inertia.test.ts --passWithNoTests"
  fi
  files=$(npx vitest list "--changed=$base" --filesOnly 2>&1) || { echo "$files"; return 1; }
  count=$(printf '%s\n' "$files" | grep -c '\.test\.tsx\?$' || true)
  if [ "$count" -eq 0 ]; then
    echo "    no changed Vitest files"
    return 0
  fi
  if [ "$count" -gt "$VITEST_CHANGED_MAX_FILES" ]; then
    echo "    ${count} Vitest files selected, over ${VITEST_CHANGED_MAX_FILES}; too broad for the gate, CI runs them"
    return 0
  fi
  # shellcheck disable=SC2086
  npx vitest run "--changed=$base" --maxWorkers=3 $props_exclude
}

# rector.php's own paths are app/ and tests/, so a changed file outside them is
# not ours to check; deleted files are excluded by --diff-filter=ACMR.
changed_paths() {
  git diff --name-only --diff-filter=ACMR "$1...HEAD"
  git diff --name-only --diff-filter=ACMR --cached
  git diff --name-only --diff-filter=ACMR
  git ls-files --others --exclude-standard
}

rector_changed() {
  base=$(sh scripts/vitest-changed-base.sh) || return 1
  files=$(changed_paths "$base" | grep -E '^(app|tests)/.+\.php$' | sort -u)
  if [ -z "$files" ]; then
    echo "    no changed PHP files under app/ or tests/"
    return 0
  fi
  echo "$files" | xargs vendor/bin/rector process --dry-run --no-progress-bar
}

# The full suite is CI's; locally Pest runs only the tests paired with changed
# files, so the gate stays seconds long however many worktrees run it.
pest_changed() {
  base=$(sh scripts/vitest-changed-base.sh) || return 1
  tests=$(changed_paths "$base" | sh scripts/changed-tests.sh)
  if props_changed "$base"; then
    tests=$(printf '%s\ntests/Unit/Console/Commands/DemoSeedCommandTest.php\n' "$tests" | sed '/^$/d' | sort -u)
  fi
  if [ -z "$tests" ]; then
    echo "    no changed classes or tests; CI runs the full suite"
    return 0
  fi
  echo "$tests" | sed 's/^/    /'
  echo "$tests" | xargs vendor/bin/pest
}

migration_safety() {
  base=$(sh scripts/vitest-changed-base.sh) || return 1
  php scripts/check-migration-safety.php --base "$base"
}

build_and_check_chunks() {
  npm run build && npm run check:chunks
}

acquire_gate_permits

step "config:clear" php artisan config:clear --ansi
step "dependencies" dependencies_current
report
[ -z "$GATE_FAILED" ] || finish

step "typescript:enums --check" php artisan typescript:enums --check
step "doc citations" php scripts/check-doc-citations.php
step "see references" php scripts/check-see-references.php
step "palette" npm run check:palette
step "pest structure" vendor/bin/pest --group=structure --parallel --processes=3
step "vitest structure" npx vitest run resources/js/test/structure.test.ts
step "typecheck" npm run typecheck -- --incremental --tsBuildInfoFile node_modules/.cache/tsbuildinfo

# Full mode's whole-tree Rector, Vitest and Pest runs replace the changed-file
# steps instead of racing them on the same caches and test databases.
if [ "$MODE" = fast ]; then
  step "rector changed" rector_changed
  step "vitest changed" vitest_changed
  step "pest changed" pest_changed
else
  step "pint" vendor/bin/pint --test
  step "format:check" npm run format:check
  step "lint" npm run lint
  step "phpstan" vendor/bin/phpstan analyse --memory-limit=1G
  step "rector" vendor/bin/rector --dry-run
  step "migration safety" migration_safety
  step "build + check:chunks" build_and_check_chunks
fi
report

# The whole Pest and Vitest suites each saturate the CPU and time out when run
# together, so they take turns.
if [ "$MODE" = full ]; then
  step "pest" vendor/bin/pest --parallel
  report
  step "vitest coverage" npm run test:coverage
  report
fi

finish
