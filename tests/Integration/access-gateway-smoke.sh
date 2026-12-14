#!/usr/bin/env bash
set -euo pipefail

repo_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
frontend_index="${repo_dir}/../zunera-frontend/dist/index.html"
public_origin="https://simulated.ngrok-free.app"
local_url="http://127.0.0.1:8001"
tunnel_url="http://127.0.0.1:8002"
cookie_jar="$(mktemp)"
headers_file="$(mktemp)"
body_file="$(mktemp)"

cleanup() {
    docker exec -u www-data zunera-backend-app-1 php artisan access:tunnel:clear >/dev/null 2>&1 || true
    rm -f "$cookie_jar" "$headers_file" "$body_file"
}
trap cleanup EXIT

[[ -s "$frontend_index" ]] || { echo 'Build frontend dist/index.html first.' >&2; exit 1; }

for port in 1026 8026; do
    ss -H -ltn | grep -q "127.0.0.1:${port} " || { echo "Mailpit port ${port} is not loopback-only." >&2; exit 1; }
    if ss -H -ltn | grep -Eq "(0\.0\.0\.0|\*|\[::\]):${port} "; then
        echo "Mailpit port ${port} is publicly bound." >&2
        exit 1
    fi
done

assert_status() {
    local expected="$1"
    shift
    local actual
    actual="$(curl --silent --show-error --output "$body_file" --dump-header "$headers_file" --write-out '%{http_code}' "$@")"
    [[ "$actual" == "$expected" ]] || { echo "Expected HTTP ${expected}, got ${actual}: $*" >&2; cat "$body_file" >&2; exit 1; }
}

assert_status 200 -H 'Host: localhost:8001' "$local_url/"
grep -q 'id="app"' "$body_file"
assert_status 200 -H 'Host: localhost:8001' "$local_url/any/spa/route"
grep -q 'id="app"' "$body_file"
assert_status 401 -H 'Host: localhost:8001' "$local_url/api/v1/auth/session"
assert_status 400 -H 'Host: attacker.example' "$local_url/api/v1/auth/session"
assert_status 204 -H 'Host: localhost:8001' -H 'Origin: http://localhost:8001' -H 'X-Forwarded-Host: attacker.example' -H 'X-Forwarded-Proto: https' -c "$cookie_jar" "$local_url/sanctum/csrf-cookie"
grep -qi 'set-cookie:.*XSRF-TOKEN' "$headers_file"
if grep -i 'set-cookie:' "$headers_file" | grep -qi 'secure'; then
    echo 'Local HTTP cookie unexpectedly has Secure attribute.' >&2
    exit 1
fi
assert_status 419 -X POST -H 'Host: localhost:8001' -H 'Origin: http://localhost:8001' -H 'Referer: http://localhost:8001/' -H 'Content-Type: application/json' -b "$cookie_jar" --data '{}' "$local_url/api/v1/auth/login"

docker exec -u www-data zunera-backend-app-1 php artisan access:tunnel:set "$public_origin" >/dev/null
assert_status 200 -H 'Host: simulated.ngrok-free.app' "$tunnel_url/"
grep -q 'id="app"' "$body_file"
assert_status 401 -H 'Host: simulated.ngrok-free.app' "$tunnel_url/api/v1/auth/session"
assert_status 400 -H 'Host: attacker.example' "$tunnel_url/api/v1/auth/session"
assert_status 204 -H 'Host: simulated.ngrok-free.app' -H "Origin: ${public_origin}" -H 'X-Forwarded-Proto: http' "$tunnel_url/sanctum/csrf-cookie"
grep -i 'set-cookie:' "$headers_file" | grep -qi 'secure'
if grep -i 'set-cookie:' "$headers_file" | grep -qi 'domain='; then
    echo 'Public cookie unexpectedly has Domain attribute.' >&2
    exit 1
fi
assert_status 200 -H 'Host: localhost:8001' "$local_url/"

if [[ "${1:-}" == '--expiry' ]]; then
    sleep 61
    assert_status 400 -H 'Host: simulated.ngrok-free.app' "$tunnel_url/api/v1/auth/session"
    assert_status 200 -H 'Host: localhost:8001' "$local_url/"
fi

assert_status 200 -H 'Host: localhost:8001' "$local_url/mailpit"
if grep -qi 'mailpit' "$body_file"; then
    echo 'Gateway exposed Mailpit.' >&2
    exit 1
fi

echo 'Gateway smoke passed: local, simulated public, CSRF, cookies, Host, Mailpit binding.'
