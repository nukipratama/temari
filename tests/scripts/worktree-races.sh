#!/usr/bin/env bash
set -Eeuo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)"
real_perl="$(command -v perl || true)"
real_flock="$(command -v flock || true)"
backend="${1:-perl}"
case "$backend" in
  perl)
    [ -n "$real_perl" ] || {
      echo 'FAIL: Perl backend test needs perl in PATH' >&2
      exit 1
    }
    force_perl_flock=true
    ;;
  flock)
    [ -n "$real_flock" ] || {
      echo 'SKIP: flock backend is not available' >&2
      exit 0
    }
    force_perl_flock=false
    ;;
  *)
    echo "FAIL: unknown lock backend ${backend}" >&2
    exit 1
    ;;
esac
test_root="$(mktemp -d "${TMPDIR:-/tmp}/temari-worktree-races.XXXXXX")"
test_root="$(cd "$test_root" && pwd -P)"
running_pids=(none)
cleanup() {
  [ -z "${FAKE_RELEASE_CLEAN:-}" ] || touch "$FAKE_RELEASE_CLEAN"
  [ -z "${FAKE_RELEASE_REMOVE:-}" ] || touch "$FAKE_RELEASE_REMOVE"
  for pid in "${running_pids[@]}"; do
    [ "$pid" != none ] || continue
    wait "$pid" 2>/dev/null || true
  done
  rm -rf "$test_root"
}
trap cleanup EXIT

wait_for_file() {
  local path="$1"
  local deadline=$((SECONDS + 10))

  while [ ! -e "$path" ]; do
    [ "$SECONDS" -lt "$deadline" ] || {
      echo "timed out waiting for ${path}" >&2
      return 1
    }
    sleep 0.01
  done
}

wait_for_lines() {
  local path="$1"
  local expected="$2"
  local deadline=$((SECONDS + 10))

  while [ "$(wc -l < "$path" 2>/dev/null || echo 0)" -lt "$expected" ]; do
    [ "$SECONDS" -lt "$deadline" ] || {
      echo "timed out waiting for ${expected} lock attempts in ${path}" >&2
      return 1
    }
    sleep 0.01
  done
}

fail() {
  echo "FAIL: $*" >&2
  exit 1
}

assert_eq() {
  local expected="$1"
  local actual="$2"
  local message="$3"

  [ "$expected" = "$actual" ] || fail "$message (expected '$expected', got '$actual')"
}

init_case() {
  local case_dir="$1"
  export FAKE_MAIN="${case_dir}/main"
  export FAKE_COMMON="${FAKE_MAIN}/.git"
  export FAKE_BIN="${case_dir}/bin"
  export FAKE_LOCK_ATTEMPTS="${case_dir}/lock-attempts"
  export FAKE_CLEAN_LOG="${case_dir}/clean-log"
  export FAKE_CLEAN_STARTED="${case_dir}/clean-started"
  export FAKE_RELEASE_CLEAN="${case_dir}/release-clean"
  export FAKE_WORKTREE_ADD_DONE="${case_dir}/worktree-add-done"
  export FAKE_REMOVE_AFTER_REMOVE="${case_dir}/remove-after-git"
  export FAKE_RELEASE_REMOVE="${case_dir}/release-remove"
  export FAKE_INSTALL_LOG="${case_dir}/install-log"
  export FAKE_SHARED_STOP_LOG="${case_dir}/shared-stop-log"
  export FAKE_SHARED_UP_LOG="${case_dir}/shared-up-log"
  export FAKE_REAL_PERL="$real_perl"
  export FAKE_REAL_FLOCK="$real_flock"
  export TEMARI_FORCE_PERL_FLOCK="$force_perl_flock"
  export PATH="${FAKE_BIN}:${PATH}"

  mkdir -p "${FAKE_MAIN}/scripts" "${FAKE_COMMON}/worktrees" "${FAKE_BIN}" \
    "${FAKE_MAIN}/docker/mysql/init" "${FAKE_MAIN}/storage/logs"
  cp "${repo_root}/scripts/worktree" "${FAKE_MAIN}/scripts/worktree"
  chmod +x "${FAKE_MAIN}/scripts/worktree"
  touch "${FAKE_MAIN}/.env.example" "${FAKE_MAIN}/.env.testing.example" \
    "${FAKE_MAIN}/compose.shared-services.yml" \
    "${FAKE_MAIN}/docker/mysql/init/01-databases.sh"
  printf 'composer lock\n' > "${FAKE_MAIN}/composer.lock"
  printf 'npm lock\n' > "${FAKE_MAIN}/package-lock.json"
  : > "$FAKE_LOCK_ATTEMPTS"
  : > "$FAKE_CLEAN_LOG"
  : > "$FAKE_INSTALL_LOG"
  : > "$FAKE_SHARED_STOP_LOG"
  : > "$FAKE_SHARED_UP_LOG"

  cat > "${FAKE_BIN}/git" <<'EOF'
#!/usr/bin/env bash
set -Eeuo pipefail

location="$PWD"
if [ "${1:-}" = -C ]; then
  location="$2"
  shift 2
fi

case "${1:-}" in
  rev-parse)
    shift
    case "${1:-}" in
      --path-format=absolute)
        shift
        case "${1:-}" in
          --git-dir)
            if [ "$location" = "$FAKE_MAIN" ]; then
              printf '%s\n' "$FAKE_COMMON"
            else
              printf '%s/worktrees/%s\n' "$FAKE_COMMON" "$(basename "$location")"
            fi
            ;;
          --git-common-dir)
            printf '%s\n' "$FAKE_COMMON"
            ;;
          *) exit 2 ;;
        esac
        ;;
      --git-dir)
        [ -f "${location}/.active" ] || exit 1
        printf '%s/worktrees/%s\n' "$FAKE_COMMON" "$(basename "$location")"
        ;;
      --verify)
        printf '%s\n' fake-commit
        ;;
      HEAD)
        cat "${location}/.fake-head"
        ;;
      *) exit 2 ;;
    esac
    ;;
  worktree)
    case "${2:-}" in
      prune) ;;
      add)
        target="$3"
        branch="$5"
        mkdir -p "${target}/storage/logs" "${target}/docker/mysql/init"
        cp "$FAKE_MAIN/.env.example" "$FAKE_MAIN/.env.testing.example" \
          "$FAKE_MAIN/composer.lock" "$FAKE_MAIN/package-lock.json" "$target/"
        cp "$FAKE_MAIN/docker/mysql/init/01-databases.sh" "$target/docker/mysql/init/"
        printf 'gitdir: %s/worktrees/%s\n' "$FAKE_COMMON" "$(basename "$target")" > "${target}/.git"
        touch "${target}/.active"
        printf '%s\n' "$branch" > "${target}/.fake-branch"
        touch "$FAKE_WORKTREE_ADD_DONE"
        ;;
      remove)
        target="$3"
        rm -rf "$target"
        if [ "${FAKE_HOLD_REMOVE_AFTER_REMOVE:-false}" = true ] &&
          [ "$target" = "${FAKE_REMOVE_TARGET:-}" ]; then
          touch "$FAKE_REMOVE_AFTER_REMOVE"
          while [ ! -e "$FAKE_RELEASE_REMOVE" ]; do sleep 0.01; done
        fi
        ;;
      *) exit 2 ;;
    esac
    ;;
  show-ref)
    [ "${FAKE_EXISTING_BRANCH:-}" = "${4#refs/heads/}" ]
    ;;
  branch)
    ;;
  status)
    if [ "$location" = "${FAKE_UNCOMMITTED_PATH:-}" ]; then
      printf ' M tracked-file\n'
    fi
    ;;
  rev-list)
    printf '%s\n' "${FAKE_UNPUSHED_COUNT:-0}"
    ;;
  symbolic-ref)
    cat "${location}/.fake-branch"
    ;;
  *) exit 2 ;;
