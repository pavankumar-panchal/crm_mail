-- phpMyAdmin SQL Dump
-- version 5.2.3
-- https://www.phpmyadmin.net/
--
-- Host: localhost:3306
-- Generation Time: Aug 12, 2026 at 03:15 AM
-- Server version: 5.5.68-MariaDB
-- PHP Version: 8.4.22

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `email_id`
--

-- --------------------------------------------------------

--
-- Table structure for table `bounced_emails`
--

CREATE TABLE `bounced_emails` (
  `id` int(11) NOT NULL,
  `email` varchar(255) DEFAULT NULL,
  `reason` text,
  `source` varchar(255) DEFAULT NULL,
  `processed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `campaign_distribution`
--

CREATE TABLE `campaign_distribution` (
  `id` int(11) NOT NULL,
  `campaign_id` bigint(20) UNSIGNED NOT NULL,
  `smtp_id` int(11) NOT NULL,
  `percentage` decimal(5,2) NOT NULL,
  `sent_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `campaign_master`
--

CREATE TABLE `campaign_master` (
  `campaign_id` bigint(20) UNSIGNED NOT NULL,
  `csv_list_id` int(11) DEFAULT NULL,
  `import_batch_id` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Links to imported_recipients batch',
  `template_id` int(11) DEFAULT NULL,
  `description` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mail_subject` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mail_body` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `attachment_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `send_as_html` tinyint(1) NOT NULL DEFAULT '0',
  `images_paths` text COLLATE utf8mb4_unicode_ci,
  `user_id` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Triggers `campaign_master`
--
DELIMITER $$
CREATE TRIGGER `trg_campaign_master_set_created` BEFORE INSERT ON `campaign_master` FOR EACH ROW BEGIN
  IF NEW.created_at IS NULL THEN
    SET NEW.created_at = NOW();
  END IF;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `campaign_status`
--

CREATE TABLE `campaign_status` (
  `id` int(11) NOT NULL,
  `campaign_id` bigint(20) UNSIGNED NOT NULL,
  `total_emails` int(11) DEFAULT '0',
  `pending_emails` int(11) DEFAULT '0',
  `sent_emails` int(11) DEFAULT '0',
  `failed_emails` int(11) DEFAULT '0',
  `status` enum('pending','running','paused','completed','failed') DEFAULT 'pending',
  `process_pid` int(11) DEFAULT NULL,
  `start_time` datetime DEFAULT NULL,
  `end_time` datetime DEFAULT NULL,
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `csv_list`
--

CREATE TABLE `csv_list` (
  `id` int(10) UNSIGNED NOT NULL,
  `list_name` varchar(100) NOT NULL,
  `file_name` varchar(150) NOT NULL,
  `total_emails` int(10) UNSIGNED DEFAULT '0',
  `valid_count` int(10) UNSIGNED DEFAULT '0',
  `invalid_count` int(10) UNSIGNED DEFAULT '0',
  `status` enum('pending','running','completed') DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `emails`
--

CREATE TABLE `emails` (
  `id` int(11) NOT NULL,
  `raw_emailid` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sp_account` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sp_domain` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `domain_verified` tinyint(1) DEFAULT '0',
  `domain_status` tinyint(1) DEFAULT '0',
  `validation_response` text COLLATE utf8mb4_unicode_ci,
  `domain_processed` tinyint(1) DEFAULT '0',
  `csv_list_id` int(10) UNSIGNED DEFAULT NULL,
  `validation_status` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `worker_id` tinyint(3) UNSIGNED DEFAULT NULL,
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `email_processing_logs`
--

CREATE TABLE `email_processing_logs` (
  `id` int(11) NOT NULL,
  `smtp_server_id` int(11) DEFAULT NULL,
  `processed_count` int(11) DEFAULT NULL,
  `unsubscribes_count` int(11) DEFAULT NULL,
  `bounces_count` int(11) DEFAULT NULL,
  `processed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `exclude_accounts`
--

CREATE TABLE `exclude_accounts` (
  `id` int(11) NOT NULL,
  `account` varchar(255) NOT NULL,
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `exclude_domains`
--

CREATE TABLE `exclude_domains` (
  `id` int(11) NOT NULL,
  `domain` varchar(255) NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `imported_recipients`
--

CREATE TABLE `imported_recipients` (
  `id` int(11) NOT NULL,
  `SlNo` int(11) DEFAULT NULL,
  `import_batch_id` varchar(50) NOT NULL COMMENT 'Unique ID for each Excel import',
  `CustomerID` varchar(255) DEFAULT NULL,
  `Emails` varchar(255) NOT NULL,
  `BilledName` varchar(255) DEFAULT NULL,
  `Company` varchar(255) DEFAULT NULL,
  `ContactPerson` varchar(255) DEFAULT NULL,
  `Group Name` varchar(255) DEFAULT NULL,
  `Phone` varchar(255) DEFAULT NULL,
  `Cell` varchar(255) DEFAULT NULL,
  `Region` varchar(255) DEFAULT NULL,
  `Branch` varchar(255) DEFAULT NULL,
  `Type` varchar(255) DEFAULT NULL,
  `Category` varchar(255) DEFAULT NULL,
  `ProductGroup` varchar(255) DEFAULT NULL,
  `LastProduct` varchar(255) DEFAULT NULL,
  `UsageType` varchar(255) DEFAULT NULL,
  `LastYear` varchar(100) DEFAULT NULL,
  `LastLicenses` varchar(100) DEFAULT NULL,
  `LastRegDate` varchar(100) DEFAULT NULL,
  `DealerName` varchar(255) DEFAULT NULL,
  `DealerEmail` varchar(255) DEFAULT NULL,
  `DealerCell` varchar(255) DEFAULT NULL,
  `Amount` varchar(255) DEFAULT NULL,
  `Price` varchar(50) DEFAULT NULL,
  `Tax` varchar(50) DEFAULT NULL,
  `NetPrice` varchar(50) DEFAULT NULL,
  `Edition` varchar(255) DEFAULT NULL,
  `Days` varchar(255) DEFAULT NULL,
  `BillNumber` varchar(100) DEFAULT NULL,
  `BillDate` varchar(255) DEFAULT NULL,
  `ExecutiveName` varchar(255) DEFAULT NULL,
  `ExecutiveContact` varchar(50) DEFAULT NULL,
  `Address` text,
  `Place` varchar(255) DEFAULT NULL,
  `Pincode` varchar(20) DEFAULT NULL,
  `District` varchar(255) DEFAULT NULL,
  `State` varchar(255) DEFAULT NULL,
  `extra_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin COMMENT 'Store any additional Excel columns as JSON',
  `import_filename` varchar(255) DEFAULT NULL,
  `source_file_type` enum('invoice','customer','other') DEFAULT 'other',
  `imported_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `is_active` tinyint(1) DEFAULT '1',
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `mail_blaster`
--

CREATE TABLE `mail_blaster` (
  `id` int(11) NOT NULL,
  `campaign_id` bigint(20) UNSIGNED NOT NULL,
  `smtp_account_id` int(11) DEFAULT NULL,
  `smtp_email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `to_mail` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `csv_list_id` int(10) UNSIGNED DEFAULT NULL,
  `reply_to` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `smtpid` int(11) NOT NULL,
  `delivery_date` date NOT NULL,
  `delivery_time` time NOT NULL,
  `status` enum('pending','success','failed') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `error_message` text COLLATE utf8mb4_unicode_ci,
  `sent_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `attempt_count` int(11) DEFAULT '0',
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `mail_blaster_attempts`
--

CREATE TABLE `mail_blaster_attempts` (
  `id` int(10) UNSIGNED NOT NULL,
  `campaign_id` int(11) NOT NULL,
  `to_mail` varchar(320) NOT NULL,
  `server_id` int(11) NOT NULL,
  `smtpid` int(11) DEFAULT NULL,
  `status` enum('success','failed','pending') DEFAULT 'failed',
  `error_message` varchar(500) DEFAULT NULL,
  `attempt_no` int(11) NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL,
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `mail_templates`
--

CREATE TABLE `mail_templates` (
  `template_id` int(11) NOT NULL,
  `template_name` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `template_description` text COLLATE utf8mb4_unicode_ci,
  `template_html` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `merge_fields` text COLLATE utf8mb4_unicode_ci COMMENT 'JSON array of available merge fields like ["Amount", "Days", "BilledName"]',
  `is_active` tinyint(1) DEFAULT '1',
  `created_at` datetime DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `processed_emails`
--

CREATE TABLE `processed_emails` (
  `id` int(11) NOT NULL,
  `smtp_server_id` int(11) DEFAULT NULL,
  `from_email` varchar(255) DEFAULT NULL,
  `from_name` varchar(255) DEFAULT NULL,
  `subject` text,
  `body` longtext,
  `headers` text,
  `is_unsubscribe` tinyint(1) DEFAULT '0',
  `is_bounce` tinyint(1) DEFAULT '0',
  `bounce_reason` varchar(255) DEFAULT NULL,
  `unsubscribe_method` varchar(255) DEFAULT NULL,
  `date_received` datetime DEFAULT NULL,
  `uid` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `seen` tinyint(1) DEFAULT '0',
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `smtp_accounts`
--

CREATE TABLE `smtp_accounts` (
  `id` int(11) NOT NULL,
  `smtp_server_id` int(11) NOT NULL,
  `email` varchar(100) NOT NULL,
  `from_name` varchar(255) DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `daily_limit` int(11) DEFAULT '500',
  `hourly_limit` int(11) DEFAULT '100',
  `hour_started_at` datetime DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT '1',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `sent_today` int(11) NOT NULL DEFAULT '0',
  `total_sent` int(11) NOT NULL DEFAULT '0',
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `smtp_health`
--

CREATE TABLE `smtp_health` (
  `smtp_id` int(11) NOT NULL,
  `health` enum('healthy','degraded','suspended') DEFAULT 'healthy',
  `consecutive_failures` int(11) DEFAULT '0',
  `last_success_at` datetime DEFAULT NULL,
  `last_failure_at` datetime DEFAULT NULL,
  `suspend_until` datetime DEFAULT NULL,
  `last_error_type` varchar(50) DEFAULT NULL,
  `last_error_message` text,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `smtp_rotation`
--

CREATE TABLE `smtp_rotation` (
  `id` int(11) NOT NULL,
  `last_smtp_index` int(11) NOT NULL DEFAULT '0',
  `last_smtp_id` int(11) DEFAULT NULL,
  `total_smtp_count` int(11) NOT NULL DEFAULT '0',
  `last_updated` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `smtp_servers`
--

CREATE TABLE `smtp_servers` (
  `id` int(11) NOT NULL,
  `name` varchar(50) NOT NULL,
  `host` varchar(100) NOT NULL,
  `port` int(11) NOT NULL,
  `encryption` varchar(10) NOT NULL,
  `received_email` varchar(150) NOT NULL,
  `is_active` tinyint(1) DEFAULT '1',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_uid` bigint(20) UNSIGNED DEFAULT '0',
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `smtp_usage`
--

CREATE TABLE `smtp_usage` (
  `id` int(11) NOT NULL,
  `smtp_id` int(11) NOT NULL,
  `date` date NOT NULL,
  `hour` tinyint(2) NOT NULL,
  `timestamp` datetime NOT NULL,
  `emails_sent` int(11) NOT NULL DEFAULT '0',
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `stats_cache`
--

CREATE TABLE `stats_cache` (
  `id` int(11) NOT NULL,
  `total_emails` int(11) DEFAULT '0',
  `unsubscribes` int(11) DEFAULT '0',
  `bounces` int(11) DEFAULT '0',
  `replies` int(11) DEFAULT '0',
  `last_updated` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `unsubscribers`
--

CREATE TABLE `unsubscribers` (
  `id` int(11) NOT NULL,
  `email` varchar(255) DEFAULT NULL,
  `source` varchar(255) DEFAULT NULL,
  `reason` text,
  `processed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(11) NOT NULL,
  `email` varchar(191) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('admin','user') DEFAULT 'user',
  `permissions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `name` varchar(100) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_login` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `user_tokens`
--

CREATE TABLE `user_tokens` (
  `id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `token` varchar(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_used_at` timestamp NULL DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `workers`
--

CREATE TABLE `workers` (
  `id` tinyint(3) UNSIGNED NOT NULL,
  `workername` varchar(50) NOT NULL,
  `ip` varchar(39) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1' COMMENT 'Worker active status: 1=active, 0=inactive',
  `user_id` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `bounced_emails`
--
ALTER TABLE `bounced_emails`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_user_id` (`user_id`);

--
-- Indexes for table `campaign_distribution`
--
ALTER TABLE `campaign_distribution`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_campaign_smtp` (`campaign_id`,`smtp_id`);

--
-- Indexes for table `campaign_master`
--
ALTER TABLE `campaign_master`
  ADD PRIMARY KEY (`campaign_id`),
  ADD KEY `idx_template_id` (`template_id`),
  ADD KEY `idx_user_id` (`user_id`),
  ADD KEY `idx_user_campaign` (`user_id`,`campaign_id`),
  ADD KEY `idx_campaign_user` (`campaign_id`,`user_id`);

--
-- Indexes for table `campaign_status`
--
ALTER TABLE `campaign_status`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_campaign_id` (`campaign_id`),
  ADD KEY `idx_process_pid` (`process_pid`),
  ADD KEY `idx_user_id` (`user_id`),
  ADD KEY `idx_status_pid` (`status`,`process_pid`,`campaign_id`),
  ADD KEY `idx_user_status` (`user_id`,`status`),
  ADD KEY `idx_running_campaigns` (`status`,`campaign_id`),
  ADD KEY `idx_campaign_status` (`campaign_id`,`status`),
  ADD KEY `idx_status_user` (`status`,`campaign_id`);

--
-- Indexes for table `csv_list`
--
ALTER TABLE `csv_list`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_user_id` (`user_id`),
  ADD KEY `idx_status_user` (`status`,`user_id`),
  ADD KEY `idx_created_at` (`created_at`);

--
-- Indexes for table `emails`
--
ALTER TABLE `emails`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_user_id` (`user_id`),
  ADD KEY `idx_domain_validation_list` (`domain_status`,`validation_status`,`csv_list_id`,`id`),
  ADD KEY `idx_emails_validation_domain` (`domain_status`,`validation_status`,`csv_list_id`,`raw_emailid`),
  ADD KEY `idx_worker_processed` (`worker_id`,`domain_processed`,`id`),
  ADD KEY `idx_user_worker_status` (`user_id`,`worker_id`,`domain_processed`),
  ADD KEY `idx_csv_list_processing` (`csv_list_id`,`domain_processed`,`domain_status`),
  ADD KEY `idx_raw_emailid` (`raw_emailid`),
  ADD KEY `idx_validation_status` (`domain_status`,`validation_status`,`csv_list_id`),
  ADD KEY `idx_csv_list_valid` (`csv_list_id`,`validation_status`,`domain_status`);

--
-- Indexes for table `email_processing_logs`
--
ALTER TABLE `email_processing_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_user_id` (`user_id`);

--
-- Indexes for table `exclude_accounts`
--
ALTER TABLE `exclude_accounts`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_user_id` (`user_id`);

--
-- Indexes for table `exclude_domains`
--
ALTER TABLE `exclude_domains`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_user_id` (`user_id`);

--
-- Indexes for table `imported_recipients`
--
ALTER TABLE `imported_recipients`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_import_batch` (`import_batch_id`),
  ADD KEY `idx_email` (`Emails`(191)),
  ADD KEY `idx_active` (`is_active`),
  ADD KEY `idx_emails` (`Emails`(191)),
  ADD KEY `idx_customer_id` (`CustomerID`(191)),
  ADD KEY `idx_source_type` (`source_file_type`),
  ADD KEY `idx_user_id` (`user_id`),
  ADD KEY `idx_batch_active_email` (`import_batch_id`,`is_active`,`Emails`(191)),
  ADD KEY `idx_batch_active` (`import_batch_id`,`is_active`),
  ADD KEY `idx_batch_email` (`import_batch_id`,`Emails`(100));

--
-- Indexes for table `mail_blaster`
--
ALTER TABLE `mail_blaster`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_campaign_email` (`campaign_id`,`to_mail`(191)),
  ADD KEY `idx_campaign_id` (`campaign_id`),
  ADD KEY `idx_to_mail` (`to_mail`(191)),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_delivery_date` (`delivery_date`),
  ADD KEY `idx_user_id` (`user_id`),
  ADD KEY `idx_campaign_status_attempt` (`campaign_id`,`status`,`attempt_count`),
  ADD KEY `idx_campaign_tomail` (`campaign_id`,`to_mail`(191)),
  ADD KEY `idx_smtpid_campaign` (`smtpid`,`campaign_id`,`status`),
  ADD KEY `idx_delivery_time` (`delivery_date`,`delivery_time`),
  ADD KEY `idx_campaign_pending` (`campaign_id`,`status`,`attempt_count`,`id`),
  ADD KEY `idx_campaign_processing` (`campaign_id`,`status`,`delivery_time`),
  ADD KEY `idx_campaign_email_unique` (`campaign_id`,`to_mail`(191),`status`),
  ADD KEY `idx_campaign_status_processing` (`campaign_id`,`status`,`delivery_time`,`attempt_count`);

--
-- Indexes for table `mail_blaster_attempts`
--
ALTER TABLE `mail_blaster_attempts`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `mail_templates`
--
ALTER TABLE `mail_templates`
  ADD PRIMARY KEY (`template_id`);

--
-- Indexes for table `processed_emails`
--
ALTER TABLE `processed_emails`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `smtp_accounts`
--
ALTER TABLE `smtp_accounts`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_server_active_user` (`smtp_server_id`,`is_active`,`user_id`),
  ADD KEY `idx_user_active` (`user_id`,`is_active`);

--
-- Indexes for table `smtp_health`
--
ALTER TABLE `smtp_health`
  ADD PRIMARY KEY (`smtp_id`);

--
-- Indexes for table `smtp_rotation`
--
ALTER TABLE `smtp_rotation`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `smtp_servers`
--
ALTER TABLE `smtp_servers`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `smtp_usage`
--
ALTER TABLE `smtp_usage`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_smtp_hour` (`smtp_id`,`date`,`hour`,`user_id`),
  ADD KEY `idx_smtp_date_hour` (`smtp_id`,`date`,`hour`),
  ADD KEY `idx_user_date` (`user_id`,`date`,`hour`);

--
-- Indexes for table `stats_cache`
--
ALTER TABLE `stats_cache`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `unsubscribers`
--
ALTER TABLE `unsubscribers`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `email` (`email`);

--
-- Indexes for table `user_tokens`
--
ALTER TABLE `user_tokens`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `workers`
--
ALTER TABLE `workers`
  ADD PRIMARY KEY (`id`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `bounced_emails`
--
ALTER TABLE `bounced_emails`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `campaign_distribution`
--
ALTER TABLE `campaign_distribution`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `campaign_master`
--
ALTER TABLE `campaign_master`
  MODIFY `campaign_id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `campaign_status`
--
ALTER TABLE `campaign_status`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `csv_list`
--
ALTER TABLE `csv_list`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `emails`
--
ALTER TABLE `emails`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `email_processing_logs`
--
ALTER TABLE `email_processing_logs`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `exclude_accounts`
--
ALTER TABLE `exclude_accounts`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `exclude_domains`
--
ALTER TABLE `exclude_domains`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `imported_recipients`
--
ALTER TABLE `imported_recipients`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `mail_blaster`
--
ALTER TABLE `mail_blaster`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `mail_blaster_attempts`
--
ALTER TABLE `mail_blaster_attempts`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `mail_templates`
--
ALTER TABLE `mail_templates`
  MODIFY `template_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `processed_emails`
--
ALTER TABLE `processed_emails`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `smtp_accounts`
--
ALTER TABLE `smtp_accounts`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `smtp_health`
--
ALTER TABLE `smtp_health`
  MODIFY `smtp_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `smtp_rotation`
--
ALTER TABLE `smtp_rotation`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `smtp_servers`
--
ALTER TABLE `smtp_servers`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `smtp_usage`
--
ALTER TABLE `smtp_usage`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `stats_cache`
--
ALTER TABLE `stats_cache`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `unsubscribers`
--
ALTER TABLE `unsubscribers`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `user_tokens`
--
ALTER TABLE `user_tokens`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `workers`
--
ALTER TABLE `workers`
  MODIFY `id` tinyint(3) UNSIGNED NOT NULL AUTO_INCREMENT;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
