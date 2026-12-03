#!/usr/bin/env bash
# Runs the PHP client's suite against a running mock ($NEXPDF_MOCK_URL).
set -euo pipefail
cd "$(dirname "$0")"
export NEXPDF_MOCK_URL="${NEXPDF_MOCK_URL:-http://127.0.0.1:4010}"
for f in src/*.php tests/*.php; do php -l "$f" >/dev/null; done
exec php tests/run.php
