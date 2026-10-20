#!/usr/bin/env bash
set -Eeuo pipefail
budget_state="$(realpath -e "${1:?Exact budget state path required}")"
budget_basename="$(basename "$budget_state")"
[[ "$(dirname "$budget_state")" == /tmp && "$budget_basename" =~ ^saas-budget-screen\.[A-Za-z0-9]{8}$ ]] || { echo 'Unsafe state path' >&2; exit 1; }
[[ -d "$budget_state" && ! -L "$1" && "$(cat "$budget_state/owner-marker")" == budget-screening-v1 ]]
budget_project="$(cat "$budget_state/project")"
[[ "$budget_project" =~ ^saas-budget-[a-z0-9]+$ ]]
expected_project="$(printf 'saas-budget-%s' "${budget_basename#saas-budget-screen.}" | tr '[:upper:]' '[:lower:]')"
[[ "$budget_project" == "$expected_project" ]]
budget_repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
[[ "$(cat "$budget_state/repository")" == "$budget_repo" ]]
compose=(docker compose --project-name "$budget_project" --project-directory "$budget_repo"
  --env-file "$budget_state/compose.env" -f "$budget_repo/compose.production.yaml"
  -f "$budget_repo/compose.pilot.yaml" -f "$budget_repo/compose.forecasting.yaml"
  -f "$budget_repo/tests/Production/compose.budget-screening.yaml")
