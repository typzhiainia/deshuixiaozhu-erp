#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
mkdir -p bootstrap/cache storage/{app/private,framework/{cache/data,sessions,views},logs}
run_test() {
    local output
    echo "Running $1"
    output=$(php "tests/$1.php" 2>&1) || { echo "$output"; return 1; }
    echo "$output"
    # Laravel can render a bootstrap exception and still exit with status 0.
    grep -Fxq "$2" <<< "$output" || { echo "Missing completion marker for $1" >&2; return 1; }
}
run_test ledger 'Ledger OK'
run_test orders 'Audit, access and statement locks OK'
run_test inventory 'Inventory OK'
run_test management 'Management OK'
run_test universal 'Universal V1.3 OK'
run_test regression 'Regression OK'
run_test warehouse 'Warehouse V1.3.5 OK'
run_test niche 'Niche features OK'
run_test v137 'V1.3.7 features OK'
run_test v14 'V1.4 platform OK'
run_test v143 'V1.4.3 audit OK'
run_test v146 'V1.4.6 multi-warehouse & processing OK'
run_test backup 'Backup OK'
run_test updates 'Updates OK'
