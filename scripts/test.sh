#!/usr/bin/env bash
set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
plugin="$(cd "$here/.." && pwd)"
sdk="${DC_PARTNER_SDK:-$plugin/../partner-sdk}"
sim_port="${DC_SIM_PORT:-8797}"
sim_dir="$plugin/.sim"
sim_pid=""

if [[ ! -f "$sdk/spec/conformance.json" ]]; then
  echo "partner SDK not found at $sdk" >&2
  echo "set DC_PARTNER_SDK to a checkout, or install @drop-control/partner into $plugin/node_modules" >&2
  exit 1
fi

cleanup() {
  if [[ -n "$sim_pid" ]]; then
    kill "$sim_pid" 2>/dev/null || true
    wait "$sim_pid" 2>/dev/null || true
  fi
}
trap cleanup EXIT

mkdir -p "$sim_dir"

echo "starting simulator on 0.0.0.0:$sim_port"
(cd "$sim_dir" && node "$sdk/dist/cli.js" dev \
  --host 0.0.0.0 --port "$sim_port" \
  --slug local-demo --item 'item:widget') >/dev/null 2>&1 &
sim_pid=$!

for _ in $(seq 1 100); do
  if curl -sf "http://127.0.0.1:$sim_port/__sim/status" >/dev/null 2>&1; then
    break
  fi
  sleep 0.15
done

if ! curl -sf "http://127.0.0.1:$sim_port/__sim/status" >/dev/null 2>&1; then
  echo "simulator failed to start" >&2
  exit 1
fi

docker build -q -t drop-control-woo-php -f "$plugin/docker/php.Dockerfile" "$plugin/docker" >/dev/null

host_origin="http://host.docker.internal:$sim_port"

docker run --rm \
  --add-host=host.docker.internal:host-gateway \
  -v "$plugin":/app -w /app \
  -v "$sdk/spec":/spec:ro \
  -e DC_SIM_ORIGIN="$host_origin" \
  -e DC_SIM_PARTNER_ORIGIN="$host_origin" \
  -e DC_CONFORMANCE_PATH="/spec/conformance.json" \
  drop-control-woo-php \
  bash -lc 'composer install --no-interaction --quiet && vendor/bin/phpunit "$@"' -- "$@"
