#!/usr/bin/env bash
set -euo pipefail

repo_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
tmp_dir="$(mktemp -d)"
port="$((20000 + $$ % 20000))"
api_pid=""
launcher_pid=""

cleanup() {
    if [[ -n "$launcher_pid" ]]; then
        kill "$launcher_pid" 2>/dev/null || true
        wait "$launcher_pid" 2>/dev/null || true
    fi
    if [[ -n "$api_pid" ]]; then
        kill "$api_pid" 2>/dev/null || true
        wait "$api_pid" 2>/dev/null || true
    fi
    rm -rf "$tmp_dir"
}
trap cleanup EXIT

mkdir -p "$tmp_dir/api"
cat >"$tmp_dir/fake-ngrok" <<'FAKE_NGROK'
#!/usr/bin/env bash
printf '%s\n' "$$" >"$FAKE_NGROK_PID_FILE"
while true; do sleep 1; done
FAKE_NGROK
cat >"$tmp_dir/fake-artisan" <<'FAKE_ARTISAN'
#!/usr/bin/env bash
printf '%s\n' "$*" >>"$FAKE_ARTISAN_LOG"
FAKE_ARTISAN
chmod +x "$tmp_dir/fake-ngrok" "$tmp_dir/fake-artisan"

export FAKE_NGROK_PID_FILE="$tmp_dir/ngrok.pid"
export FAKE_ARTISAN_LOG="$tmp_dir/artisan.log"
export ACCESS_TUNNEL_NGROK_BIN="$tmp_dir/fake-ngrok"
export ACCESS_TUNNEL_ARTISAN_BIN="$tmp_dir/fake-artisan"
export ACCESS_TUNNEL_AGENT_API="http://127.0.0.1:${port}/api/endpoints"
export ACCESS_TUNNEL_INTERVAL_SECONDS=1
export ACCESS_TUNNEL_DISCOVERY_ATTEMPTS=2

python3 -m http.server "$port" --bind 127.0.0.1 --directory "$tmp_dir" >"$tmp_dir/api.log" 2>&1 &
api_pid=$!

for attempt in {1..20}; do
    curl --silent --fail "$ACCESS_TUNNEL_AGENT_API" >/dev/null 2>&1 && break
    sleep 0.1
done

endpoint() {
    local upstream="$1"
    printf '{"endpoints":[{"url":"https://fake.ngrok-free.app","upstream":{"url":"%s"}}]}\n' "$upstream" >"$tmp_dir/api/endpoints"
}

wait_for_log() {
    local pattern="$1"
    for attempt in {1..50}; do
        grep -q "$pattern" "$FAKE_ARTISAN_LOG" 2>/dev/null && return 0
        sleep 0.1
    done
    echo "Timed out waiting for command: $pattern" >&2
    cat "$tmp_dir/launcher.log" >&2 || true
    exit 1
}

endpoint 'http://localhost:8002'
"$repo_dir/scripts/run-access-tunnel.sh" <<<"yes" >"$tmp_dir/launcher.log" 2>&1 &
launcher_pid=$!
wait_for_log 'access:tunnel:set https://fake.ngrok-free.app'
wait_for_log 'access:tunnel:renew https://fake.ngrok-free.app'
kill "$launcher_pid"
wait "$launcher_pid" 2>/dev/null || true
launcher_pid=""
wait_for_log 'access:tunnel:clear'
grep -q 'access:tunnel:clear https://fake.ngrok-free.app' "$FAKE_ARTISAN_LOG"

: >"$FAKE_ARTISAN_LOG"
endpoint 'http://localhost:8002'
"$repo_dir/scripts/run-access-tunnel.sh" <<<"no" >"$tmp_dir/launcher.log" 2>&1 && { echo 'Unconfirmed endpoint was accepted.' >&2; exit 1; }
if [[ -s "$FAKE_ARTISAN_LOG" ]]; then
    echo 'Unconfirmed endpoint changed trust.' >&2
    exit 1
fi

endpoint 'http://localhost:9999'
"$repo_dir/scripts/run-access-tunnel.sh" <<<"yes" >"$tmp_dir/launcher.log" 2>&1 && { echo 'Wrong upstream was accepted.' >&2; exit 1; }
if [[ -s "$FAKE_ARTISAN_LOG" ]]; then
    echo 'Wrong upstream changed trust.' >&2
    exit 1
fi

endpoint 'http://localhost:8002'
"$repo_dir/scripts/run-access-tunnel.sh" <<<"yes" >"$tmp_dir/launcher.log" 2>&1 &
launcher_pid=$!
wait_for_log 'access:tunnel:set https://fake.ngrok-free.app'
rm -f "$tmp_dir/api/endpoints"
wait_for_log 'access:tunnel:clear'
wait "$launcher_pid" 2>/dev/null || true
launcher_pid=""

: >"$FAKE_ARTISAN_LOG"
endpoint 'http://localhost:8002'
"$repo_dir/scripts/run-access-tunnel.sh" <<<"yes" >"$tmp_dir/launcher.log" 2>&1 &
launcher_pid=$!
wait_for_log 'access:tunnel:set https://fake.ngrok-free.app'
kill "$(cat "$FAKE_NGROK_PID_FILE")"
wait_for_log 'access:tunnel:clear'
wait "$launcher_pid" 2>/dev/null || true
launcher_pid=""

echo 'Tunnel launcher passed: confirmation, renewal, wrong upstream, status loss, exit, clear.'
