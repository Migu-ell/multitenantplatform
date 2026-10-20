#!/usr/bin/env bash
set -Eeuo pipefail
source "$(dirname "$0")/budget-screening-common.sh" "${1:?Exact budget state path required}"
if [[ -f "$budget_state/compose.env" ]]; then
  "${compose[@]}" down --volumes --remove-orphans
fi
leftovers="$(docker ps -aq --filter "label=com.docker.compose.project=$budget_project")$(docker network ls -q --filter "label=com.docker.compose.project=$budget_project")$(docker volume ls -q --filter "label=com.docker.compose.project=$budget_project")"
[[ -z "$leftovers" ]] || { echo 'Owned Docker resources remain; retained state.' >&2; exit 1; }
docker run --rm --volume "$budget_state:/state" alpine:3.22 chown -R "$(id -u):$(id -g)" /state
# realpath and marker were checked before any recursive operation.
rm -rf -- "$budget_state"
echo 'Owned budget stack and private state removed.'
