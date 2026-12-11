#!/bin/bash
set -euo pipefail

MODULE_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"

(
    cd "$MODULE_DIR"
    node scripts/generate-widget-artifacts.mjs
    node scripts/generate-widget-artifacts.mjs --check
)