esac
EOF
  chmod +x "${FAKE_BIN}/git"

  cat > "${FAKE_BIN}/gh" <<'EOF'
#!/usr/bin/env bash
set -Eeuo pipefail
[ "${FAKE_GH_FAIL:-}" != true ] || exit 1
branch=""
while [ "$#" -gt 0 ]; do
  [ "$1" != --head ] || branch="$2"
  shift
done
[ -f "${FAKE_MERGED_HEADS:-/nonexistent}" ] || exit 0
awk -v b="$branch" '$1 == b { print $2 }' "$FAKE_MERGED_HEADS"
EOF
  chmod +x "${FAKE_BIN}/gh"

  cat > "${FAKE_BIN}/lsof" <<'EOF'
#!/usr/bin/env bash
printf 'p1\nn/\n'
[ ! -f "${FAKE_LIVE_CWDS:-/nonexistent}" ] || sed 's/^/n/' "$FAKE_LIVE_CWDS"
EOF
  chmod +x "${FAKE_BIN}/lsof"

  cat > "${FAKE_BIN}/perl" <<'EOF'
#!/usr/bin/env bash
set -Eeuo pipefail
printf 'lock\n' >> "$FAKE_LOCK_ATTEMPTS"
exec "$FAKE_REAL_PERL" "$@"
EOF
  chmod +x "${FAKE_BIN}/perl"

  cat > "${FAKE_BIN}/flock" <<'EOF'
#!/usr/bin/env bash
set -Eeuo pipefail
printf 'lock\n' >> "$FAKE_LOCK_ATTEMPTS"
exec "$FAKE_REAL_FLOCK" "$@"
EOF
  chmod +x "${FAKE_BIN}/flock"

  cat > "${FAKE_BIN}/jq" <<'EOF'
#!/usr/bin/env bash
set -Eeuo pipefail
cat >/dev/null
printf 'temari\n'
EOF
  chmod +x "${FAKE_BIN}/jq"

  cat > "${FAKE_BIN}/composer" <<'EOF'
#!/usr/bin/env bash
set -Eeuo pipefail
printf 'composer %s\n' "$*" >> "$FAKE_INSTALL_LOG"
mkdir -p vendor
EOF
  chmod +x "${FAKE_BIN}/composer"

  cat > "${FAKE_BIN}/npm" <<'EOF'
#!/usr/bin/env bash
set -Eeuo pipefail
[ "${1:-}" = ci ] || exit 0
printf 'npm %s\n' "$*" >> "$FAKE_INSTALL_LOG"
mkdir -p node_modules
EOF
  chmod +x "${FAKE_BIN}/npm"

  printf '#!/usr/bin/env bash\nexit 0\n' > "${FAKE_BIN}/php"
  chmod +x "${FAKE_BIN}/php"

  command -v sha256sum >/dev/null || {
    printf '#!/usr/bin/env bash\nexec shasum -a 256 "$@"\n' > "${FAKE_BIN}/sha256sum"
    chmod +x "${FAKE_BIN}/sha256sum"
  }

  cat > "${FAKE_BIN}/mysql" <<'EOF'
#!/usr/bin/env bash
set -Eeuo pipefail
cat >/dev/null || true
exit 0
EOF
  chmod +x "${FAKE_BIN}/mysql"

  cat > "${FAKE_BIN}/docker" <<'EOF'
