<?php
/**
 * Browser-triggerable email validation, backed by the single_email service.
 *
 * POST /api/validate_emails            -> submits a batch, returns immediately (does not
 *                                          block waiting for SMTP checks to finish — those
 *                                          can take minutes for a large batch).
 * GET  /api/validate_emails?batch_id=N -> live progress for that batch; once single_email
 *                                          reports it complete, this call ALSO performs the
 *                                          writeback into MailPilot's emails table +
 *                                          email_validation_results (idempotent — safe to
 *                                          call again after completion, results are
 *                                          upserted by re-matching on raw_emailid each time,
 *                                          not accumulated). The frontend is expected to
 *                                          poll this the same way it already polls
 *                                          includes/progress.php for CSV import progress.
 *
 * Non-admin users only ever submit/see their own emails (getUserFilterAnd()) — the
 * single_email side has no concept of MailPilot's users, so that scoping happens here.
 */

error_reporting(E_ALL);
ini_set('display_errors', 0);
set_time_limit(30); // this endpoint itself must return fast; see docblock above

require_once __DIR__ . '/../includes/session_config.php';
require_once __DIR__ . '/../includes/security_helpers.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth_helper.php';
require_once __DIR__ . '/../includes/user_filtering.php';
require_once __DIR__ . '/../includes/single_email_bulk_helpers.php';

setSecurityHeaders();
handleCors();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

header('Content-Type: application/json');

$currentUser = getAuthenticatedUser();
if (!$currentUser) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized. Please log in.']);
    exit;
}

$singleEmailConfig = require __DIR__ . '/../config/single_email_api.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $batchSize = isset($input['batch_size']) ? max(1, min(5000, intval($input['batch_size']))) : 500;

    $userFilter = getUserFilterAnd();
    $submit = single_email_submit_batch($conn, $singleEmailConfig, null, $batchSize, $userFilter);

    if ($submit['error']) {
        http_response_code(502);
        echo json_encode(['success' => false, 'message' => 'Failed to submit to validation service: ' . $submit['error']]);
        exit;
    }
    if ($submit['total_queued'] === 0) {
        echo json_encode(['success' => true, 'batch_id' => null, 'total_queued' => 0, 'message' => 'No unvalidated emails found.']);
        exit;
    }

    echo json_encode([
        'success' => true,
        'batch_id' => $submit['batch_id'],
        'total_queued' => $submit['total_queued'],
        'workers_launched' => $submit['workers_launched'],
        'message' => "Queued {$submit['total_queued']} email(s) for validation.",
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $batchId = isset($_GET['batch_id']) ? intval($_GET['batch_id']) : 0;
    if ($batchId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'batch_id is required']);
        exit;
    }

    [$statusResp, $statusErr] = single_email_batch_status($singleEmailConfig, $batchId);
    if ($statusErr) {
        http_response_code(502);
        echo json_encode(['success' => false, 'message' => 'Failed to check validation status: ' . $statusErr]);
        exit;
    }

    $pct = $statusResp['percent_complete'] ?? 0;
    $isComplete = (($statusResp['remaining'] ?? 1) <= 0 && $pct >= 100);

    $written = null;
    if ($isComplete) {
        $written = single_email_writeback_batch($conn, $singleEmailConfig, $batchId);
    }

    echo json_encode([
        'success' => true,
        'batch_id' => $batchId,
        'total' => $statusResp['total'] ?? 0,
        'completed' => $statusResp['completed'] ?? 0,
        'percent_complete' => $pct,
        'valid' => $statusResp['valid'] ?? 0,
        'invalid' => $statusResp['invalid'] ?? 0,
        'other' => $statusResp['other'] ?? 0,
        'is_complete' => $isComplete,
        'written_back' => $written,
    ]);
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'message' => 'Method not allowed']);
