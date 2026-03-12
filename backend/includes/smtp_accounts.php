<?php

require_once __DIR__ . '/session_config.php';
require_once __DIR__ . '/security_helpers.php';

// CRITICAL: ONLY load Server 2 (CRM) database - smtp_servers, smtp_accounts, smtp_usage are ONLY on Server 2
require_once __DIR__ . '/../config/db_campaign.php';
require_once __DIR__ . '/user_filtering.php';
require_once __DIR__ . '/auth_helper.php';

// Use Server 2 (Campaign DB) connection for ALL SMTP account operations
$conn = $conn_heavy;

// Set security headers
setSecurityHeaders();

// Handle CORS securely
handleCors();

// Require authentication
$currentUser = requireAuth();

header('Content-Type: application/json');

// Lightweight SMTP connect/auth check (RSET abort) to validate credentials without sending mail
function smtpNoSendCheck(string $host, $port, string $encryption, string $username, string $password): array {
    $timeout = 8;
    $port = (int)$port;
    if ($port <= 0 || $port > 65535) return ['DEAD', 'Invalid port'];

    $remote = $host;
    if (strtolower($encryption) === 'ssl') $remote = 'ssl://' . $host;

    $errno = 0; $errstr = '';
    $sock = @fsockopen($remote, $port, $errno, $errstr, $timeout);
    if (!$sock) return ['DEAD', "Connection failed: $errstr (errno:$errno)"];
    stream_set_timeout($sock, $timeout);

    $read = function() use ($sock) {
        $line = @fgets($sock, 1024);
        return $line !== false ? trim($line) : '';
    };
    $send = function(string $cmd) use ($sock) {
        @fwrite($sock, $cmd . "\r\n");
    };
    $expect = function(array $codes) use ($read) {
        $r = $read();
        foreach ($codes as $c) {
            if (strpos($r, $c) === 0) return $r;
        }
        return false;
    };

    // 220
    if ($expect(['220']) === false) { fclose($sock); return ['BLOCKED', 'No SMTP banner']; }

    // EHLO
    $send('EHLO localhost');
    $ehlo = '';
    while (true) {
        $ln = $read();
        if ($ln === '') break;
        $ehlo .= $ln . "\n";
        if (strpos($ln, '250 ') === 0) break;
    }

    // STARTTLS if required
    if (strtolower($encryption) === 'tls' && stripos($ehlo, 'STARTTLS') !== false) {
        $send('STARTTLS');
        if ($expect(['220']) === false) { fclose($sock); return ['BLOCKED', 'STARTTLS failed']; }
        if (!stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) { fclose($sock); return ['BLOCKED', 'TLS handshake failed']; }
        // Re-EHLO
        $send('EHLO localhost');
        while (true) { $ln = $read(); if ($ln === '' || strpos($ln, '250 ') === 0) break; }
    }

    // AUTH LOGIN
    $send('AUTH LOGIN');
    if ($expect(['334']) === false) { fclose($sock); return ['BLOCKED', 'AUTH LOGIN not supported']; }

    $send(base64_encode($username));
    if ($expect(['334']) === false) { fclose($sock); return ['AUTH FAILED', 'Username rejected']; }

    $send(base64_encode($password));
    if ($expect(['235']) === false) { fclose($sock); return ['AUTH FAILED', 'Password rejected']; }

    // MAIL FROM / RCPT / DATA then RSET abort
    $send('MAIL FROM:<' . $username . '>');
    if ($expect(['250']) === false) { $send('RSET'); $send('QUIT'); fclose($sock); return ['BLOCKED', 'MAIL FROM rejected']; }

    // Use a safe RCPT to self or a known address; server may accept
    $send('RCPT TO:<postmaster@' . $host . '>');
    if ($expect(['250','251']) === false) { $send('RSET'); $send('QUIT'); fclose($sock); return ['BLOCKED', 'RCPT TO rejected']; }

    $send('DATA');
    if ($expect(['354']) === false) { $send('RSET'); $send('QUIT'); fclose($sock); return ['BLOCKED', 'DATA rejected']; }

    // Minimal headers then abort
    $send('From: ' . $username);
    $send('To: postmaster@' . $host);
    $send('Subject: SMTP Health Check');
    $send('Date: ' . date('r'));
    $send('');
    $send('RSET');
    $send('QUIT');
    fclose($sock);
    return ['ACTIVE', 'SMTP auth and send path ok (aborted with RSET)'];
}