#!/usr/bin/env bash
set -Eeuo pipefail

arguments="$*"
if [[ "$arguments" == *"-p temari-slot"*" down "* ]]; then
  printf '%s\n' "$arguments" >> "$FAKE_CLEAN_LOG"
  if [ "${FAKE_HOLD_CLEAN:-false}" = true ]; then
    touch "$FAKE_CLEAN_STARTED"
    while [ ! -e "$FAKE_RELEASE_CLEAN" ]; do sleep 0.01; done
  fi
  [ "${FAKE_FAIL_CLEAN:-false}" = false ] || exit "$FAKE_FAIL_CLEAN"
  printf 'fake compose down output\n'
  exit 0
fi

case "${1:-}" in
  compose)
    if [[ "$arguments" == *" config --format json"* ]]; then
      printf '{"name":"temari"}\n'
    elif [[ "$arguments" == *" ps --status running -q"* ]]; then
      [ "${FAKE_SHARED_STOPPED:-false}" = true ] || printf 'fake-container\n'
    elif [[ "$arguments" == *" up -d --wait" ]]; then
      printf '%s\n' "$arguments" >> "$FAKE_SHARED_UP_LOG"
    elif [[ "$arguments" == *" stop" ]]; then
      printf '%s\n' "$arguments" >> "$FAKE_SHARED_STOP_LOG"
    elif [[ "$arguments" == *" exec -T app "* ]]; then
      while [ "$1" != app ]; do shift; done
      shift
      "$@"
    elif [[ "$arguments" == *" exec "* ]]; then
      if [[ "$arguments" == *" mysql mysql "* || "$arguments" == *" mysql-test mysql "* ]]; then
        printf '%s\n' "$arguments" | "$FAKE_BIN/mysql"
      else
        cat >/dev/null || true
      fi
    elif [[ "$arguments" == *" down "* ]]; then
      printf 'fake compose down output\n'
    fi
    ;;
  volume)
    if [ "${2:-}" = ls ]; then
      :
    fi
    ;;
  *) exit 2 ;;
esac
EOF
  chmod +x "${FAKE_BIN}/docker"
}

make_worktree() {
  local path="$1"
  mkdir -p "${path}/storage/logs" "${path}/docker/mysql/init"
  cp "$FAKE_MAIN/.env.example" "$FAKE_MAIN/.env.testing.example" \
    "$FAKE_MAIN/composer.lock" "$FAKE_MAIN/package-lock.json" "$path/"
  cp "$FAKE_MAIN/docker/mysql/init/01-databases.sh" "$path/docker/mysql/init/"
  printf 'gitdir: %s/worktrees/%s\n' "$FAKE_COMMON" "$(basename "$path")" > "${path}/.git"
  touch "${path}/.active"
}

make_stale_slot() {
  local slot="$1"
  local owner="$2"
  mkdir -p "${FAKE_COMMON}/temari-worktree-slots/slot-${slot}"
  printf '%s\n' "$owner" > "${FAKE_COMMON}/temari-worktree-slots/slot-${slot}/path"
  printf 'worktree-old\n' > "${FAKE_COMMON}/temari-worktree-slots/slot-${slot}/branch"
}

assert_no_slot_lock_glob_matches() {
  local path
  for path in "${FAKE_COMMON}/temari-worktree-slots"/slot-*.lock*; do
    [ ! -e "$path" ] || fail "persistent lock file matched prune's slot glob: ${path}"
  done
}

case_dir="${test_root}/incomplete-reservations"
init_case "$case_dir"
mkdir -p "${FAKE_COMMON}/temari-worktree-slots/slot-1" \
  "${FAKE_COMMON}/temari-worktree-slots/slot-2"
touch -t 200001010000 "${FAKE_COMMON}/temari-worktree-slots/slot-1"
"${FAKE_MAIN}/scripts/worktree" prune > "${case_dir}/prune.out" 2>&1 || {
  cat "${case_dir}/prune.out" >&2
  fail 'prune failed while reclaiming an incomplete slot'
}
[ ! -e "${FAKE_COMMON}/temari-worktree-slots/slot-1" ] || fail 'old incomplete reservation was not reclaimed'
[ -d "${FAKE_COMMON}/temari-worktree-slots/slot-2" ] || fail 'recent incomplete reservation was reclaimed'
grep -q 'reclaiming incomplete slot 1' "${case_dir}/prune.out" || fail 'prune did not identify the incomplete reservation'
assert_eq 1 "$(wc -l < "$FAKE_CLEAN_LOG" | tr -d ' ')" 'prune did not clean exactly the old incomplete reservation'
echo 'PASS: prune reclaims old incomplete reservations and leaves recent ones alone'

case_dir="${test_root}/two-adopters"
init_case "$case_dir"
make_stale_slot 1 "${case_dir}/removed-worktree"
make_worktree "${case_dir}/first"
make_worktree "${case_dir}/second"
export FAKE_HOLD_CLEAN=true

"${FAKE_MAIN}/scripts/worktree" adopt "${case_dir}/first" > "${case_dir}/first.out" 2>&1 &
first_pid=$!
running_pids=("$first_pid")
wait_for_file "$FAKE_CLEAN_STARTED"
"${FAKE_MAIN}/scripts/worktree" adopt "${case_dir}/second" > "${case_dir}/second.out" 2>&1 &
second_pid=$!
running_pids+=("$second_pid")
wait_for_lines "$FAKE_LOCK_ATTEMPTS" 2
touch "$FAKE_RELEASE_CLEAN"
wait "$first_pid" || { cat "${case_dir}/first.out" >&2; fail 'first adopter failed'; }
running_pids=("$second_pid")
wait "$second_pid" || { cat "${case_dir}/second.out" >&2; fail 'second adopter failed'; }
running_pids=(none)

