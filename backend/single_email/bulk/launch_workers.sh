#!/bin/bash
# Launch N parallel bulk-validation workers against a batch.
# Usage: bash launch_workers.sh <batch_id> <worker_count>
set -euo pipefail

BATCH_ID="${1:?Usage: bash launch_workers.sh <batch_id> <worker_count>}"
WORKER_COUNT="${2:?Usage: bash launch_workers.sh <batch_id> <worker_count>}"
DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PHP_BIN="/opt/lampp/bin/php"
LOG_DIR="$DIR/../storage/bulk_logs"
mkdir -p "$LOG_DIR"

echo "Launching $WORKER_COUNT workers for batch $BATCH_ID..."
for i in $(seq 1 "$WORKER_COUNT"); do
    "$PHP_BIN" "$DIR/worker.php" --batch-id="$BATCH_ID" --worker-name="worker-$i" \
        >> "$LOG_DIR/batch_${BATCH_ID}_worker_${i}.log" 2>&1 &
    echo "  worker-$i started (pid $!)"
done

echo
echo "All $WORKER_COUNT workers launched in the background."
echo "Check progress:  php $DIR/status.php --batch-id=$BATCH_ID"
echo "Worker logs:     $LOG_DIR/batch_${BATCH_ID}_worker_*.log"
echo "Wait for all to finish: wait"
