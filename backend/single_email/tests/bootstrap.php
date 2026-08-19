<?php
// Loads every function in single_email_processor.php WITHOUT running its HTTP-serving main block
// or the header/bearer-auth bootstrapping at the top of the file — same mechanism
// retry_processor.php uses to reuse this file's functions from a CLI context.
define('SMTP_INCLUDE_ONLY', true);
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/single_email_processor.php';