assert_eq 1 "$(wc -l < "$FAKE_CLEAN_LOG" | tr -d ' ')" 'two adopters cleaned one stale slot more than once'
assert_eq "${case_dir}/first" "$(<"${FAKE_COMMON}/temari-worktree-slots/slot-1/path")" 'first adopter did not retain reclaimed slot 1'
assert_eq "${case_dir}/second" "$(<"${FAKE_COMMON}/temari-worktree-slots/slot-2/path")" 'second adopter did not move to slot 2'
unset FAKE_HOLD_CLEAN
echo 'PASS: two stale adopters serialize cleanup and claim separate slots'

case_dir="${test_root}/prune-create"
init_case "$case_dir"
make_stale_slot 1 "${case_dir}/removed-worktree"
export FAKE_HOLD_CLEAN=true

"${FAKE_MAIN}/scripts/worktree" prune > "${case_dir}/prune.out" 2>&1 &
prune_pid=$!
running_pids=("$prune_pid")
wait_for_file "$FAKE_CLEAN_STARTED"
"${FAKE_MAIN}/scripts/worktree" create creator > "${case_dir}/create.out" 2>&1 &
create_pid=$!
running_pids+=("$create_pid")
wait_for_file "$FAKE_WORKTREE_ADD_DONE"
wait_for_lines "$FAKE_LOCK_ATTEMPTS" 2
touch "$FAKE_RELEASE_CLEAN"
wait "$prune_pid" || { cat "${case_dir}/prune.out" >&2; fail 'prune failed'; }
running_pids=("$create_pid")
wait "$create_pid" || { cat "${case_dir}/create.out" >&2; fail 'create failed'; }
running_pids=(none)
assert_no_slot_lock_glob_matches

assert_eq 1 "$(wc -l < "$FAKE_CLEAN_LOG" | tr -d ' ')" 'prune and create both cleaned the same stale slot'
assert_eq "${FAKE_MAIN}/.claude/worktrees/creator" "$(<"${FAKE_COMMON}/temari-worktree-slots/slot-1/path")" 'create did not claim the slot after prune released it'
[ -f "${FAKE_COMMON}/temari-worktree-slots/lock-slot-1.lock" ] || fail 'persistent slot 1 mutex was not retained'
unset FAKE_HOLD_CLEAN
echo 'PASS: prune and create serialize stale cleanup and ownership transfer'

case_dir="${test_root}/interrupted-cleanup"
init_case "$case_dir"
make_stale_slot 1 "${case_dir}/removed-worktree"
make_worktree "${case_dir}/adopter"
export FAKE_FAIL_CLEAN=130

if "${FAKE_MAIN}/scripts/worktree" adopt "${case_dir}/adopter" > "${case_dir}/adopt.out" 2>&1; then
  cat "${case_dir}/adopt.out" >&2
  fail 'adopt succeeded despite stale-slot cleanup failure'
fi
assert_eq "${case_dir}/removed-worktree" "$(<"${FAKE_COMMON}/temari-worktree-slots/slot-1/path")" 'failed cleanup changed the stale reservation owner'
[ ! -d "${FAKE_COMMON}/temari-worktree-slots/slot-2" ] || fail 'adopt claimed another slot after cleanup failed'

unset FAKE_FAIL_CLEAN
if ! "${FAKE_MAIN}/scripts/worktree" prune > "${case_dir}/retry.out" 2>&1; then
  cat "${case_dir}/retry.out" >&2
  fail 'prune could not retry an interrupted stale-slot cleanup'
fi
assert_no_slot_lock_glob_matches
[ ! -d "${FAKE_COMMON}/temari-worktree-slots/slot-1" ] || fail 'successful retry did not release the stale reservation'

make_worktree "${case_dir}/live-owner"
make_worktree "${case_dir}/next-adopter"
mkdir -p "${FAKE_COMMON}/temari-worktree-slots/slot-1"
printf '%s\n' "${case_dir}/live-owner" > "${FAKE_COMMON}/temari-worktree-slots/slot-1/path"
printf 'worktree-live\n' > "${FAKE_COMMON}/temari-worktree-slots/slot-1/branch"
"${FAKE_MAIN}/scripts/worktree" adopt "${case_dir}/next-adopter" > "${case_dir}/next-adopter.out" 2>&1 || {
  cat "${case_dir}/next-adopter.out" >&2
  fail 'adopter failed while a live owner held slot 1'
}
assert_eq "${case_dir}/live-owner" "$(<"${FAKE_COMMON}/temari-worktree-slots/slot-1/path")" 'retry stole a live slot owner'
assert_eq "${case_dir}/next-adopter" "$(<"${FAKE_COMMON}/temari-worktree-slots/slot-2/path")" 'adopter did not skip the live owner'
assert_eq 2 "$(wc -l < "$FAKE_CLEAN_LOG" | tr -d ' ')" 'live owner caused a new cleanup after retry'
echo 'PASS: interrupted reclaim retries and leaves live owners untouched'

case_dir="${test_root}/slot-capacity"
init_case "$case_dir"
for slot in $(seq 1 3); do
  owner="${case_dir}/owner-${slot}"
  make_worktree "$owner"
  mkdir -p "${FAKE_COMMON}/temari-worktree-slots/slot-${slot}"
  printf '%s\n' "$owner" > "${FAKE_COMMON}/temari-worktree-slots/slot-${slot}/path"
  printf 'worktree-owner-%s\n' "$slot" > "${FAKE_COMMON}/temari-worktree-slots/slot-${slot}/branch"
