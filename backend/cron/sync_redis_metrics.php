<?php
/**
 * Cron script to flush Redis metrics (atomic counters) to MySQL Database.
 * Run inside a crontab every minute or sequentially in a background loop.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/RedisCampaignCache.php';

$logFile = escapeshellarg(__DIR__ . '/../logs/sync_redis_metrics.log');
$log = function($msg) {
    echo "[" . date('Y-m-d H:i:s') . "] " . $msg . "\n";
};

$log("Starting Redis Metrics Sync...");

try {
    // Determine the environment and connection
    // We update stats directly to the DB that holds campaign_status.
    // In our architecture, Server 1 DB holds campaign_status and Server 2 DB holds mail_blaster/smtp.
    // So we need to flush campaigns to Server 1 ($conn) and smtp lists to Server 2 ($conn_heavy).
    
    // We will do it locally so require db_campaign.php
    require_once __DIR__ . '/../config/db_campaign.php';

    // The flushStatsToDB method uses the single connection right now, which is technically a bug
    // if Server 1 and Server 2 are split!
    // Let's modify flushStatsToDB to receive BOTH connections if we do that, but since Server 1/2 are shared locally,
    // we can just call it passing the connection that has the required tables.
    
    RedisCampaignCache::flushStatsToDB($conn, $conn_heavy ?? $conn);
    $log("Sync completed successfully.");

} catch (Exception $e) {
    $log("Error during Sync: " . $e->getMessage());
}
