#!/usr/bin/env bash
set -euo pipefail

worker_path="${MERCHANT_QRIS_DECODER_WORKER_PATH:-}"

if [[ -z "$worker_path" ]]; then
    printf '%s\n' 'Set MERCHANT_QRIS_DECODER_WORKER_PATH to the approved pinned worker; no worker will be selected automatically.' >&2
    exit 2
fi

php tools/testing/run-isolated-regression.php \
    --engine sqlite \
    --native-worker "$worker_path" \
    -- tests/Feature/MerchantQrisNativeDecoderIntegrationTest.php tests/Feature/MerchantQrisDecoderProcessControlTest.php
