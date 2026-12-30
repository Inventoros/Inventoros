#!/usr/bin/env bash
# Print "true" when TAG is the newest release among the tag names on stdin,
# "false" otherwise. SCOPE narrows the comparison: "all" (default) for
# :latest, "major" for :X (newest 3.x.y), "minor" for :X.Y (newest 3.2.y).
# docker.yml moves each floating tag only when this prints true, so a patch
# release on an older line (v3.2.8 after v3.3.0) leaves :latest and :3 alone.
#
#   git ls-remote --tags --refs origin 'v*' | .github/scripts/is-newest-release.sh v3.2.0 [all|major|minor]
#
# Only plain vX.Y.Z tags count; a pre-release (v3.3.0-rc.1) is never newest
# and never counts as newer than a release.
set -euo pipefail

tag="${1:?usage: is-newest-release.sh <tag> [all|major|minor]}"
scope="${2:-all}"
version="${tag#v}"

if ! [[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
  echo false
  exit 0
fi

IFS=. read -r major minor _ <<< "$version"
case "$scope" in
  all) line='^[0-9]+\.[0-9]+\.[0-9]+$' ;;
  major) line="^${major}\.[0-9]+\.[0-9]+\$" ;;
  minor) line="^${major}\.${minor}\.[0-9]+\$" ;;
  *) echo "Unknown scope: $scope" >&2; exit 2 ;;
esac

# Accept "v1.2.3" or "<sha> refs/tags/v1.2.3" lines.
newest="$( { sed -E 's#^.*refs/tags/##' | sed 's/^v//' | grep -E "$line" || true; echo "$version"; } | sort -V | tail -n1)"

if [ "$newest" = "$version" ]; then
  echo true
else
  echo false
fi
