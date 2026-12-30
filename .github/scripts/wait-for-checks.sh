#!/usr/bin/env bash
# Wait until every check run named in a list has passed on one commit.
#
#   REPO=owner/name SHA=<commit> GH_TOKEN=... \
#     .github/scripts/wait-for-checks.sh [.github/release-required-checks.txt]
#
# Reads the GitHub Actions check runs of $SHA (the most recent run of each
# name). Exits 0 once every required name has concluded "success". Exits 1
# as soon as one concludes anything else (failure, cancelled, skipped,
# neutral, timed_out...), or when $WAIT_TIMEOUT seconds (default 1800) pass
# with any of them missing or unfinished: a renamed or removed check never
# passes the gate.
set -euo pipefail

checks_file="${1:-.github/release-required-checks.txt}"
: "${REPO:?REPO (owner/name) is required}"
: "${SHA:?SHA is required}"
timeout="${WAIT_TIMEOUT:-1800}"
interval="${WAIT_INTERVAL:-30}"

required=()
while IFS= read -r line || [ -n "$line" ]; do
  line="${line%$'\r'}"
  case "$line" in '' | '#'*) continue ;; esac
  required+=("$line")
done < "$checks_file"

if [ "${#required[@]}" -eq 0 ]; then
  echo "::error::$checks_file names no checks."
  exit 1
fi

echo "Waiting for ${#required[@]} checks on $SHA: ${required[*]}"
deadline=$(( $(date +%s) + timeout ))

while :; do
  # name<TAB>status<TAB>conclusion for the latest GitHub Actions run of
  # each check name. Another app cannot satisfy the gate with a same-named
  # check run.
  runs="$(gh api --paginate \
    "repos/$REPO/commits/$SHA/check-runs?filter=latest&per_page=100" \
    --jq '.check_runs[] | select(.app.slug == "github-actions") | [.name, .status, (.conclusion // ""), (.id | tostring)] | @tsv')"

  pending=()
  for name in "${required[@]}"; do
    # Highest id first: a re-run supersedes the attempt before it.
    row="$(printf '%s\n' "$runs" | awk -F '\t' -v n="$name" '$1 == n' | sort -t $'\t' -k4,4nr | head -n1)"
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