$method = $_SERVER['REQUEST_METHOD'];

// Don't validate smtp_server_id yet - it will be validated in each method handler
$smtp_server_id = isset($_GET['smtp_server_id']) ? (int)$_GET['smtp_server_id'] : 0;

function getJsonInput() {
    return getValidatedJsonInput();
}

// Handle preflight OPTIONS request
if ($method === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// Add new account to a server
if ($method === 'POST') {
    try {
        // Validate smtp_server_id
        $smtp_server_id = validateInteger($smtp_server_id, 1);
        
        $data = getJsonInput();
        if (!$data) {
            throw new InvalidArgumentException('Invalid JSON input');
        }
        
        $email = validateEmail($data['email'] ?? '');
        $password = sanitizeString($data['password'] ?? '', 500);
        if ($email === '' || $password === '') {
            throw new InvalidArgumentException('Email and password required.');
        }
        
        $from_name = sanitizeString($data['from_name'] ?? '', 255);
        $daily_limit = validateInteger($data['daily_limit'] ?? 500, 0, 1000000);
        $hourly_limit = validateInteger($data['hourly_limit'] ?? 50, 0, 1000000);
        $is_active = validateBoolean($data['is_active'] ?? 1);
        
        // Get current user ID
        $user_id = $currentUser['id'];

        // Fetch smtp server details for validation
        $srvStmt = $conn->prepare("SELECT host, port, encryption, is_active FROM smtp_servers WHERE id = ? LIMIT 1");
        $srvStmt->bind_param('i', $smtp_server_id);
        $srvStmt->execute();
        $srvRes = $srvStmt->get_result();
        if (!$srvRes || $srvRes->num_rows === 0) {
            throw new InvalidArgumentException('SMTP server not found');
        }
        $srv = $srvRes->fetch_assoc();
        $srvStmt->close();

        // Run lightweight SMTP check before inserting to provide immediate feedback
        $check = smtpNoSendCheck($srv['host'], $srv['port'], $srv['encryption'], $email, $password);
        // If check not ACTIVE, return failure with reason and do not store by default
        if ($check[0] !== 'ACTIVE') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'SMTP validation failed', 'status' => $check[0], 'info' => $check[1]]);
            exit;
        }

        $stmt = $conn->prepare("INSERT INTO smtp_accounts (smtp_server_id, email, from_name, password, daily_limit, hourly_limit, is_active, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("isssiiii", $smtp_server_id, $email, $from_name, $password, $daily_limit, $hourly_limit, $is_active, $user_id);
        
        if ($stmt->execute()) {
            echo json_encode(['success' => true, 'message' => 'Account added and validated.', 'check_status' => $check[0], 'check_info' => $check[1]]);
        } else {
            throw new Exception('Error: ' . $stmt->error);
        }
        $stmt->close();
    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        logSecurityEvent('SMTP account creation failed', ['error' => $e->getMessage()]);
    }
    exit;
}

