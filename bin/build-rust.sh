#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

if ! command -v cargo >/dev/null 2>&1; then
    echo "cargo is not installed. Pure PHP perf:audit works without it." >&2
    exit 1
fi

cargo build --release --manifest-path "${ROOT}/rust/perf-audit/Cargo.toml"
echo "Built: ${ROOT}/rust/perf-audit/target/release/perf-audit"
