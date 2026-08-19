#!/bin/bash
# Launch N parallel domain-grouped bulk-validation workers (worker_batch.php) against a batch.
# Usage: bash launch_workers_batch.sh <batch_id> <worker_count>
set -euo pipefail

BATCH_ID="${1:?Usage: bash launch_workers_batch.sh <batch_id> <worker_count>}"
WORKER_COUNT="${2:?Usage: bash launch_workers_batch.sh <batch_id> <worker_count>}"
DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PHP_BIN="/opt/lampp/bin/php"
LOG_DIR="$DIR/../storage/bulk_logs"
mkdir -p "$LOG_DIR"

echo "Launching $WORKER_COUNT domain-grouped workers for batch $BATCH_ID..."
for i in $(seq 1 "$WORKER_COUNT"); do
    "$PHP_BIN" "$DIR/worker_batch.php" --batch-id="$BATCH_ID" --worker-name="batch-worker-$i" \
        >> "$LOG_DIR/batch_${BATCH_ID}_batchworker_${i}.log" 2>&1 &
    echo "  batch-worker-$i started (pid $!)"
done

echo
echo "All $WORKER_COUNT domain-grouped workers launched in the background."
echo "Check progress:  php $DIR/status.php --batch-id=$BATCH_ID"
echo "Worker logs:     $LOG_DIR/batch_${BATCH_ID}_batchworker_*.log"
echo "Wait for all to finish: wait"
