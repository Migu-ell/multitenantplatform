#!/bin/sh
set -eu

project="saas-nginx-boundary-$$"
network="$project-net"
temp="$(mktemp -d)"
storage_root="$temp/storage"
php_id=""
nginx_id=""
https_port=""

cleanup() {
    status=$?
    [ -z "$nginx_id" ] || docker rm -f "$nginx_id" >/dev/null 2>&1 || true
    [ -z "$php_id" ] || docker rm -f "$php_id" >/dev/null 2>&1 || true
    docker network rm "$network" >/dev/null 2>&1 || true
    rm -rf "$temp"
    leftovers="$(docker ps -aq --filter "name=$project")$(docker network ls -q --filter "name=$network")"
    [ -z "$leftovers" ] || { echo "Disposable Nginx resources remain: $leftovers" >&2; exit 1; }
    exit "$status"
}
trap cleanup EXIT HUP INT TERM

openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=boundary.test \
    -keyout "$temp/origin.key" -out "$temp/origin.crt" >/dev/null 2>&1
docker network create "$network" >/dev/null
mkdir -p "$storage_root/app/public" "$storage_root/tenantboundary/app/private"
printf 'storage-ok\n' >"$storage_root/app/public/storage-probe.txt"
printf 'tenant-private-must-not-be-served\n' >"$storage_root/tenantboundary/app/private/probe.txt"
chmod 0644 "$storage_root/app/public/storage-probe.txt"
php_id="$(docker run -d --name "$project-php" --network "$network" --network-alias php alpine:3.22 sleep 55)"
nginx_id="$(docker run -d --name "$project-web" --network "$network" -p 127.0.0.1::8443 \
    -e APP_DOMAIN=boundary.test \
    --volume "$storage_root/app/public:/var/www/html/storage/app/public:ro" \
    --volume "$temp/origin.crt:/run/secrets/cloudflare_origin_cert:ro" \
    --volume "$temp/origin.key:/run/secrets/cloudflare_origin_key:ro" \
    saas-capstone-nginx:production)"
https_port="$(docker port "$nginx_id" 8443/tcp | sed -n 's/^127\.0\.0\.1:\([0-9][0-9]*\)$/\1/p')"
[ -n "$https_port" ] || { echo "Docker did not assign the Nginx HTTPS test port." >&2; exit 1; }

sleep 2
if ! docker inspect --format '{{.State.Running}}' "$nginx_id" | grep -qx true; then
    docker logs "$nginx_id" >&2 || true
    exit 1
fi
docker exec "$nginx_id" test -r /run/secrets/cloudflare_origin_cert
docker exec "$nginx_id" test -r /run/secrets/cloudflare_origin_key
curl --noproxy '*' --insecure --fail --silent --show-error --resolve "boundary.test:$https_port:127.0.0.1" \
    "https://boundary.test:$https_port/storage/storage-probe.txt?credential=must-not-log" | grep -qx storage-ok
if curl --noproxy '*' --insecure --fail --silent --show-error --resolve "boundary.test:$https_port:127.0.0.1" \
    "https://boundary.test:$https_port/storage/tenantboundary/app/private/probe.txt" >/dev/null 2>&1; then
    echo "Nginx served a private tenant file outside its public-only mount." >&2
    exit 1
fi
if curl --noproxy '*' --insecure --silent --show-error --resolve "invalid.test:$https_port:127.0.0.1" \
    "https://invalid.test:$https_port/" >/dev/null; then
    echo "Unknown host was accepted." >&2
    exit 1
fi
docker logs "$nginx_id" 2>&1 | grep -F 'GET /storage/storage-probe.txt HTTP/' >/dev/null
! docker logs "$nginx_id" 2>&1 | grep -F 'credential=must-not-log'
echo "Nginx Host rejection, public-only storage, secret readability, and queryless logging passed."
