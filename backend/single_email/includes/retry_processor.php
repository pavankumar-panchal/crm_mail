<?php
/**
 * SMTP Retry Processor
 * ---------------------------------------------------------
 * Processes greylisted emails in smtp_retry_queue.
 * Run via cron every 15 minutes (installed in this environment's crontab):
 *
 *   * /15 * * * * /opt/lampp/bin/php /opt/lampp/htdocs/API_Email_validation/single_email1/single_email/includes/retry_processor.php >> /opt/lampp/htdocs/API_Email_validation/single_email1/single_email/storage/retry_processor.log 2>&1
 *
 * Logic:
 *   1. Fetch rows where final_status IS NULL and next_retry_at <= NOW()
 *   2. Re-run SMTP verification for each
 *   3. If still greylisted and attempts < 3 → reschedule (exponential backoff)
 *   4. If greylisted after 3 attempts → mark as unknown/mail_server_temporary_error (give up)
 *   5. Otherwise → store final_status and update emails table
 */

// CLI-only guard
if (PHP_SAPI !== 'cli' && !isset($_GET['cli_key'])) {
    http_response_code(403);
    exit('CLI only');
}

define('MAX_RETRIES', 3);
define('BATCH_SIZE', 50);

require_once __DIR__ . '/../config/db.php';
// Define guard BEFORE including processor so only functions are loaded (main block skipped)
define('SMTP_INCLUDE_ONLY', true);
require_once __DIR__ . '/single_email_processor.php';

function retry_log($msg)
{
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n";
}

// Ensure table exists
$conn->query("CREATE TABLE IF NOT EXISTS smtp_retry_queue (
    id             INT(11)      NOT NULL AUTO_INCREMENT,
    email_id       INT(11)      NOT NULL,
    email          VARCHAR(320) NOT NULL,
    domain         VARCHAR(255) NOT NULL,
    attempts       TINYINT      NOT NULL DEFAULT 0,
    next_retry_at  INT(11)      NOT NULL DEFAULT 0,
    final_status   VARCHAR(30)  DEFAULT NULL,
    final_response TEXT         DEFAULT NULL,
    created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_email (email),
    KEY idx_next_retry (next_retry_at, final_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$now = time();
$result = $conn->query(
    "SELECT id, email_id, email, domain, attempts
     FROM smtp_retry_queue
     WHERE final_status IS NULL AND next_retry_at <= $now
     ORDER BY next_retry_at ASC
     LIMIT " . BATCH_SIZE
);

if (!$result || $result->num_rows === 0) {
    retry_log('No emails to retry.');
    exit(0);
}

$processed = 0;
while ($row = $result->fetch_assoc()) {
    $queueId  = (int)$row['id'];
    $emailId  = (int)$row['email_id'];
    $email    = $row['email'];
    $domain   = $row['domain'];
    $attempts = (int)$row['attempts'];

    retry_log("Retrying: $email (attempt $attempts, email_id=$emailId)");

    // Give up after MAX_RETRIES
    if ($attempts >= MAX_RETRIES) {
        $conn->query("UPDATE smtp_retry_queue
                      SET final_status='unknown', final_response='Greylisted: max retries reached'
                      WHERE id=$queueId");
        // Also update emails table
        $conn->query("UPDATE emails SET validation_status='unknown',
                      validation_response='Greylisted: max retries reached', domain_processed=1
                      WHERE id=$emailId");
        retry_log("  → Give up after $attempts attempts. Marked unknown.");
        $processed++;
        continue;
    }

    // Re-run SMTP verification
    $smtpResult = smtp_verify($conn, $emailId);
    $verdict    = $smtpResult['validation_status'] ?? 'unknown';
    $response   = $smtpResult['validation_response'] ?? '';

    retry_log("  → Verdict: $verdict | " . substr($response, 0, 80));

    if ($verdict === 'greylisted') {
        // Still greylisted — exponential backoff: 10min, 30min, 60min
        $backoffs    = [600, 1800, 3600];
        $delay       = $backoffs[min($attempts, count($backoffs) - 1)];
        $nextRetry   = $now + $delay;
        $newAttempts = $attempts + 1;
        $conn->query("UPDATE smtp_retry_queue
                      SET attempts=$newAttempts, next_retry_at=$nextRetry
                      WHERE id=$queueId");
        retry_log("  → Still greylisted. Next retry in {$delay}s.");
    } else {
        // Final result — store and update emails table
        $finalStatus = $conn->real_escape_string($verdict);
        $finalResp   = $conn->real_escape_string(substr($response, 0, 500));
        $conn->query("UPDATE smtp_retry_queue
                      SET final_status='$finalStatus', final_response='$finalResp'
                      WHERE id=$queueId");
        retry_log("  → RESOLVED: $verdict");
    }

    $processed++;

    // Small sleep between SMTP calls to avoid hammering
    usleep(300000); // 0.3s
}

retry_log("Done. Processed $processed emails.");
exit(0);