done

if "${FAKE_MAIN}/scripts/worktree" create creator > "${case_dir}/create.out" 2>&1; then
  cat "${case_dir}/create.out" >&2
  fail 'create succeeded after all documented worktree slots were occupied'
fi
assert_eq 3 "$(wc -l < "$FAKE_LOCK_ATTEMPTS" | tr -d ' ')" 'allocator attempted slots beyond the documented limit'
if ! grep -q 'no free worktree slots; the maximum is 3' "${case_dir}/create.out"; then
  cat "${case_dir}/create.out" >&2
  fail 'allocator did not report that all documented worktree slots were occupied'
fi
echo 'PASS: allocation stops at the documented 3-slot limit'

make_finished_owner() {
  local slot="$1"
  local owner="${FAKE_MAIN}/.claude/worktrees/owner-${slot}"
  make_worktree "$owner"
  cp "$FAKE_MAIN/.env.example" "${owner}/.env"
  printf '%s\n' "$slot" > "${owner}/.claude-worktree-slot"
  printf 'feat-%s\n' "$slot" > "${owner}/.fake-branch"
  printf 'sha-%s\n' "$slot" > "${owner}/.fake-head"
  printf 'feat-%s sha-%s\n' "$slot" "$slot" >> "$FAKE_MERGED_HEADS"
  mkdir -p "${FAKE_COMMON}/temari-worktree-slots/slot-${slot}"
  printf '%s\n' "$owner" > "${FAKE_COMMON}/temari-worktree-slots/slot-${slot}/path"
  printf 'worktree-owner-%s\n' "$slot" > "${FAKE_COMMON}/temari-worktree-slots/slot-${slot}/branch"
  mkdir -p "${FAKE_COMMON}/worktrees/owner-${slot}"
  find "$owner" "${FAKE_COMMON}/worktrees/owner-${slot}" -exec touch -t 202601010000 {} +
}

case_dir="${test_root}/reclaim-merged-slot"
init_case "$case_dir"
export FAKE_MERGED_HEADS="${case_dir}/merged-heads"
export FAKE_LIVE_CWDS="${case_dir}/live-cwds"
: > "$FAKE_MERGED_HEADS"
for slot in 1 2 3; do make_finished_owner "$slot"; done
printf '%s/sub\n' "${FAKE_MAIN}/.claude/worktrees/owner-1" > "$FAKE_LIVE_CWDS"
printf 'sha-2-newer\n' > "${FAKE_MAIN}/.claude/worktrees/owner-2/.fake-head"
find "${FAKE_MAIN}/.claude/worktrees/owner-2" -exec touch -t 202601010000 {} +

if ! "${FAKE_MAIN}/scripts/worktree" create creator > "${case_dir}/create.stdout" 2> "${case_dir}/create.out"; then
  cat "${case_dir}/create.out" >&2
  fail 'create did not reclaim the merged, idle slot'
fi
assert_eq "${FAKE_MAIN}/.claude/worktrees/creator" "$(<"${case_dir}/create.stdout")" 'create printed more than the new worktree path on stdout'
grep -q "reclaiming slot 3 from ${FAKE_MAIN}/.claude/worktrees/owner-3" "${case_dir}/create.out" ||
  { cat "${case_dir}/create.out" >&2; fail 'create did not say which slot it reclaimed'; }
[ ! -e "${FAKE_MAIN}/.claude/worktrees/owner-3" ] || fail 'reclaim left the finished worktree on disk'
[ -d "${FAKE_MAIN}/.claude/worktrees/owner-1" ] || fail 'reclaim removed a worktree a process was still using'
[ -d "${FAKE_MAIN}/.claude/worktrees/owner-2" ] || fail 'reclaim removed a worktree with commits past its merged PR'
assert_eq "${FAKE_MAIN}/.claude/worktrees/creator" "$(<"${FAKE_COMMON}/temari-worktree-slots/slot-3/path")" 'the reclaimed slot did not go to the new worktree'
echo 'PASS: create reclaims only a merged, clean, idle and unused slot'
unset FAKE_LIVE_CWDS

case_dir="${test_root}/stop-idle-shared-services"
init_case "$case_dir"
export FAKE_MERGED_HEADS="${case_dir}/merged-heads"
: > "$FAKE_MERGED_HEADS"
for slot in 1 2; do make_finished_owner "$slot"; done

FAKE_SHARED_STOPPED=true "${FAKE_MAIN}/scripts/worktree" remove --force "${FAKE_MAIN}/.claude/worktrees/owner-1" > "${case_dir}/remove-1.out" 2>&1 ||
  { cat "${case_dir}/remove-1.out" >&2; fail 'removing a slot while the shared services were stopped failed'; }
assert_eq 1 "$(wc -l < "$FAKE_SHARED_UP_LOG" | tr -d ' ')" 'slot cleanup did not start the stopped shared services'
assert_eq 0 "$(wc -l < "$FAKE_SHARED_STOP_LOG" | tr -d ' ')" 'remove stopped the shared services while another slot was reserved'

"${FAKE_MAIN}/scripts/worktree" remove --force "${FAKE_MAIN}/.claude/worktrees/owner-2" > "${case_dir}/remove-2.out" 2>&1 ||
  { cat "${case_dir}/remove-2.out" >&2; fail 'removing the last slot failed'; }
