<?php
/**
 * Publish campaign recipient messages to RabbitMQ.
 * Usage: php publish_campaign_messages.php <campaign_id>
 */

require_once __DIR__ . '/../vendor/autoload.php';

$rmqCfg = require __DIR__ . '/../config/rabbitmq.php';

use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;

if ($argc < 2) {
    echo "Usage: php publish_campaign_messages.php <campaign_id>\n";
    exit(1);
}

$campaign_id = intval($argv[1]);
if ($campaign_id <= 0) {
    echo "Invalid campaign_id\n";
    exit(1);
}

// Connect to Server 1 DB (campaign_master + recipients)
require_once __DIR__ . '/../config/db.php';
// $conn is already established in db.php


// Fetch campaign details to determine source
$campaignRow = $conn->query("SELECT import_batch_id, csv_list_id FROM campaign_master WHERE campaign_id = " . intval($campaign_id));
if (!$campaignRow || $campaignRow->num_rows === 0) {
    echo "Campaign not found\n";
    exit(1);
}
$campaign = $campaignRow->fetch_assoc();
$import_batch_id = $campaign['import_batch_id'];
$csv_list_id = intval($campaign['csv_list_id']);

// Build recipient list depending on campaign source
$recipients = [];
if ($import_batch_id) {
    $batch = $conn->real_escape_string($import_batch_id);
    $res = $conn->query("SELECT DISTINCT Emails as email, Name as name FROM imported_recipients WHERE import_batch_id = '$batch' AND is_active = 1 AND Emails IS NOT NULL AND Emails <> ''");
} elseif ($csv_list_id > 0) {
    $res = $conn->query("SELECT DISTINCT raw_emailid as email, NULL as name FROM emails WHERE domain_status = 1 AND csv_list_id = " . $csv_list_id . " AND raw_emailid IS NOT NULL AND raw_emailid <> ''");
} else {
    $res = $conn->query("SELECT DISTINCT raw_emailid as email, NULL as name FROM emails WHERE domain_status = 1 AND raw_emailid IS NOT NULL AND raw_emailid <> ''");
}

if ($res) {
    while ($row = $res->fetch_assoc()) {
        $recipients[] = $row;
    }
} else {
    echo "Failed to fetch recipients: " . $conn->error . "\n";
    exit(1);
}

if (count($recipients) === 0) {
    echo "No recipients found for campaign $campaign_id\n";
    exit(0);
}

// Connect to RabbitMQ
try {
    $connR = new AMQPStreamConnection($rmqCfg['host'], $rmqCfg['port'], $rmqCfg['user'], $rmqCfg['pass']);
    $channel = $connR->channel();
    $queue = $rmqCfg['queue'] ?? 'campaign_queue';
    $channel->queue_declare($queue, false, true, false, false);
} catch (Exception $e) {
    echo "RabbitMQ connect failed: " . $e->getMessage() . "\n";
    exit(1);
}

echo "Publishing " . count($recipients) . " messages to queue '$queue'...\n";

$published = 0;
foreach ($recipients as $r) {
    $payload = [
        'campaign_id' => $campaign_id,
        'email' => $r['email'],
        'name' => $r['name'] ?? ''
    ];
    $msg = new AMQPMessage(json_encode($payload), ['delivery_mode' => 2]); // persistent
    $channel->basic_publish($msg, '', $queue);
    $published++;
}

$channel->close();
$connR->close();

echo "Published $published messages.\n";

// Close DB
$conn->close();

exit(0);
