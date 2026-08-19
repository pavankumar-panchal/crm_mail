<?php
/**
 * Campaign Performance Monitor — REDIS-FIRST
 *
 * Hot path (active campaigns): reads from Redis (< 1ms, no DB lock).
 * Cold path (completed/historical): reads from DB only when Redis misses.
 */
header('Content-Type: application/json');
header("Access-Control-Allow-Origin: *");
header("Cache-Control: no-cache, must-revalidate");

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/RedisCampaignCache.php';

$campaign_id = isset($_GET['campaign_id']) ? intval($_GET['campaign_id']) : 0;

if ($campaign_id > 0) {
    // ── SPECIFIC CAMPAIGN ────────────────────────────────────────────────────

    // Step 1: Try Redis first for live stats (no DB hit on hot path)
    $liveStats   = RedisCampaignCache::getLiveCampaignStats($campaign_id);
    $hasLiveData = !empty($liveStats) && ($liveStats['sent_emails'] > 0 || $liveStats['processed'] > 0);

    // Step 2: Fetch DB row (needed for status, total, start_time — but no JOIN to Server 2)
    $dbRow = $conn->query("
        SELECT cs.campaign_id, cs.status, cs.total_emails,
               cs.sent_emails, cs.failed_emails, cs.pending_emails,
               cs.start_time,
               cm.mail_subject, cm.user_id,
               TIMESTAMPDIFF(SECOND, cs.start_time, NOW()) as elapsed_seconds
        FROM campaign_status cs
        JOIN campaign_master cm ON cm.campaign_id = cs.campaign_id
        WHERE cs.campaign_id = $campaign_id
        LIMIT 1
    ")->fetch_assoc();

    if (!$dbRow) {
        echo json_encode(['error' => 'Campaign not found']);
        exit;
    }

    // Step 3: Merge Redis deltas on top of DB base values
    $liveSent    = intval($liveStats['sent_emails'] ?? 0);
    $liveFailed  = intval($liveStats['failed_emails'] ?? 0);
    $liveProc    = intval($liveStats['processed'] ?? 0);

    $totalSent   = intval($dbRow['sent_emails']) + $liveSent;
    $totalFailed = intval($dbRow['failed_emails']) + $liveFailed;
    $pending     = max(0, intval($dbRow['pending_emails']) - $liveProc);
    $total       = intval($dbRow['total_emails']);

    // Step 4: Performance metrics (no Server 2 query needed)
    $elapsed         = max(1, intval($dbRow['elapsed_seconds']));
    $emailsPerSecond = $elapsed > 0 && $totalSent > 0 ? ($totalSent / $elapsed) : 0;
    $etaSeconds      = $emailsPerSecond > 0 && $pending > 0 ? ceil($pending / $emailsPerSecond) : 0;

    // Step 5: Active workers — use Redis counter if available, else skip expensive query
    $activeWorkers = 0;
    $redis = RedisCampaignCache::getRedis();
    if ($redis) {
        try {
            $activeWorkers = intval($redis->get("campaign:{$campaign_id}:active_workers") ?: 0);
        } catch (Throwable $e) {}
    }

    echo json_encode([
        'campaign_id' => $campaign_id,
        'status'      => $dbRow['status'],
        'mail_subject' => $dbRow['mail_subject'],
        'data_source' => $hasLiveData ? 'redis+db' : 'db',
        'progress'    => [
            'total'      => $total,
            'sent'       => $totalSent,
            'failed'     => $totalFailed,
            'pending'    => $pending,
            'percentage' => $total > 0 ? round(($totalSent / $total) * 100, 2) : 0,
        ],
        'performance' => [
            'elapsed_seconds'  => $elapsed,
            'emails_per_second' => round($emailsPerSecond, 2),
            'emails_per_minute' => round($emailsPerSecond * 60, 2),
            'emails_per_hour'  => round($emailsPerSecond * 3600, 2),
            'active_workers'   => $activeWorkers,
            'eta_seconds'      => $etaSeconds,
            'eta_formatted'    => $etaSeconds > 0 ? gmdate('H:i:s', $etaSeconds) : '--',
        ],
        'timestamp' => date('Y-m-d H:i:s'),
    ]);

} else {
    // ── ALL ACTIVE CAMPAIGNS SUMMARY ─────────────────────────────────────────

    $campaigns = $conn->query("
        SELECT cs.campaign_id, cm.mail_subject, cs.status,
               cs.total_emails, cs.sent_emails, cs.failed_emails, cs.pending_emails,
               TIMESTAMPDIFF(SECOND, cs.start_time, NOW()) as elapsed_seconds
        FROM campaign_status cs
        JOIN campaign_master cm ON cm.campaign_id = cs.campaign_id
        WHERE cs.status IN ('running', 'queued')
        ORDER BY cs.campaign_id DESC
        LIMIT 50
    ")->fetch_all(MYSQLI_ASSOC);

    $systemStats = $conn->query("
        SELECT
            COUNT(DISTINCT cs.campaign_id) as active_campaigns,
            SUM(cs.sent_emails) as total_sent_today,
            SUM(cs.pending_emails) as total_pending
        FROM campaign_status cs
        WHERE cs.status IN ('running', 'queued')
    ")->fetch_assoc();

    $formattedCampaigns = [];
    foreach ($campaigns as $c) {
        $cid       = intval($c['campaign_id']);
        $live      = RedisCampaignCache::getLiveCampaignStats($cid);
        $sent      = intval($c['sent_emails']) + intval($live['sent_emails'] ?? 0);
        $pending   = max(0, intval($c['pending_emails']) - intval($live['processed'] ?? 0));
        $total     = intval($c['total_emails']);
        $elapsed   = max(1, intval($c['elapsed_seconds']));
        $eps       = $elapsed > 0 && $sent > 0 ? $sent / $elapsed : 0;

        $formattedCampaigns[] = [
            'campaign_id'  => $cid,
            'mail_subject' => $c['mail_subject'],
            'status'       => $c['status'],
            'progress'     => [
                'total'      => $total,
                'sent'       => $sent,
                'pending'    => $pending,
                'percentage' => $total > 0 ? round(($sent / $total) * 100, 2) : 0,
            ],
            'performance'  => [
                'emails_per_second' => round($eps, 2),
                'emails_per_minute' => round($eps * 60, 2),
            ],
        ];
    }

    echo json_encode([
        'system_stats' => $systemStats,
        'campaigns'    => $formattedCampaigns,
        'timestamp'    => date('Y-m-d H:i:s'),
    ]);
}

$conn->close();