assert_eq 1 "$(wc -l < "$FAKE_SHARED_UP_LOG" | tr -d ' ')" 'slot cleanup re-ran up on shared services that were already running'
assert_eq 1 "$(wc -l < "$FAKE_SHARED_STOP_LOG" | tr -d ' ')" 'removing the last slot did not stop the shared services'
grep -q -- "--project-directory ${FAKE_MAIN} --progress quiet stop" "$FAKE_SHARED_STOP_LOG" ||
  { cat "$FAKE_SHARED_STOP_LOG" >&2; fail 'the shared services were stopped without pinning the main checkout as project directory'; }
grep -q 'no slots remain; stopped the shared MySQL/Redis services' "${case_dir}/remove-2.out" ||
  { cat "${case_dir}/remove-2.out" >&2; fail 'remove did not say it stopped the shared services'; }

FAKE_SHARED_STOPPED=true "${FAKE_MAIN}/scripts/worktree" prune > "${case_dir}/prune.out" 2>&1 ||
  { cat "${case_dir}/prune.out" >&2; fail 'prune failed with no slots reserved'; }
assert_eq 1 "$(wc -l < "$FAKE_SHARED_STOP_LOG" | tr -d ' ')" 'prune stopped shared services that were already stopped'
echo 'PASS: slot cleanup starts the shared services, and they stop only when the last slot is released'
unset FAKE_MERGED_HEADS

case_dir="${test_root}/reclaim-refusals"
init_case "$case_dir"
export FAKE_MERGED_HEADS="${case_dir}/merged-heads"
: > "$FAKE_MERGED_HEADS"
for slot in 1 2 3; do make_finished_owner "$slot"; done
touch "${FAKE_MAIN}/.claude/worktrees/owner-1/recent-edit"
export FAKE_UNCOMMITTED_PATH="${FAKE_MAIN}/.claude/worktrees/owner-2"
grep -v '^feat-3 ' "$FAKE_MERGED_HEADS" > "${FAKE_MERGED_HEADS}.next" && mv "${FAKE_MERGED_HEADS}.next" "$FAKE_MERGED_HEADS"

if "${FAKE_MAIN}/scripts/worktree" create creator > "${case_dir}/create.out" 2>&1; then
  fail 'create reclaimed a slot that was recently active, uncommitted or unmerged'
fi
grep -q 'no free worktree slots; the maximum is 3' "${case_dir}/create.out" ||
  { cat "${case_dir}/create.out" >&2; fail 'create did not report the full slots'; }
for holder in \
  "slot 1: ${FAKE_MAIN}/.claude/worktrees/owner-1 (feat-1): changed in the last 30 minutes" \
  "slot 2: ${FAKE_MAIN}/.claude/worktrees/owner-2 (feat-2): has uncommitted changes" \
  "slot 3: ${FAKE_MAIN}/.claude/worktrees/owner-3 (feat-3): HEAD is not a merged PR's head"; do
  grep -qF "$holder" "${case_dir}/create.out" ||
    { cat "${case_dir}/create.out" >&2; fail "full-slot error did not list: ${holder}"; }
done
for slot in 1 2 3; do
  [ -d "${FAKE_MAIN}/.claude/worktrees/owner-${slot}" ] || fail "reclaim removed owner-${slot}"
done
unset FAKE_UNCOMMITTED_PATH

printf 'feat-3 sha-3\n' >> "$FAKE_MERGED_HEADS"
export FAKE_GH_FAIL=true
if "${FAKE_MAIN}/scripts/worktree" create creator2 > "${case_dir}/gh-fail.out" 2>&1; then
  fail 'create reclaimed a slot while gh could not confirm the merge'
fi
[ -d "${FAKE_MAIN}/.claude/worktrees/owner-3" ] || fail 'reclaim removed a worktree without a confirmed merge'
grep -qF "slot 3: ${FAKE_MAIN}/.claude/worktrees/owner-3 (feat-3): merge status unknown (gh failed)" "${case_dir}/gh-fail.out" ||
  { cat "${case_dir}/gh-fail.out" >&2; fail 'full-slot error did not say gh could not confirm the merge'; }
unset FAKE_GH_FAIL FAKE_MERGED_HEADS
echo 'PASS: reclaim refuses recent activity, uncommitted work, an unmerged branch and an unreachable gh, and names each holder'

case_dir="${test_root}/reclaim-git-dir-activity"
init_case "$case_dir"
export FAKE_MERGED_HEADS="${case_dir}/merged-heads"
: > "$FAKE_MERGED_HEADS"
for slot in 1 2 3; do make_finished_owner "$slot"; done
mkdir -p "${FAKE_COMMON}/worktrees/owner-1/logs"
touch "${FAKE_COMMON}/worktrees/owner-1/logs/HEAD"
touch -t 202601010000 "${FAKE_COMMON}/worktrees/owner-1/logs"
touch "${FAKE_COMMON}/worktrees/owner-2/HEAD"
touch "${FAKE_COMMON}/worktrees/owner-3/index"

if ! "${FAKE_MAIN}/scripts/worktree" create creator > "${case_dir}/create.stdout" 2> "${case_dir}/create.out"; then
  cat "${case_dir}/create.out" >&2
  fail 'create treated a git status index refresh as activity'
fi
grep -q "reclaiming slot 3 from ${FAKE_MAIN}/.claude/worktrees/owner-3" "${case_dir}/create.out" ||
  { cat "${case_dir}/create.out" >&2; fail 'create did not reclaim the slot whose git dir only had an index refresh'; }
[ -d "${FAKE_MAIN}/.claude/worktrees/owner-1" ] || fail 'reclaim removed a worktree with a recent commit'
[ -d "${FAKE_MAIN}/.claude/worktrees/owner-2" ] || fail 'reclaim removed a worktree with a recent checkout'
unset FAKE_MERGED_HEADS
echo 'PASS: reclaim ignores git status index refreshes but keeps worktrees with recent commits or checkouts'

