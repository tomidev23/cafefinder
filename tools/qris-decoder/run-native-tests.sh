#!/usr/bin/env bash
set -euo pipefail

worker_path="${MERCHANT_QRIS_DECODER_WORKER_PATH:-}"
expected_sha256='d78c250827b83659f5944a32ae0051031a96395297825ef9e52a986e4ceeb2e2'

if [[ -z "$worker_path" || "$worker_path" != /* || ! -f "$worker_path" || ! -x "$worker_path" ]]; then
    printf '%s\n' 'Required native worker is unavailable; set MERCHANT_QRIS_DECODER_WORKER_PATH to the approved pinned binary.' >&2
    exit 2
fi
if [[ "$(sha256sum -- "$worker_path" | cut -d ' ' -f 1)" != "$expected_sha256" ]]; then
    printf '%s\n' 'Native worker provenance check failed: unexpected SHA-256.' >&2
    exit 2
fi
if [[ ! -x /usr/bin/bwrap || ! -x /usr/bin/prlimit ]]; then
    printf '%s\n' 'The approved Bubblewrap/prlimit execution boundary is unavailable.' >&2
    exit 2
fi
if [[ ! -x /usr/bin/g++ ]]; then
    printf '%s\n' 'Native fault-injection verification requires the existing /usr/bin/g++ compiler; no system package will be installed.' >&2
    exit 2
fi

probe_output="$(/usr/bin/bwrap \
    --die-with-parent \
    --new-session \
    --unshare-user \
    --unshare-net \
    --ro-bind /usr /usr \
    --symlink usr/bin /bin \
    --symlink usr/lib /lib \
    --symlink usr/lib /lib64 \
    --proc /proc \
    --dev /dev \
    --tmpfs /tmp \
    --clearenv \
    -- /usr/bin/true)"
if [[ -n "$probe_output" ]]; then
    printf '%s\n' 'Bubblewrap prerequisite probe returned unexpected output.' >&2
    exit 2
fi

runtime_root="$(mktemp -d "${TMPDIR:-/tmp}/cafefinder-qris-native-test.XXXXXX")"
trap 'rm -rf -- "$runtime_root"' EXIT
mkdir -p "$runtime_root/storage" "$runtime_root/tmp"
/usr/bin/g++ -std=c++17 -O2 -static -Wall -Wextra -Werror \
    tests/Fixtures/qris-decoder-fault-worker.cpp \
    -o "$runtime_root/fault-worker"

export MERCHANT_QRIS_DECODER_WORKER_PATH="$worker_path"
export QRIS_TEST_FAULT_WORKER_PATH="$runtime_root/fault-worker"
export CAFEFINDER_SYNTHETIC_SECRET='synthetic-canary-only'
export LARAVEL_STORAGE_PATH="$runtime_root/storage"
export TMPDIR="$runtime_root/tmp"
export APP_ENV=testing
export QRIS_NATIVE_TEST_REQUIRED=1

vendor/bin/phpunit --configuration phpunit.qris-native.xml