// Update an existing account
if ($method === 'PUT') {
    try {
        // Validate smtp_server_id
        $smtp_server_id = validateInteger($smtp_server_id, 1);
        
        $data = getJsonInput();
        if (!$data) {
            throw new InvalidArgumentException('Invalid JSON input');
        }
        
        // Log the incoming data for debugging
        error_log("PUT request data: " . json_encode($data));
        error_log("smtp_server_id: $smtp_server_id, account_id from GET: " . ($_GET['account_id'] ?? 'NOT SET'));
        
        $account_id = validateInteger($_GET['account_id'] ?? 0, 1);
        $email = validateEmail($data['email'] ?? '');
        $password = sanitizeString($data['password'] ?? '', 500);
        
        if ($email === '') {
            throw new InvalidArgumentException('Email is required.');
        }
        
        $from_name = sanitizeString($data['from_name'] ?? '', 255);
        $daily_limit = validateInteger($data['daily_limit'] ?? 500, 0, 1000000);
        $hourly_limit = validateInteger($data['hourly_limit'] ?? 50, 0, 1000000);
        $is_active = validateBoolean($data['is_active'] ?? 1);
        
        // Check if user has permission to update this account
        $isAdmin = isAuthenticatedAdmin();
        $user_id = $currentUser['id'];
        
        error_log("Update account - isAdmin: " . ($isAdmin ? 'YES' : 'NO') . ", user_id: $user_id, account_id: $account_id, smtp_server_id: $smtp_server_id");

        // If password is provided, update it; otherwise keep the existing one
        if (!empty($password)) {
            // Validate new credentials before applying update
            $srvStmt = $conn->prepare("SELECT host, port, encryption FROM smtp_servers WHERE id = ? LIMIT 1");
            $srvStmt->bind_param('i', $smtp_server_id);
            $srvStmt->execute();
            $srvRes = $srvStmt->get_result();
            if (!$srvRes || $srvRes->num_rows === 0) {
                throw new InvalidArgumentException('SMTP server not found');
            }
            $srv = $srvRes->fetch_assoc();
            $srvStmt->close();

            $check = smtpNoSendCheck($srv['host'], $srv['port'], $srv['encryption'], $email, $password);
            if ($check[0] !== 'ACTIVE') {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'SMTP validation failed', 'status' => $check[0], 'info' => $check[1]]);
                exit;
            }

            if ($isAdmin) {
                $stmt = $conn->prepare("UPDATE smtp_accounts SET email = ?, from_name = ?, password = ?, daily_limit = ?, hourly_limit = ?, is_active = ? WHERE id = ? AND smtp_server_id = ?");
                $stmt->bind_param("sssiiiii", $email, $from_name, $password, $daily_limit, $hourly_limit, $is_active, $account_id, $smtp_server_id);
            } else {
                $stmt = $conn->prepare("UPDATE smtp_accounts SET email = ?, from_name = ?, password = ?, daily_limit = ?, hourly_limit = ?, is_active = ? WHERE id = ? AND smtp_server_id = ? AND user_id = ?");
                $stmt->bind_param("sssiiiiii", $email, $from_name, $password, $daily_limit, $hourly_limit, $is_active, $account_id, $smtp_server_id, $user_id);
            }
        } else {
            if ($isAdmin) {
                $stmt = $conn->prepare("UPDATE smtp_accounts SET email = ?, from_name = ?, daily_limit = ?, hourly_limit = ?, is_active = ? WHERE id = ? AND smtp_server_id = ?");
                $stmt->bind_param("ssiiiii", $email, $from_name, $daily_limit, $hourly_limit, $is_active, $account_id, $smtp_server_id);
            } else {
                $stmt = $conn->prepare("UPDATE smtp_accounts SET email = ?, from_name = ?, daily_limit = ?, hourly_limit = ?, is_active = ? WHERE id = ? AND smtp_server_id = ? AND user_id = ?");
                $stmt->bind_param("ssiiiiii", $email, $from_name, $daily_limit, $hourly_limit, $is_active, $account_id, $smtp_server_id, $user_id);
            }
        }
        
        if (!$stmt->execute()) {
            throw new Exception('Update failed: ' . $stmt->error);
        }
        
        // Success even if no rows were changed (already up to date)
        echo json_encode(['success' => true, 'message' => 'Account updated successfully.']);
        $stmt->close();
    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        logSecurityEvent('SMTP account update failed', ['error' => $e->getMessage()]);
    }
    exit;
}

// Delete an account from a server
if ($method === 'DELETE') {
    try {
        // Validate smtp_server_id
        $smtp_server_id = validateInteger($smtp_server_id, 1);
        
        $account_id = validateInteger($_GET['account_id'] ?? 0, 1);
        
        // Check if user has permission to delete this account
        $isAdmin = isAuthenticatedAdmin();
        $user_id = $currentUser['id'];
        
        if ($isAdmin) {
            $stmt = $conn->prepare("DELETE FROM smtp_accounts WHERE id = ? AND smtp_server_id = ?");
            $stmt->bind_param("ii", $account_id, $smtp_server_id);
        } else {
            $stmt = $conn->prepare("DELETE FROM smtp_accounts WHERE id = ? AND smtp_server_id = ? AND user_id = ?");
            $stmt->bind_param("iii", $account_id, $smtp_server_id, $user_id);
        }
        
        if (!$stmt->execute()) {
            throw new Exception('Delete failed: ' . $stmt->error);
        }
        
        if ($stmt->affected_rows === 0) {
            throw new Exception('Account not found or already deleted.');
        }
        
        echo json_encode(['success' => true, 'message' => 'Account deleted.']);
        $stmt->close();
    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        logSecurityEvent('SMTP account deletion failed', ['error' => $e->getMessage()]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
exit;