<?php
/**
 * SMTP Worker IP Pool
 * -------------------
 * Add your outbound server IPs here.
 * The validator assigns a consistent IP per domain (same domain → same sender IP)
 * so greylisting servers can recognise our sender across retries.
 *
 * To use a single IP (current setup), leave only one entry.
 * To use multiple IPs (rotate across VPS), add each server's public IP.
 *
 * Format: plain IPv4 string, no port.
 *
 * IMPORTANT: Each IP must have a valid PTR (reverse DNS) record and ideally
 * a matching HELO/EHLO hostname for best deliverability and anti-spam trust.
 */
return [
    // 'YOUR_SERVER_IP_1',  // e.g. '203.0.113.10'
    // 'YOUR_SERVER_IP_2',  // VPS 2
    // 'YOUR_SERVER_IP_3',  // VPS 3
    // Leave empty array [] to let OS choose (current default behaviour)
];