case_dir="${test_root}/remove-prune-create"
init_case "$case_dir"
remover="${FAKE_MAIN}/.claude/worktrees/remover"
make_worktree "$remover"
printf '1\n' > "${remover}/.claude-worktree-slot"
mkdir -p "${FAKE_COMMON}/temari-worktree-slots/slot-1"
printf '%s\n' "$remover" > "${FAKE_COMMON}/temari-worktree-slots/slot-1/path"
printf 'worktree-remover\n' > "${FAKE_COMMON}/temari-worktree-slots/slot-1/branch"
export FAKE_EXISTING_BRANCH=worktree-remover
export FAKE_UNCOMMITTED_PATH="$remover"

if "${FAKE_MAIN}/scripts/worktree" remove "$remover" > "${case_dir}/uncommitted.out" 2>&1; then
  fail 'remove accepted uncommitted work'
fi
assert_eq "$remover" "$(<"${FAKE_COMMON}/temari-worktree-slots/slot-1/path")" 'uncommitted refusal changed the slot owner'
[ -d "$remover" ] || fail 'uncommitted refusal removed the worktree'

unset FAKE_UNCOMMITTED_PATH
export FAKE_UNPUSHED_COUNT=1
if "${FAKE_MAIN}/scripts/worktree" remove "$remover" > "${case_dir}/unpushed.out" 2>&1; then
  fail 'remove accepted unpushed commits'
fi
assert_eq "$remover" "$(<"${FAKE_COMMON}/temari-worktree-slots/slot-1/path")" 'unpushed refusal changed the slot owner'
[ -d "$remover" ] || fail 'unpushed refusal removed the worktree'

export FAKE_UNPUSHED_COUNT=0
export FAKE_HOLD_REMOVE_AFTER_REMOVE=true
export FAKE_REMOVE_TARGET="$remover"
"${FAKE_MAIN}/scripts/worktree" remove "$remover" > "${case_dir}/remove.out" 2>&1 &
remove_pid=$!
running_pids=("$remove_pid")
wait_for_file "$FAKE_REMOVE_AFTER_REMOVE"
"${FAKE_MAIN}/scripts/worktree" create creator > "${case_dir}/create.out" 2>&1 &
create_pid=$!
running_pids+=("$create_pid")
wait_for_file "$FAKE_WORKTREE_ADD_DONE"
wait_for_lines "$FAKE_LOCK_ATTEMPTS" 2
touch "$FAKE_RELEASE_REMOVE"
wait "$remove_pid" || { cat "${case_dir}/remove.out" >&2; fail 'remove failed'; }
running_pids=("$create_pid")
wait "$create_pid" || { cat "${case_dir}/create.out" >&2; fail 'create failed after remove'; }
running_pids=(none)

[ ! -e "$remover" ] || fail 'remove left the old worktree on disk'
assert_eq "${FAKE_MAIN}/.claude/worktrees/creator" "$(<"${FAKE_COMMON}/temari-worktree-slots/slot-1/path")" 'remove erased the new owner reservation'
assert_eq 0 "$(wc -l < "$FAKE_CLEAN_LOG" | tr -d ' ')" 'create redundantly reclaimed the slot while remove held it'
echo 'PASS: remove holds the slot through Git removal and preserves safety refusals'

case_dir="${test_root}/missing-slot-file"
init_case "$case_dir"
export FAKE_MERGED_HEADS="${case_dir}/merged-heads"
export FAKE_LIVE_CWDS="${case_dir}/live-cwds"
: > "$FAKE_MERGED_HEADS"
for slot in 1 2 3; do
  make_finished_owner "$slot"
  rm "${FAKE_MAIN}/.claude/worktrees/owner-${slot}/.claude-worktree-slot"
  touch -t 202601010000 "${FAKE_MAIN}/.claude/worktrees/owner-${slot}"
done
printf '%s\n' "${FAKE_MAIN}/.claude/worktrees/owner-1" > "$FAKE_LIVE_CWDS"
touch "${FAKE_MAIN}/.claude/worktrees/owner-2/recent-edit"

if ! "${FAKE_MAIN}/scripts/worktree" create creator > "${case_dir}/create.stdout" 2> "${case_dir}/create.out"; then
  cat "${case_dir}/create.out" >&2
  fail 'create did not reclaim a merged, idle slot whose worktree lost its slot file'
fi
grep -q "reclaiming slot 3 from ${FAKE_MAIN}/.claude/worktrees/owner-3" "${case_dir}/create.out" ||
  { cat "${case_dir}/create.out" >&2; fail 'create did not reclaim slot 3'; }
[ ! -e "${FAKE_MAIN}/.claude/worktrees/owner-3" ] || fail 'reclaim left the worktree without a slot file on disk'
[ -d "${FAKE_MAIN}/.claude/worktrees/owner-1" ] || fail 'reclaim removed a worktree without a slot file that a process was using'
[ -d "${FAKE_MAIN}/.claude/worktrees/owner-2" ] || fail 'reclaim removed a recently active worktree without a slot file'
assert_eq "${FAKE_MAIN}/.claude/worktrees/creator" "$(<"${FAKE_COMMON}/temari-worktree-slots/slot-3/path")" 'the reclaimed slot did not go to the new worktree'
unset FAKE_LIVE_CWDS

orphan="${FAKE_MAIN}/.claude/worktrees/owner-1"
export FAKE_UNCOMMITTED_PATH="$orphan"
if "${FAKE_MAIN}/scripts/worktree" remove "$orphan" > "${case_dir}/uncommitted.out" 2>&1; then
  fail 'remove accepted uncommitted work in a worktree without a slot file'
