#!/usr/bin/env bash
set -euo pipefail

ngrok_bin="${ACCESS_TUNNEL_NGROK_BIN:-ngrok}"
agent_api="${ACCESS_TUNNEL_AGENT_API:-http://127.0.0.1:4040/api/endpoints}"
interval="${ACCESS_TUNNEL_INTERVAL_SECONDS:-20}"
discovery_attempts="${ACCESS_TUNNEL_DISCOVERY_ATTEMPTS:-20}"
artisan_bin="${ACCESS_TUNNEL_ARTISAN_BIN:-}"
ngrok_pid=""
confirmed_origin=""
log_file="$(mktemp)"

if [[ ! "$interval" =~ ^[1-9][0-9]*$ ]] || (( interval > 20 )); then
    echo 'Renewal interval must be between 1 and 20 seconds.' >&2
    exit 2
fi
if [[ ! "$discovery_attempts" =~ ^[1-9][0-9]*$ ]] || (( discovery_attempts > 20 )); then
    echo 'Discovery attempts must be between 1 and 20.' >&2
    exit 2
fi

artisan() {
    if [[ -n "$artisan_bin" ]]; then
        "$artisan_bin" "$@"
    else
        docker exec -u www-data zunera-backend-app-1 php artisan "$@"
    fi
}

cleanup() {
    if [[ -n "$confirmed_origin" ]]; then
        artisan access:tunnel:clear "$confirmed_origin" || true
    fi
    if [[ -n "$ngrok_pid" ]]; then
        kill "$ngrok_pid" 2>/dev/null || true
        wait "$ngrok_pid" 2>/dev/null || true
    fi
    rm -f "$log_file"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

current_origin() {
    local payload
    payload="$(curl --silent --show-error --fail --max-time 3 "$agent_api")" || return 1
    jq -er '[.endpoints[] | select(.url | type == "string") | select(.url | startswith("https://")) | select(.upstream.url == "8002" or .upstream.url == "localhost:8002" or .upstream.url == "http://localhost:8002" or .upstream.url == "http://127.0.0.1:8002") | .url] | if length == 1 then .[0] else error("expected exactly one matching HTTPS endpoint") end' <<<"$payload"
}

"$ngrok_bin" http 8002 --log=stdout >"$log_file" 2>&1 &
ngrok_pid=$!

origin=""
for (( attempt = 1; attempt <= discovery_attempts; attempt++ )); do
    if ! kill -0 "$ngrok_pid" 2>/dev/null; then
        echo 'ngrok exited before publishing a matching endpoint.' >&2
        exit 1
    fi
    if origin="$(current_origin 2>/dev/null)"; then
        break
    fi
    sleep 1
done

if [[ -z "$origin" ]]; then
    echo 'No single live HTTPS ngrok endpoint forwards to local port 8002.' >&2
    exit 1
fi

echo "ngrok public origin: $origin"
read -r -p 'Trust this exact address? Type yes: ' confirmation
if [[ "$confirmation" != yes ]]; then
    echo 'Tunnel origin not confirmed.' >&2
    exit 1
fi

if [[ "$(current_origin)" != "$origin" ]] || ! kill -0 "$ngrok_pid" 2>/dev/null; then
    echo 'ngrok endpoint changed before confirmation.' >&2
    exit 1
fi

artisan access:tunnel:set "$origin"
confirmed_origin="$origin"

while sleep "$interval"; do
    if ! kill -0 "$ngrok_pid" 2>/dev/null; then
        echo 'ngrok stopped; ending lease renewal.' >&2
        exit 1
    fi
    if [[ "$(current_origin 2>/dev/null)" != "$confirmed_origin" ]]; then
        echo 'ngrok endpoint status changed; ending lease renewal.' >&2
        exit 1
    fi
    if ! artisan access:tunnel:renew "$confirmed_origin"; then
        echo 'Tunnel origin renewal failed.' >&2
        exit 1
    fi
done
