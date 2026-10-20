#!/bin/sh
set -eu

repository="$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)"
sentinel="$repository/docker/production/secrets/.build-context-sentinel-$$"
auth_sentinel="$repository/auth.json"
npm_sentinel="$repository/.npmrc"
dockerfile="$(mktemp)"
image="saas-build-context-test-$$"

[ ! -e "$auth_sentinel" ] || {
    echo "Refusing to overwrite existing auth.json." >&2
    exit 78
}
created_npm_sentinel=false

cleanup() {
    rm -f "$sentinel" "$auth_sentinel" "$dockerfile"
    if [ "$created_npm_sentinel" = true ]; then
        rm -f "$npm_sentinel"
    fi
    docker image rm "$image" >/dev/null 2>&1 || true
}
trap cleanup EXIT HUP INT TERM

printf '%s\n' 'THIS_MUST_NOT_ENTER_THE_IMAGE' >"$sentinel"
printf '%s\n' '{"token":"THIS_MUST_NOT_ENTER_THE_IMAGE"}' >"$auth_sentinel"
if [ ! -e "$npm_sentinel" ]; then
    printf '%s\n' '//registry.invalid/:_authToken=THIS_MUST_NOT_ENTER_THE_IMAGE' >"$npm_sentinel"
    created_npm_sentinel=true
fi
cat >"$dockerfile" <<'DOCKERFILE'
FROM alpine:3.22
COPY . /context
CMD ["sh", "-c", "test ! -e /context/docker/production/secrets && test ! -e /context/docker/production/runtime.env && test ! -e /context/.env.production && test ! -e /context/auth.json && test ! -e /context/.npmrc && test -f /context/docs/legal/terms-of-service.md && test -f /context/docs/legal/privacy-policy.md && test \"$(find /context/docs -type f -exec printf x ';' | wc -c)\" -eq 2"]
DOCKERFILE

python3 "$repository/scripts/production-build-context.py" --dockerfile "$dockerfile" | \
    docker build --quiet --no-cache --file Dockerfile.production --tag "$image" - >/dev/null
docker run --rm "$image"
