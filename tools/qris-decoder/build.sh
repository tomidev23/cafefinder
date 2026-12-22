#!/usr/bin/env bash
set -euo pipefail

readonly version='3.2.2'
readonly expected_sha256='b862b3207e482f9259be0f9bde70c009e632969d0caf35807143c80153182dfb'
readonly source_commit='16f1d281f280700abb73ea14b16f6af197a98a09'
readonly zint_commit='55541e139e62b9209b71cd9b0ba9010cec28b1d9'
readonly archive="${1:-}"
readonly output_dir="${2:-/tmp/cafefinder-qris-decoder-${version}}"

if [[ -z "$archive" || ! -f "$archive" ]]; then
    printf 'Usage: %s VERIFIED_SOURCE_ARCHIVE OUTPUT_DIRECTORY\n' "$0" >&2
    exit 64
fi
actual_sha256="$(sha256sum "$archive" | cut -d ' ' -f 1)"
if [[ "$actual_sha256" != "$expected_sha256" ]]; then
    printf 'ZXing-C++ archive integrity check failed.\n' >&2
    exit 65
fi

work_dir="$(mktemp -d /tmp/cafefinder-qris-build.XXXXXX)"
trap 'rm -rf -- "$work_dir"' EXIT
mkdir -p "$output_dir"
tar --extract --gzip --file "$archive" --directory "$work_dir" --strip-components=1 --no-same-owner --no-same-permissions
SOURCE_DATE_EPOCH=1796860800 cmake -S "$(dirname "$0")" -B "$work_dir/build" -G Ninja \
    -DZXING_SOURCE_DIR="$work_dir" \
    -DCMAKE_BUILD_TYPE=Release \
    -DCMAKE_INSTALL_PREFIX="$output_dir" \
    -DCMAKE_CXX_FLAGS_RELEASE="-O2 -DNDEBUG -ffile-prefix-map=${work_dir}=. -fdebug-prefix-map=${work_dir}=. -fmacro-prefix-map=${work_dir}=." \
    -DCMAKE_EXE_LINKER_FLAGS='-static'
cmake --build "$work_dir/build" --target cafefinder-qris-reader --parallel 2
install -D -m 0755 "$work_dir/build/cafefinder-qris-reader" "$output_dir/bin/cafefinder-qris-reader"
install -D -m 0644 "$work_dir/LICENSE" "$output_dir/LICENSE.apache-2.0.txt"
cat >"$output_dir/build-provenance.txt" <<EOF
ZXing-C++ version: ${version}
ZXing-C++ source commit: ${source_commit}
Zint submodule commit: ${zint_commit}
Source archive SHA-256: ${expected_sha256}
License: Apache-2.0
Release tag: lightweight; commit signature: unsigned
Build options: readers enabled; writers, C API, examples, blackbox, and unit tests disabled
EOF
printf 'Built reader at %s/bin/cafefinder-qris-reader\n' "$output_dir"
