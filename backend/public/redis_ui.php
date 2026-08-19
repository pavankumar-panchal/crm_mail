<?php
/**
 * Redis Queue Health Monitor
 * Displays live statistics of the email validation queue.
 */
header('Content-Type: text/html');
header('Cache-Control: no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

$redisConfig = require __DIR__ . '/../config/redis.php';

try {
    if (!class_exists('Redis')) {
        throw new Exception("Redis extension not installed.");
    }
    
    $redis = new Redis();
    $timeout = isset($redisConfig['timeout']) ? $redisConfig['timeout'] : 2.0;
    
    if (!$redis->connect($redisConfig['host'], $redisConfig['port'], $timeout)) {
        throw new Exception("Could not connect to Redis at {$redisConfig['host']}:{$redisConfig['port']}");
    }
    
    if (!empty($redisConfig['password'])) {
        $redis->auth($redisConfig['password']);
    }
    
    // Select DB 2 (High Priority Queue)
    $redis->select(2);
    
    $queueLength = $redis->lLen('email:queue:smtp_validation');
    $processingKeys = $redis->keys('jobs:processing:*');
    $processingCount = count($processingKeys);
    
    // Check master campaign queues
    $redis->select(0); // Assuming campaign cache is DB 0
    $campKeys = $redis->keys('campaign:*:stats');
    
    // We'll just focus on SMTP validation
    $redis->select(2);
    
} catch (Exception $e) {
    die("<h1>Redis Connection Error</h1><p>" . htmlspecialchars($e->getMessage()) . "</p>");
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MailPilot Redis Queue Monitor</title>
    <meta http-equiv="refresh" content="2"> <!-- Auto refresh every 2s -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
    <style>
        body {
            font-family: 'Inter', sans-serif;
            background-color: #f3f4f6;
            color: #111827;
            padding: 40px;
            display: flex;
            flex-direction: column;
            align-items: center;
        }
        .monitor-card {
            background: white;
            padding: 30px;
            border-radius: 12px;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
            width: 100%;
            max-width: 600px;
            text-align: center;
        }
        .title {
            font-size: 24px;
            font-weight: 700;
            color: #1f2937;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
        }
        .status-dot {
            width: 12px;
            height: 12px;
            background-color: #10b981;
            border-radius: 50%;
            animation: pulse 2s infinite;
        }
        @keyframes pulse {
            0% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7); }
            70% { box-shadow: 0 0 0 10px rgba(16, 185, 129, 0); }
            100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
        }
        .stats-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-top: 20px;
        }
        .stat-box {
            background: #f9fafb;
            padding: 20px;
            border-radius: 8px;
            border: 1px solid #e5e7eb;
        }
        .stat-value {
            font-size: 36px;
            font-weight: 700;
            color: #4f46e5;
        }
        .stat-value.active { color: #f59e0b; }
        .stat-label {
            font-size: 14px;
            color: #6b7280;
            margin-top: 5px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            font-weight: 600;
        }
        .footer {
            margin-top: 20px;
            font-size: 12px;
            color: #9ca3af;
        }
        .progress-bar-container {
            width: 100%;
            height: 8px;
            background: #e5e7eb;
            border-radius: 4px;
            margin-top: 30px;
            overflow: hidden;
        }
        .progress-bar {
            height: 100%;
            background: #4f46e5;
            width: <?php echo $queueLength > 0 ? '100%' : '0%'; ?>;
            animation: <?php echo $queueLength > 0 ? 'indeterminate 2s infinite linear' : 'none'; ?>;
        }
        @keyframes indeterminate {
            0% { transform: translateX(-100%); }
            100% { transform: translateX(100%); }
        }
    </style>
</head>
<body>

<div class="monitor-card">
    <div class="title">
        <div class="status-dot"></div>
        MailPilot Redis Memory Live
    </div>
    <p style="color: #6b7280; font-size: 14px; margin-bottom: 20px;">
        Auto-refreshing every 2 seconds via direct memory access.
    </p>

    <div class="stats-grid">
        <div class="stat-box">
            <div class="stat-value"><?php echo number_format($queueLength); ?></div>
            <div class="stat-label">Emails Pending in Queue</div>
        </div>
        <div class="stat-box">
            <div class="stat-value active"><?php echo number_format($processingCount); ?></div>
            <div class="stat-label">Batches Being Processed Now</div>
        </div>
    </div>

    <div class="progress-bar-container">
        <div class="progress-bar"></div>
    </div>

    <div class="footer">
        Memory Snapshot: <?php echo date('H:i:s'); ?> | Server Worker ID: <?php echo $queueLength > 0 ? 'Processing...' : 'Idle'; ?>
    </div>
</div>

</body>
</html>
