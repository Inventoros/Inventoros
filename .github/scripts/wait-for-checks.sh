#!/usr/bin/env bash
# Wait until every check run named in a list has passed on one commit.
#
#   REPO=owner/name SHA=<commit> GH_TOKEN=... \
#     .github/scripts/wait-for-checks.sh [.github/release-required-checks.txt]
#
# Reads every GitHub Actions check run of $SHA and, for each required name,
# takes the most recent run that was not skipped (a re-run supersedes the
# attempt before it, and a run skipped by some other event does not hide a
# real result). Exits 0 once every required name has concluded "success".
# Exits 1 as soon as one concludes anything else (failure, cancelled,
# neutral, timed_out..., or skipped when every run of it was skipped), or
# when $WAIT_TIMEOUT seconds (default 1800) pass with any of them missing or
# unfinished: a renamed or removed check never passes the gate.
#
# CHECK_RUNS_FILE=<file of check-runs API JSON pages> replaces the API call
# (used by the tests).
set -euo pipefail

checks_file="${1:-.github/release-required-checks.txt}"
: "${REPO:?REPO (owner/name) is required}"
: "${SHA:?SHA is required}"
timeout="${WAIT_TIMEOUT:-1800}"
interval="${WAIT_INTERVAL:-30}"

required=()
while IFS= read -r line || [ -n "$line" ]; do
  # Trim surrounding whitespace (and a CRLF line end).
  line="${line#"${line%%[![:space:]]*}"}"
  line="${line%"${line##*[![:space:]]}"}"
  case "$line" in '' | '#'*) continue ;; esac
  required+=("$line")
done < "$checks_file"

if [ "${#required[@]}" -eq 0 ]; then
  echo "::error::$checks_file names no checks."
  exit 1
fi

echo "Waiting for ${#required[@]} checks on $SHA: ${required[*]}"
deadline=$(( $(date +%s) + timeout ))

fetch_check_runs() {
  if [ -n "${CHECK_RUNS_FILE:-}" ]; then
    cat "$CHECK_RUNS_FILE"
  else
    gh api --paginate "repos/$REPO/commits/$SHA/check-runs?filter=all&per_page=100"
  fi
}

while :; do
  # name<TAB>status<TAB>conclusion<TAB>id for every GitHub Actions run on
  # the commit. Another app cannot satisfy the gate with a same-named check.
  runs="$(fetch_check_runs | jq -r '.check_runs[] | select(.app.slug == "github-actions") | [.name, .status, (.conclusion // ""), (.id | tostring)] | @tsv')"

  pending=()
  for name in "${required[@]}"; do
    # Highest id first; the newest run that was not skipped wins, and a
    # skipped run counts only when there is nothing else.
    rows="$(printf '%s\n' "$runs" | awk -F '\t' -v n="$name" '$1 == n' | sort -t $'\t' -k4,4nr)"
    row="$(printf '%s\n' "$rows" | awk -F '\t' '$3 != "skipped"' | head -n1)"
    [ -n "$row" ] || row="$(printf '%s\n' "$rows" | head -n1)"
    if [ -z "$row" ]; then
      pending+=("$name (not started)")
      continue
    fi
    status="$(printf '%s' "$row" | cut -f2)"
    conclusion="$(printf '%s' "$row" | cut -f3)"
    if [ "$status" != completed ]; then
      pending+=("$name ($status)")
    elif [ "$conclusion" != success ]; then
      echo "::error::Required check '$name' concluded '$conclusion' on $SHA."
      exit 1
    fi
  done

  if [ "${#pending[@]}" -eq 0 ]; then
    echo "All required checks passed on $SHA."
    exit 0
  fi

  if [ "$(date +%s)" -ge "$deadline" ]; then
    echo "::error::Gave up after ${timeout}s; still missing or unfinished: ${pending[*]}"
    exit 1
  fi

  echo "Waiting on: ${pending[*]}"
  sleep "$interval"
done
