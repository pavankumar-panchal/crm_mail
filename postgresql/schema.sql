-- MailPilot CRM — PostgreSQL schema
-- Converted from the MariaDB dump at email_id.sql (phpMyAdmin export, 2026-08-12).
--
-- Conversion notes (why this doesn't look like a 1:1 backtick-for-quote port):
--   * ENGINE/CHARSET clauses dropped — not meaningful in Postgres (UTF8 is the
--     database-wide default already).
--   * AUTO_INCREMENT -> SERIAL/BIGSERIAL.
--   * INT/BIGINT UNSIGNED -> plain INTEGER/BIGINT (no unsigned types in Postgres;
--     nothing in this schema needs the extra range).
--   * TINYINT(1) flags -> SMALLINT, keeping the existing 0/1 convention so PHP
--     code comparing == 1 / == 0 keeps working unchanged (native BOOLEAN would
--     round-trip through PDO as true/false and break those comparisons).
--   * ENUM columns -> VARCHAR with the original DEFAULT, deliberately WITHOUT a
--     CHECK constraint. The application inserts status values (e.g. 'queued',
--     'processing') that aren't in the original MySQL enum lists — MySQL's
--     non-strict mode silently accepted/truncated those; a Postgres CHECK
--     constraint would hard-reject them. Leaving it unconstrained preserves the
--     app's existing (if slightly sloppy) behavior instead of breaking it.
--   * MySQL prefix indexes like `Emails`(191) -> full-column indexes. Postgres
--     has no key-length limit that forces prefix indexes, so this is strictly
--     more correct, not a functional change.
--   * `ON UPDATE CURRENT_TIMESTAMP` columns -> BEFORE UPDATE triggers.
--   * The `campaign_master` BEFORE INSERT trigger is reproduced as-is.
--   * imported_recipients keeps its original MixedCase column names (quoted)
--     because the app reads them back by exact case (Excel-import column
--     names). Every other table uses plain lowercase Postgres-style names.

BEGIN;

-- ============================================================
-- Trigger functions (used by multiple tables below)
-- ============================================================

CREATE OR REPLACE FUNCTION set_updated_at_column() RETURNS TRIGGER AS $$
BEGIN
  NEW.updated_at = NOW();
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE OR REPLACE FUNCTION set_last_updated_column() RETURNS TRIGGER AS $$
BEGIN
  NEW.last_updated = NOW();
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE OR REPLACE FUNCTION set_sent_date_column() RETURNS TRIGGER AS $$
BEGIN
  NEW.sent_date = NOW();
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE OR REPLACE FUNCTION set_campaign_master_created_at() RETURNS TRIGGER AS $$
BEGIN
  IF NEW.created_at IS NULL THEN
    NEW.created_at := NOW();
  END IF;
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;

-- ============================================================
-- Tables
-- ============================================================

CREATE TABLE bounced_emails (
  id            SERIAL PRIMARY KEY,
  email         VARCHAR(255),
  reason        TEXT,
  source        VARCHAR(255),
  processed_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  user_id       INTEGER
);
CREATE INDEX idx_bounced_emails_user_id ON bounced_emails (user_id);

CREATE TABLE campaign_distribution (
  id           SERIAL PRIMARY KEY,
  campaign_id  BIGINT NOT NULL,
  smtp_id      INTEGER NOT NULL,
  percentage   NUMERIC(5,2) NOT NULL,
  sent_date    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT unique_campaign_smtp UNIQUE (campaign_id, smtp_id)
);
CREATE TRIGGER trg_campaign_distribution_sent_date
  BEFORE UPDATE ON campaign_distribution
  FOR EACH ROW EXECUTE FUNCTION set_sent_date_column();

CREATE TABLE campaign_master (
  campaign_id      BIGSERIAL PRIMARY KEY,
  csv_list_id      INTEGER,
  import_batch_id  VARCHAR(50),   -- Links to imported_recipients batch
  template_id      INTEGER,
  description      VARCHAR(150) NOT NULL,
  mail_subject     VARCHAR(200) NOT NULL,
  mail_body        TEXT NOT NULL,
  attachment_path  VARCHAR(255),
  send_as_html     SMALLINT NOT NULL DEFAULT 0,
  images_paths     TEXT,
  user_id          INTEGER,
  created_at       TIMESTAMP,
  updated_at       TIMESTAMP
);
CREATE INDEX idx_campaign_master_template_id ON campaign_master (template_id);
CREATE INDEX idx_campaign_master_user_id ON campaign_master (user_id);
CREATE INDEX idx_campaign_master_user_campaign ON campaign_master (user_id, campaign_id);
CREATE INDEX idx_campaign_master_campaign_user ON campaign_master (campaign_id, user_id);
CREATE TRIGGER trg_campaign_master_set_created
  BEFORE INSERT ON campaign_master
  FOR EACH ROW EXECUTE FUNCTION set_campaign_master_created_at();
CREATE TRIGGER trg_campaign_master_updated_at
  BEFORE UPDATE ON campaign_master
  FOR EACH ROW EXECUTE FUNCTION set_updated_at_column();

CREATE TABLE campaign_status (
  id              SERIAL PRIMARY KEY,
  campaign_id     BIGINT NOT NULL,
  total_emails    INTEGER DEFAULT 0,
  pending_emails  INTEGER DEFAULT 0,
  sent_emails     INTEGER DEFAULT 0,
  failed_emails   INTEGER DEFAULT 0,
  -- VARCHAR not ENUM: app also writes 'queued', which the original MySQL enum
  -- didn't declare. See file header note.
  status          VARCHAR(20) DEFAULT 'pending',
  process_pid     INTEGER,
  start_time      TIMESTAMP,
  end_time        TIMESTAMP,
  user_id         INTEGER,
  CONSTRAINT unique_campaign_id UNIQUE (campaign_id)
);
CREATE INDEX idx_campaign_status_process_pid ON campaign_status (process_pid);
CREATE INDEX idx_campaign_status_user_id ON campaign_status (user_id);
CREATE INDEX idx_campaign_status_status_pid ON campaign_status (status, process_pid, campaign_id);
CREATE INDEX idx_campaign_status_user_status ON campaign_status (user_id, status);
CREATE INDEX idx_campaign_status_running ON campaign_status (status, campaign_id);
CREATE INDEX idx_campaign_status_campaign_status ON campaign_status (campaign_id, status);
CREATE INDEX idx_campaign_status_status_user ON campaign_status (status, campaign_id);

CREATE TABLE csv_list (
  id             SERIAL PRIMARY KEY,
  list_name      VARCHAR(100) NOT NULL,
  file_name      VARCHAR(150) NOT NULL,
  total_emails   INTEGER DEFAULT 0,
  valid_count    INTEGER DEFAULT 0,
  invalid_count  INTEGER DEFAULT 0,
  status         VARCHAR(20) DEFAULT 'pending',
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  user_id        INTEGER
);
CREATE INDEX idx_csv_list_user_id ON csv_list (user_id);
CREATE INDEX idx_csv_list_status_user ON csv_list (status, user_id);
CREATE INDEX idx_csv_list_created_at ON csv_list (created_at);

CREATE TABLE emails (
  id                    SERIAL PRIMARY KEY,
  raw_emailid           VARCHAR(150),
  sp_account            VARCHAR(100) NOT NULL,
  sp_domain             VARCHAR(100) NOT NULL,
  domain_verified       SMALLINT DEFAULT 0,
  domain_status         SMALLINT DEFAULT 0,
  validation_response   TEXT,
  domain_processed      SMALLINT DEFAULT 0,
  csv_list_id           INTEGER,
  validation_status     VARCHAR(20),
  worker_id             SMALLINT,
  user_id               INTEGER
);
CREATE INDEX idx_emails_user_id ON emails (user_id);
CREATE INDEX idx_emails_domain_validation_list ON emails (domain_status, validation_status, csv_list_id, id);
CREATE INDEX idx_emails_validation_domain ON emails (domain_status, validation_status, csv_list_id, raw_emailid);
CREATE INDEX idx_emails_worker_processed ON emails (worker_id, domain_processed, id);
CREATE INDEX idx_emails_user_worker_status ON emails (user_id, worker_id, domain_processed);
CREATE INDEX idx_emails_csv_list_processing ON emails (csv_list_id, domain_processed, domain_status);
CREATE INDEX idx_emails_raw_emailid ON emails (raw_emailid);
CREATE INDEX idx_emails_validation_status ON emails (domain_status, validation_status, csv_list_id);
CREATE INDEX idx_emails_csv_list_valid ON emails (csv_list_id, validation_status, domain_status);

-- Structured, per-attempt validation detail from the single_email SMTP validator
-- (see backend/includes/single_email_bulk_bridge.php). `emails.domain_status`/
-- `validation_status` stay the fast "current verdict" columns every existing
-- query already filters on (campaign sending gates on domain_status=1); this
-- table is the audit trail — one row per validation attempt, so an email can
-- be re-validated later without losing the history, and the rich fields
-- (confidence, sub_status, mx_record, smtp_provider...) are real typed
-- columns instead of parsed out of a JSON blob on every read.
CREATE TABLE email_validation_results (
  id               SERIAL PRIMARY KEY,
  email_id         INTEGER REFERENCES emails(id) ON DELETE CASCADE,
  email            VARCHAR(255) NOT NULL,
  status           VARCHAR(20) NOT NULL,   -- valid|invalid|risky|catch_all|unknown|do_not_mail
  sub_status       VARCHAR(50),            -- e.g. mailbox_not_found, mail_server_did_not_respond
  confidence       SMALLINT,               -- 0-100
  free_email       SMALLINT DEFAULT 0,
  domain           VARCHAR(255),
  account          VARCHAR(255),
  resolved_ip      VARCHAR(45),
  mx_found         SMALLINT DEFAULT 0,
  mx_record        VARCHAR(255),
  smtp_provider    VARCHAR(50),
  smtp_status      VARCHAR(20),
  ehlo_status      VARCHAR(20),
  rcpt_to_status   VARCHAR(20),
  source           VARCHAR(30) NOT NULL DEFAULT 'single_email', -- which validator produced this row
  source_batch_id  INTEGER,                -- single_email's bulk batch id, for tracing a result back
  validated_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  raw_response     TEXT                    -- full JSON, kept so a field this schema doesn't have a
                                            -- column for yet is never silently lost
);
CREATE INDEX idx_email_validation_results_email_id ON email_validation_results (email_id);
CREATE INDEX idx_email_validation_results_email ON email_validation_results (email);
CREATE INDEX idx_email_validation_results_status ON email_validation_results (status);
CREATE INDEX idx_email_validation_results_batch ON email_validation_results (source_batch_id);
CREATE INDEX idx_email_validation_results_validated_at ON email_validation_results (validated_at);

CREATE TABLE email_processing_logs (
  id                    SERIAL PRIMARY KEY,
  smtp_server_id        INTEGER,
  processed_count       INTEGER,
  unsubscribes_count    INTEGER,
  bounces_count         INTEGER,
  processed_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  user_id               INTEGER
);
CREATE INDEX idx_email_processing_logs_user_id ON email_processing_logs (user_id);

CREATE TABLE exclude_accounts (
  id       SERIAL PRIMARY KEY,
  account  VARCHAR(255) NOT NULL,
  user_id  INTEGER
);
CREATE INDEX idx_exclude_accounts_user_id ON exclude_accounts (user_id);

CREATE TABLE exclude_domains (
  id          SERIAL PRIMARY KEY,
  domain      VARCHAR(255) NOT NULL,
  ip_address  VARCHAR(45),
  user_id     INTEGER
);
CREATE INDEX idx_exclude_domains_user_id ON exclude_domains (user_id);

-- imported_recipients keeps its original MixedCase Excel-import column names
-- (quoted) — see file header note.
-- Columns are unquoted/lowercase (standard Postgres folding) so that the
-- app's queries -- which reference them unquoted, e.g. "AND Emails IS NOT
-- NULL" -- resolve correctly (Postgres folds unquoted identifiers to
-- lowercase on both the DDL and the query side, so they match). The compat
-- shim's fetch step then restores the original MixedCase as PHP array keys
-- (see PgMysqliResult::remapRow in includes/MysqliPgCompat.php) since the
-- app reads rows back by exact Excel-import casing (e.g. $row['CustomerID']).
-- "Group Name" is the one exception: it has a space, so it can't be
-- unquoted at all -- it stays quoted/exact-case on both the DDL and query
-- side (the compat shim's backtick->doublequote translation preserves it).
CREATE TABLE imported_recipients (
  id                 SERIAL PRIMARY KEY,
  slno               INTEGER,
  import_batch_id    VARCHAR(50) NOT NULL,   -- Unique ID for each Excel import
  customerid         VARCHAR(255),
  emails             VARCHAR(255) NOT NULL,
  billedname         VARCHAR(255),
  company            VARCHAR(255),
  contactperson      VARCHAR(255),
  "Group Name"       VARCHAR(255),
  phone              VARCHAR(255),
  cell               VARCHAR(255),
  region             VARCHAR(255),
  branch             VARCHAR(255),
  type               VARCHAR(255),
  category           VARCHAR(255),
  productgroup       VARCHAR(255),
  lastproduct        VARCHAR(255),
  usagetype          VARCHAR(255),
  lastyear           VARCHAR(100),
  lastlicenses       VARCHAR(100),
  lastregdate        VARCHAR(100),
  dealername         VARCHAR(255),
  dealeremail        VARCHAR(255),
  dealercell         VARCHAR(255),
  amount             VARCHAR(255),
  price              VARCHAR(50),
  tax                VARCHAR(50),
  netprice           VARCHAR(50),
  edition            VARCHAR(255),
  days               VARCHAR(255),
  billnumber         VARCHAR(100),
  billdate           VARCHAR(255),
  executivename      VARCHAR(255),
  executivecontact   VARCHAR(50),
  address            TEXT,
  place              VARCHAR(255),
  pincode            VARCHAR(20),
  district           VARCHAR(255),
  state              VARCHAR(255),
  extra_data         TEXT,           -- Additional Excel columns as JSON
  import_filename    VARCHAR(255),
  source_file_type   VARCHAR(20) DEFAULT 'other',
  imported_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  is_active          SMALLINT DEFAULT 1,
  user_id            INTEGER
);
CREATE INDEX idx_imported_recipients_import_batch ON imported_recipients (import_batch_id);
CREATE INDEX idx_imported_recipients_emails ON imported_recipients (emails);
CREATE INDEX idx_imported_recipients_active ON imported_recipients (is_active);
CREATE INDEX idx_imported_recipients_customer_id ON imported_recipients (customerid);
CREATE INDEX idx_imported_recipients_source_type ON imported_recipients (source_file_type);
CREATE INDEX idx_imported_recipients_user_id ON imported_recipients (user_id);
CREATE INDEX idx_imported_recipients_batch_active_email ON imported_recipients (import_batch_id, is_active, emails);
CREATE INDEX idx_imported_recipients_batch_active ON imported_recipients (import_batch_id, is_active);

CREATE TABLE mail_blaster (
  id                SERIAL PRIMARY KEY,
  campaign_id       BIGINT NOT NULL,
  smtp_account_id   INTEGER,
  smtp_email        VARCHAR(255),
  to_mail           VARCHAR(255),
  csv_list_id       INTEGER,
  reply_to          VARCHAR(150),
  smtpid            INTEGER NOT NULL,
  delivery_date     DATE NOT NULL,
  delivery_time     TIME NOT NULL,
  status            VARCHAR(20) NOT NULL DEFAULT 'pending',
  error_message     TEXT,
  sent_at           TIMESTAMP,
  updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  attempt_count     INTEGER DEFAULT 0,
  user_id           INTEGER,
  CONSTRAINT unique_campaign_email UNIQUE (campaign_id, to_mail)
);
CREATE INDEX idx_mail_blaster_campaign_id ON mail_blaster (campaign_id);
CREATE INDEX idx_mail_blaster_to_mail ON mail_blaster (to_mail);
CREATE INDEX idx_mail_blaster_status ON mail_blaster (status);
CREATE INDEX idx_mail_blaster_delivery_date ON mail_blaster (delivery_date);
CREATE INDEX idx_mail_blaster_user_id ON mail_blaster (user_id);
CREATE INDEX idx_mail_blaster_campaign_status_attempt ON mail_blaster (campaign_id, status, attempt_count);
CREATE INDEX idx_mail_blaster_campaign_tomail ON mail_blaster (campaign_id, to_mail);
CREATE INDEX idx_mail_blaster_smtpid_campaign ON mail_blaster (smtpid, campaign_id, status);
CREATE INDEX idx_mail_blaster_delivery_time ON mail_blaster (delivery_date, delivery_time);
CREATE INDEX idx_mail_blaster_campaign_pending ON mail_blaster (campaign_id, status, attempt_count, id);
CREATE INDEX idx_mail_blaster_campaign_processing ON mail_blaster (campaign_id, status, delivery_time);
CREATE INDEX idx_mail_blaster_campaign_email_unique ON mail_blaster (campaign_id, to_mail, status);
CREATE INDEX idx_mail_blaster_campaign_status_processing ON mail_blaster (campaign_id, status, delivery_time, attempt_count);
CREATE TRIGGER trg_mail_blaster_updated_at
  BEFORE UPDATE ON mail_blaster
  FOR EACH ROW EXECUTE FUNCTION set_updated_at_column();

CREATE TABLE mail_blaster_attempts (
  id             SERIAL PRIMARY KEY,
  campaign_id    INTEGER NOT NULL,
  to_mail        VARCHAR(320) NOT NULL,
  server_id      INTEGER NOT NULL,
  smtpid         INTEGER,
  status         VARCHAR(20) DEFAULT 'failed',
  error_message  VARCHAR(500),
  attempt_no     INTEGER NOT NULL DEFAULT 1,
  created_at     TIMESTAMP NOT NULL,
  user_id        INTEGER
);

CREATE TABLE mail_templates (
  template_id            SERIAL PRIMARY KEY,
  template_name          VARCHAR(150) NOT NULL,
  template_description   TEXT,
  template_html          TEXT NOT NULL,
  merge_fields           TEXT,   -- JSON array of available merge fields
  is_active              SMALLINT DEFAULT 1,
  created_at             TIMESTAMP,
  updated_at             TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  user_id                INTEGER
);
CREATE TRIGGER trg_mail_templates_updated_at
  BEFORE UPDATE ON mail_templates
  FOR EACH ROW EXECUTE FUNCTION set_updated_at_column();

CREATE TABLE processed_emails (
  id                    SERIAL PRIMARY KEY,
  smtp_server_id        INTEGER,
  from_email            VARCHAR(255),
  from_name             VARCHAR(255),
  subject               TEXT,
  body                  TEXT,
  headers               TEXT,
  is_unsubscribe        SMALLINT DEFAULT 0,
  is_bounce             SMALLINT DEFAULT 0,
  bounce_reason         VARCHAR(255),
  unsubscribe_method    VARCHAR(255),
  date_received         TIMESTAMP,
  uid                   VARCHAR(255),
  created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  seen                  SMALLINT DEFAULT 0,
  user_id               INTEGER
);

CREATE TABLE smtp_accounts (
  id                SERIAL PRIMARY KEY,
  smtp_server_id    INTEGER NOT NULL,
  email             VARCHAR(100) NOT NULL,
  from_name         VARCHAR(255),
  password          VARCHAR(255) NOT NULL,
  daily_limit       INTEGER DEFAULT 500,
  hourly_limit      INTEGER DEFAULT 100,
  hour_started_at   TIMESTAMP,
  is_active         SMALLINT DEFAULT 1,
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_today        INTEGER NOT NULL DEFAULT 0,
  total_sent        INTEGER NOT NULL DEFAULT 0,
  user_id           INTEGER
);
CREATE INDEX idx_smtp_accounts_server_active_user ON smtp_accounts (smtp_server_id, is_active, user_id);
CREATE INDEX idx_smtp_accounts_user_active ON smtp_accounts (user_id, is_active);

CREATE TABLE smtp_health (
  smtp_id                SERIAL PRIMARY KEY,
  health                 VARCHAR(20) DEFAULT 'healthy',
  consecutive_failures   INTEGER DEFAULT 0,
  last_success_at        TIMESTAMP,
  last_failure_at        TIMESTAMP,
  suspend_until          TIMESTAMP,
  last_error_type        VARCHAR(50),
  last_error_message     TEXT,
  updated_at             TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  user_id                INTEGER
);
CREATE TRIGGER trg_smtp_health_updated_at
  BEFORE UPDATE ON smtp_health
  FOR EACH ROW EXECUTE FUNCTION set_updated_at_column();

CREATE TABLE smtp_rotation (
  id                SERIAL PRIMARY KEY,
  last_smtp_index   INTEGER NOT NULL DEFAULT 0,
  last_smtp_id      INTEGER,
  total_smtp_count  INTEGER NOT NULL DEFAULT 0,
  last_updated      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  user_id           INTEGER
);
CREATE TRIGGER trg_smtp_rotation_last_updated
  BEFORE UPDATE ON smtp_rotation
  FOR EACH ROW EXECUTE FUNCTION set_last_updated_column();

CREATE TABLE smtp_servers (
  id              SERIAL PRIMARY KEY,
  name            VARCHAR(50) NOT NULL,
  host            VARCHAR(100) NOT NULL,
  port            INTEGER NOT NULL,
  encryption      VARCHAR(10) NOT NULL,
  received_email  VARCHAR(150) NOT NULL,
  is_active       SMALLINT DEFAULT 1,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_uid        BIGINT DEFAULT 0,
  user_id         INTEGER
);

CREATE TABLE smtp_usage (
  id            SERIAL PRIMARY KEY,
  smtp_id       INTEGER NOT NULL,
  date          DATE NOT NULL,
  hour          SMALLINT NOT NULL,
  timestamp     TIMESTAMP NOT NULL,
  emails_sent   INTEGER NOT NULL DEFAULT 0,
  user_id       INTEGER,
  CONSTRAINT unique_smtp_hour UNIQUE (smtp_id, date, hour, user_id)
);
CREATE INDEX idx_smtp_usage_smtp_date_hour ON smtp_usage (smtp_id, date, hour);
CREATE INDEX idx_smtp_usage_user_date ON smtp_usage (user_id, date, hour);

CREATE TABLE stats_cache (
  id              SERIAL PRIMARY KEY,
  total_emails    INTEGER DEFAULT 0,
  unsubscribes    INTEGER DEFAULT 0,
  bounces         INTEGER DEFAULT 0,
  replies         INTEGER DEFAULT 0,
  last_updated    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  user_id         INTEGER
);
CREATE TRIGGER trg_stats_cache_last_updated
  BEFORE UPDATE ON stats_cache
  FOR EACH ROW EXECUTE FUNCTION set_last_updated_column();

CREATE TABLE unsubscribers (
  id            SERIAL PRIMARY KEY,
  email         VARCHAR(255),
  source        VARCHAR(255),
  reason        TEXT,
  processed_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  user_id       INTEGER
);

CREATE TABLE users (
  id             SERIAL PRIMARY KEY,
  email          VARCHAR(191) NOT NULL UNIQUE,
  password_hash  VARCHAR(255) NOT NULL,
  role           VARCHAR(20) DEFAULT 'user',
  permissions    TEXT,
  name           VARCHAR(100),
  is_active      SMALLINT NOT NULL DEFAULT 1,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login     TIMESTAMP
);

CREATE TABLE user_tokens (
  id             SERIAL PRIMARY KEY,
  user_id        INTEGER NOT NULL,
  token          VARCHAR(64) NOT NULL,
  expires_at     TIMESTAMP NOT NULL,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at   TIMESTAMP,
  ip_address     VARCHAR(45),
  user_agent     TEXT
);

-- Not in the original dump: created ad hoc at runtime by public/worker_status.php
-- and scripts/stop_campaign.php via "CREATE TABLE IF NOT EXISTS" (with two
-- slightly different column sets between the two files — no code ever
-- actually INSERTs into it, so in practice it's always empty; this merges
-- both files' expectations into one workable shape). The compat shim no-ops
-- runtime "CREATE TABLE IF NOT EXISTS" calls since every table it names is
-- already provisioned here.
CREATE TABLE worker_heartbeat (
  id           SERIAL PRIMARY KEY,
  server_id    INTEGER,
  campaign_id  INTEGER,
  pid          INTEGER,
  status       VARCHAR(32) DEFAULT 'running',
  last_seen    TIMESTAMP
);
CREATE INDEX idx_worker_heartbeat_campaign ON worker_heartbeat (campaign_id);
CREATE INDEX idx_worker_heartbeat_status ON worker_heartbeat (status);
CREATE INDEX idx_worker_heartbeat_server ON worker_heartbeat (server_id);

CREATE TABLE workers (
  id          SMALLSERIAL PRIMARY KEY,
  workername  VARCHAR(50) NOT NULL,
  ip          VARCHAR(39) NOT NULL,
  is_active   SMALLINT NOT NULL DEFAULT 1,   -- 1=active, 0=inactive
  user_id     INTEGER
);

COMMIT;
