<?php
/**
 * sync_redis_to_db.php — Redis Campaign Stats → DB Sync
 *
 * Crontab (run every 30 seconds via two crontab entries):
 *   * * * * * /opt/lampp/bin/php /path/to/backend/cron/sync_redis_to_db.php
 *   * * * * * sleep 30 && /opt/lampp/bin/php /path/to/backend/cron/sync_redis_to_db.php
 *
 * This script batch-syncs Redis counters → MySQL campaign_status & smtp_accounts
 * WITHOUT holding row locks. Safe to run frequently.
 */
if (PHP_SAPI !== 'cli') exit(1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/RedisCampaignCache.php';

// Lock: prevent concurrent sync runs
$lockFile = sys_get_temp_dir() . '/redis_campaign_sync.lock';
$fp = @fopen($lockFile, 'c');
if (!$fp || !@flock($fp, LOCK_EX | LOCK_NB)) exit(0);
register_shutdown_function(function() use ($fp) {
    @flock($fp, LOCK_UN);
    @fclose($fp);
});

if ($conn->connect_error) exit(1);

// Flush campaign stats (sent/failed) from Redis → campaign_status table
RedisCampaignCache::flushStatsToDB($conn);

// Also mark completed campaigns (pending_emails = 0)
$checkQuery = $conn->query("
    SELECT campaign_id, sent_emails, total_emails, pending_emails
    FROM campaign_status
    WHERE status = 'running'
    AND pending_emails = 0
    AND (sent_emails + failed_emails) >= total_emails
    AND total_emails > 0
");
if ($checkQuery) {
    while ($row = $checkQuery->fetch_assoc()) {
        $cid = intval($row['campaign_id']);
        $conn->query("
            UPDATE campaign_status
            SET status = 'completed', end_time = NOW(), process_pid = NULL
            WHERE campaign_id = $cid AND status = 'running' AND pending_emails = 0
        ");
        // Clean up Redis keys for completed campaigns
        $redis = RedisCampaignCache::getRedis();
        if ($redis) {
            try {
                $redis->del("campaign:{$cid}:stats:sent");
                $redis->del("campaign:{$cid}:stats:failed");
                $redis->del("campaign:{$cid}:stats:processed");
                $redis->sRem("campaigns:active_sync", $cid);
            } catch (Throwable $e) {}
        }
    }
}

$conn->close();
exit(0);