fi
grep -q 'has uncommitted changes' "${case_dir}/uncommitted.out" ||
  { cat "${case_dir}/uncommitted.out" >&2; fail 'remove did not refuse for uncommitted changes'; }
unset FAKE_UNCOMMITTED_PATH

export FAKE_EXISTING_BRANCH=worktree-owner-1
export FAKE_UNPUSHED_COUNT=1
if "${FAKE_MAIN}/scripts/worktree" remove "$orphan" > "${case_dir}/unpushed.out" 2>&1; then
  fail 'remove accepted unpushed commits in a worktree without a slot file'
fi
grep -q 'commit(s) on no remote or other branch' "${case_dir}/unpushed.out" ||
  { cat "${case_dir}/unpushed.out" >&2; fail 'remove did not refuse for unpushed commits'; }
assert_eq "$orphan" "$(<"${FAKE_COMMON}/temari-worktree-slots/slot-1/path")" 'a refused remove changed the slot owner'
[ -d "$orphan" ] || fail 'a refused remove deleted the worktree'

export FAKE_UNPUSHED_COUNT=0
"${FAKE_MAIN}/scripts/worktree" remove "$orphan" > "${case_dir}/remove.out" 2>&1 ||
  { cat "${case_dir}/remove.out" >&2; fail 'remove failed on a worktree whose slot lock names it but whose slot file is missing'; }
[ ! -e "$orphan" ] || fail 'remove left the worktree without a slot file on disk'
[ ! -d "${FAKE_COMMON}/temari-worktree-slots/slot-1" ] || fail 'remove did not release the slot its lock assigned'
unset FAKE_EXISTING_BRANCH FAKE_UNPUSHED_COUNT FAKE_MERGED_HEADS

stray="${FAKE_MAIN}/.claude/worktrees/stray"
make_worktree "$stray"
if "${FAKE_MAIN}/scripts/worktree" remove --force "$stray" > "${case_dir}/stray.out" 2>&1; then
  fail 'remove accepted a worktree that neither a slot file nor a slot lock names'
fi
grep -q 'has no Temari slot metadata' "${case_dir}/stray.out" ||
  { cat "${case_dir}/stray.out" >&2; fail 'remove did not explain that the worktree has no slot'; }
[ -d "$stray" ] || fail 'remove deleted a worktree without any slot'
echo 'PASS: remove and reclaim resolve a missing slot file from the slot lock and keep every safety refusal'

case_dir="${test_root}/adopt-missing-slot-file"
init_case "$case_dir"
readopter="${case_dir}/readopter"
make_worktree "$readopter"
mkdir -p "${FAKE_COMMON}/temari-worktree-slots/slot-2"
printf '%s\n' "$readopter" > "${FAKE_COMMON}/temari-worktree-slots/slot-2/path"
printf 'worktree-readopter\n' > "${FAKE_COMMON}/temari-worktree-slots/slot-2/branch"
"${FAKE_MAIN}/scripts/worktree" adopt "$readopter" > "${case_dir}/adopt.out" 2>&1 ||
  { cat "${case_dir}/adopt.out" >&2; fail 'adopt failed on a worktree whose slot lock names it but whose slot file is missing'; }
[ ! -d "${FAKE_COMMON}/temari-worktree-slots/slot-1" ] || fail 'adopt allocated a second slot for a worktree that already owns one'
assert_eq 2 "$(<"${readopter}/.claude-worktree-slot")" 'adopt did not rewrite the slot file from the slot lock'
assert_eq "$readopter" "$(<"${FAKE_COMMON}/temari-worktree-slots/slot-2/path")" 'adopt changed the slot lock owner'
assert_eq 'worktree-readopter' "$(<"${FAKE_COMMON}/temari-worktree-slots/slot-2/branch")" 'adopt changed the slot lock branch'
echo 'PASS: adopt reuses the slot whose lock names a worktree that lost its slot file'

case_dir="${test_root}/dependency-refresh"
init_case "$case_dir"
make_worktree "${case_dir}/refresher"
adopt_refresher() {
  : > "$FAKE_INSTALL_LOG"
  "${FAKE_MAIN}/scripts/worktree" adopt "${case_dir}/refresher" > "${case_dir}/adopt.out" 2>&1 || {
    cat "${case_dir}/adopt.out" >&2
    fail 'adopt failed while refreshing dependencies'
  }
}

adopt_refresher
assert_eq 'composer install
npm ci --no-audit --no-fund' "$(<"$FAKE_INSTALL_LOG")" 'first adopt did not install both dependency sets'

adopt_refresher
assert_eq '' "$(<"$FAKE_INSTALL_LOG")" 'adopt reinstalled dependencies whose lockfiles are unchanged'

printf 'bumped\n' >> "${case_dir}/refresher/composer.lock"
printf 'bumped\n' >> "${case_dir}/refresher/package-lock.json"
adopt_refresher
assert_eq 'composer install
npm ci --no-audit --no-fund' "$(<"$FAKE_INSTALL_LOG")" 'adopt did not reinstall both sets after both lockfiles changed'

printf 'bumped again\n' >> "${case_dir}/refresher/package-lock.json"
adopt_refresher
assert_eq 'npm ci --no-audit --no-fund' "$(<"$FAKE_INSTALL_LOG")" 'adopt did not limit the reinstall to the changed lockfile'
echo 'PASS: adopt reinstalls dependencies only when a lockfile changed'
echo "PASS: lock backend ${backend}"
