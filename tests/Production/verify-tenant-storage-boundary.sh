#!/bin/sh
set -eu

image="${APP_IMAGE:-saas-capstone-app:production}"
test_root="$(mktemp -d "${TMPDIR:-/tmp}/magjp-tenant-storage.XXXXXX")"
storage_root="$test_root/storage"

cleanup() {
    status=$?
    case "$test_root" in
        "${TMPDIR:-/tmp}"/magjp-tenant-storage.*)
            docker run --rm --volume "$test_root:/test" alpine:3.22 \
                chown -R "$(id -u):$(id -g)" /test >/dev/null 2>&1 || true
            rm -rf -- "$test_root"
            ;;
        *)
            echo "Refusing unsafe storage-test cleanup target: $test_root" >&2
            status=1
            ;;
    esac
    exit "$status"
}
trap cleanup EXIT HUP INT TERM

docker image inspect "$image" >/dev/null
mkdir -p "$storage_root/app/public" "$storage_root/logs"
docker run --rm --volume "$storage_root:/storage" alpine:3.22 sh -ec '
    chown root:2200 /storage
    chown -R 33:2200 /storage/app /storage/logs
    chmod 2770 /storage /storage/app /storage/app/public /storage/logs
'

run_app_container() {
    docker run --rm \
        --read-only \
        --user 33:33 \
        --group-add 2200 \
        --tmpfs /tmp:size=64m,mode=1777 \
        --tmpfs /var/www/html/storage/framework:size=128m,uid=33,gid=33,mode=0770 \
        --tmpfs /var/www/html/bootstrap/cache:size=16m,mode=0777 \
        --mount "type=bind,source=$storage_root,target=/var/www/html/storage" \
        --entrypoint sh \
        "$image" -ec "$1"
}

run_app_container '
    mkdir -p storage/tenantstorage-probe/app/public storage/tenantstorage-probe/app/private
    printf tenant-public-ok > storage/tenantstorage-probe/app/public/probe.txt
    printf tenant-private-ok > storage/tenantstorage-probe/app/private/probe.txt
    printf framework-tmpfs-ok > storage/framework/nested-mount-probe
'

docker run --rm --volume "$storage_root:/storage:ro" alpine:3.22 sh -ec '
    test "$(cat /storage/tenantstorage-probe/app/public/probe.txt)" = tenant-public-ok
    test "$(cat /storage/tenantstorage-probe/app/private/probe.txt)" = tenant-private-ok
    test ! -e /storage/framework/nested-mount-probe
'

run_app_container '
    test "$(cat storage/tenantstorage-probe/app/public/probe.txt)" = tenant-public-ok
    test "$(cat storage/tenantstorage-probe/app/private/probe.txt)" = tenant-private-ok
    test ! -e storage/framework/nested-mount-probe
'

echo "Read-only production PHP tenant storage persistence and nested tmpfs passed."
