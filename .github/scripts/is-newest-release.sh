#!/usr/bin/env bash
# Print "true" when TAG is the newest release among the tag names on stdin,
# "false" otherwise. docker.yml moves :latest only when this prints true, so
# a patch release on an older line (v3.1.9 after v3.2.0) leaves it alone.
#
#   git ls-remote --tags --refs origin 'v*' | .github/scripts/is-newest-release.sh v3.2.0
#
# Only plain vX.Y.Z tags count; a pre-release (v3.3.0-rc.1) is never newest.
set -euo pipefail

tag="${1:?usage: is-newest-release.sh <tag>}"
version="${tag#v}"

if ! [[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
  echo false
  exit 0
fi

# Accept "v1.2.3" or "<sha> refs/tags/v1.2.3" lines.
newest="$( { sed -E 's#^.*refs/tags/##' | sed 's/^v//' | grep -E '^[0-9]+\.[0-9]+\.[0-9]+$' || true; echo "$version"; } | sort -V | tail -n1)"

if [ "$newest" = "$version" ]; then
  echo true
else
  echo false
fi
