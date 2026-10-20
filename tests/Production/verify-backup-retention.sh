#!/bin/bash
set -Eeuo pipefail
readonly FIXTURE="$(mktemp -d /tmp/saas-backup-retention.XXXXXX)"
readonly IMAGE="${BACKUP_TEST_IMAGE:-saas-capstone-backup:r1-test}"
cleanup() {
    local status=$?
    trap - EXIT
    [[ "$FIXTURE" == /tmp/saas-backup-retention.* ]] || exit 78
    docker run --rm -v "$FIXTURE:/fixture" --entrypoint chmod "$IMAGE" -R ugo+rwX /fixture >/dev/null
    rm -rf -- "$FIXTURE"
    exit "$status"
}
trap cleanup EXIT
docker run --rm -v "$FIXTURE:/fixture" --entrypoint bash "$IMAGE" -lc '
    set -Eeuo pipefail
    export RESTIC_PASSWORD=synthetic-retention-secret RESTIC_REPOSITORY=/fixture/repository
    WORK_ROOT=/fixture/work
    mkdir -p "$WORK_ROOT/status" /fixture/base /fixture/orphan /fixture/new /fixture/proofs
    restic init >/dev/null
    printf "base\n" >/fixture/base/manifest.json
    base_run=full-20260101T080000Z-11111111
    base=$(restic backup --json --time "2026-01-01 08:00:00" --tag type=full --tag state=complete --tag "run=$base_run" /fixture/base | jq -er "select(.message_type==\"summary\")|.snapshot_id")
    jq -n --arg run "$base_run" --arg id "$base" "{version:1,state:\"complete\",kind:\"full\",run_id:\$run,snapshot:\$id}" >/fixture/proofs/completion.json
    restic backup --tag type=completion --tag state=complete /fixture/proofs/completion.json >/dev/null
    printf "orphan\n" >/fixture/orphan/manifest.json
    orphan=$(restic backup --json --time "2026-01-01 09:00:00" --tag type=full --tag state=complete --tag run=full-20260101T090000Z-22222222 /fixture/orphan | jq -er "select(.message_type==\"summary\")|.snapshot_id")
    source <(sed -n "/^retain_committed_full_snapshots()/,/^}/p" /usr/local/bin/saas-backup)
    source <(sed -n "/^cleanup_completion_retention()/,/^}/p" /usr/local/bin/saas-backup)
    retain_committed_full_snapshots >/dev/null
    restic snapshots --json | jq -e --arg id "$base" "any(.[];.id==\$id)" >/dev/null
    # Populate enough natural periods for Restics oldest-snapshot safety rule.
    for month in 02 03 04 05 06 07 08 09 10; do
        printf "month-%s\n" "$month" >/fixture/new/manifest.json
        new_run="full-2026${month}01T100000Z-33333333"
        newer=$(restic backup --json --time "2026-$month-01 10:00:00" --tag type=full --tag state=complete --tag "run=$new_run" /fixture/new | jq -er "select(.message_type==\"summary\")|.snapshot_id")
        jq -n --arg run "$new_run" --arg id "$newer" "{version:1,state:\"complete\",kind:\"full\",run_id:\$run,snapshot:\$id}" >/fixture/proofs/completion.json
        restic backup --tag type=completion --tag state=complete /fixture/proofs/completion.json >/dev/null
    done
    retain_committed_full_snapshots >/dev/null
    cleanup_completion_retention
    restic snapshots --json >/fixture/retained.json
    jq -e --arg base "$base" --arg newer "$newer" --arg orphan "$orphan" \
        "all(.[];.id!=\$base) and any(.[];.id==\$newer) and any(.[];.id==\$orphan)" /fixture/retained.json >/dev/null
    [[ "$(restic snapshots --tag type=completion,state=complete --json | jq length)" == 7 ]]
'
echo 'Committed-only full retention preserves the base against a newer orphan and prunes only expired proofs.'
