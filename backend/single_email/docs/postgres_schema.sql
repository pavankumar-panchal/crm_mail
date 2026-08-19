-- PostgreSQL schema for the single_email API, converted from the live MySQL/MariaDB schema.
-- Conversion notes:
--   AUTO_INCREMENT int PK      -> SERIAL PRIMARY KEY
--   tinyint(1)/tinyint/smallint -> SMALLINT (kept as 0/1 integers, not BOOLEAN, to avoid touching
--                                  every bind/fetch call site that currently reads/writes 0 or 1)
--   datetime / timestamp        -> TIMESTAMP
--   enum(...)                   -> VARCHAR + CHECK constraint (avoids managing custom PG enum types)
--   inline KEY/UNIQUE KEY       -> separate CREATE INDEX / CREATE UNIQUE INDEX statements
--   ENGINE/CHARSET/COLLATE      -> dropped, not applicable to PostgreSQL

CREATE TABLE IF NOT EXISTS users (
  id SERIAL PRIMARY KEY,
  name VARCHAR(191) NOT NULL,
  email VARCHAR(191) NOT NULL,
  password VARCHAR(255) NOT NULL,
  register_ip VARCHAR(45),
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  email_verified SMALLINT NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX IF NOT EXISTS uniq_email ON users (email);

CREATE TABLE IF NOT EXISTS csv_list (
  id SERIAL PRIMARY KEY,
  user_id INTEGER NOT NULL,
  list_name VARCHAR(100) NOT NULL,
  file_name VARCHAR(150) NOT NULL,
  total_emails INTEGER DEFAULT 0,
  valid_count INTEGER DEFAULT 0,
  invalid_count INTEGER DEFAULT 0,
  status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('pending','running','completed')),
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_count INTEGER DEFAULT 0
);

CREATE TABLE IF NOT EXISTS emails (
  id SERIAL PRIMARY KEY,
  user_id INTEGER,
  raw_emailid VARCHAR(150),
  sp_account VARCHAR(100) NOT NULL,
  sp_domain VARCHAR(100) NOT NULL,
  domain_verified SMALLINT DEFAULT 0,
  domain_status SMALLINT DEFAULT 0,
  catch_all SMALLINT,
  smtp_meta TEXT,
  validation_response TEXT,
  next_retry_at TIMESTAMP,
  last_retry_at TIMESTAMP,
  retry_count INTEGER DEFAULT 0,
  domain_processed SMALLINT DEFAULT 0,
  client_ip VARCHAR(45),
  csv_list_id INTEGER REFERENCES csv_list(id) ON DELETE CASCADE,
  validation_status VARCHAR(20),
  worker_id SMALLINT
);
CREATE INDEX IF NOT EXISTS fk_emails_csvlist ON emails (csv_list_id);
CREATE INDEX IF NOT EXISTS idx_email ON emails (raw_emailid);
CREATE INDEX IF NOT EXISTS idx_status ON emails (validation_status);
CREATE INDEX IF NOT EXISTS idx_retry ON emails (next_retry_at);
CREATE INDEX IF NOT EXISTS idx_worker_id ON emails (worker_id);
CREATE INDEX IF NOT EXISTS idx_csvlist_worker ON emails (csv_list_id, worker_id);
CREATE INDEX IF NOT EXISTS idx_domain ON emails (sp_domain);
-- The app queries these with LOWER(col) = LOWER(?) for case-insensitive matching. Unlike MySQL's
-- default case-insensitive collation (where a plain index on the column already covers this),
-- Postgres text comparison is case-sensitive by default — a plain index on raw_emailid/sp_domain
-- can't be used for a query wrapping the column in LOWER(), so these need to be actual expression
-- indexes matching the exact expression the queries use.
CREATE INDEX IF NOT EXISTS idx_emails_lower_raw ON emails (LOWER(raw_emailid));
CREATE INDEX IF NOT EXISTS idx_emails_user_lower_raw ON emails (user_id, LOWER(raw_emailid));
CREATE INDEX IF NOT EXISTS idx_emails_lower_domain ON emails (LOWER(sp_domain));

CREATE TABLE IF NOT EXISTS exclude_accounts (
  id SERIAL PRIMARY KEY,
  account VARCHAR(255) NOT NULL
);

CREATE TABLE IF NOT EXISTS exclude_domains (
  id SERIAL PRIMARY KEY,
  domain VARCHAR(255) NOT NULL,
  ip_address VARCHAR(45)
);

CREATE TABLE IF NOT EXISTS oauth_clients (
  id SERIAL PRIMARY KEY,
  client_id VARCHAR(128) NOT NULL,
  client_secret_hash VARCHAR(255) NOT NULL,
  name VARCHAR(191),
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE UNIQUE INDEX IF NOT EXISTS oauth_clients_client_id ON oauth_clients (client_id);

CREATE TABLE IF NOT EXISTS oauth_access_tokens (
  id SERIAL PRIMARY KEY,
  access_token_hash CHAR(64) NOT NULL,
  client_id VARCHAR(128) NOT NULL REFERENCES oauth_clients(client_id) ON DELETE CASCADE,
  expires_at INTEGER NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE UNIQUE INDEX IF NOT EXISTS oauth_access_tokens_hash ON oauth_access_tokens (access_token_hash);
CREATE INDEX IF NOT EXISTS oauth_access_tokens_client_id ON oauth_access_tokens (client_id);
-- Composite index for the actual lookup shape used at verify/refresh time (WHERE client_id = ?
-- AND access_token_hash = ?) — the two single-column indexes above don't cover this as well as
-- one index over both columns together.
CREATE INDEX IF NOT EXISTS idx_oauth_tokens_client_hash ON oauth_access_tokens (client_id, access_token_hash);

CREATE TABLE IF NOT EXISTS email_client_logs (
  id SERIAL PRIMARY KEY,
  email_id INTEGER,
  client_ip VARCHAR(45),
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  raw_email VARCHAR(320),
  user_id INTEGER,
  user_agent TEXT,
  route VARCHAR(255),
  mx_hosts_checked TEXT,
  resolved_ip_used VARCHAR(45)
);
CREATE INDEX IF NOT EXISTS email_client_logs_email_id ON email_client_logs (email_id);
CREATE INDEX IF NOT EXISTS email_client_logs_client_ip ON email_client_logs (client_ip);

CREATE TABLE IF NOT EXISTS client_rate_limit (
  client_key VARCHAR(191) PRIMARY KEY,
  window_start INTEGER NOT NULL DEFAULT 0,
  request_count SMALLINT NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS request_metrics (
  id SERIAL PRIMARY KEY,
  request_id VARCHAR(32) NOT NULL,
  endpoint VARCHAR(64) NOT NULL,
  duration_ms INTEGER NOT NULL,
  cache_hit SMALLINT NOT NULL DEFAULT 0,
  status VARCHAR(20),
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS request_metrics_created ON request_metrics (created_at);
CREATE INDEX IF NOT EXISTS request_metrics_endpoint ON request_metrics (endpoint);

CREATE TABLE IF NOT EXISTS domain_smtp_throttle (
  domain VARCHAR(191) PRIMARY KEY,
  window_start INTEGER NOT NULL DEFAULT 0,
  request_count SMALLINT NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS spamtrap_emails (
  email VARCHAR(191) PRIMARY KEY,
  source VARCHAR(100),
  added_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS smtp_retry_queue (
  id SERIAL PRIMARY KEY,
  email_id INTEGER NOT NULL,
  email VARCHAR(191) NOT NULL,
  domain VARCHAR(255) NOT NULL,
  attempts SMALLINT NOT NULL DEFAULT 0,
  next_retry_at INTEGER NOT NULL DEFAULT 0,
  final_status VARCHAR(30),
  final_response TEXT,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP,
  status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('pending','processing','done'))
);
CREATE UNIQUE INDEX IF NOT EXISTS smtp_retry_queue_uq_email ON smtp_retry_queue (email);
CREATE INDEX IF NOT EXISTS smtp_retry_queue_idx_next_retry ON smtp_retry_queue (next_retry_at, final_status);

CREATE TABLE IF NOT EXISTS smtp_domain_cache (
  domain VARCHAR(191) PRIMARY KEY,
  verdict VARCHAR(30) NOT NULL,
  reason TEXT,
  mx_host VARCHAR(255),
  port_used SMALLINT,
  cached_at INTEGER NOT NULL DEFAULT 0,
  ttl INTEGER NOT NULL DEFAULT 600
);

CREATE TABLE IF NOT EXISTS domain_dns_cache (
  domain VARCHAR(191) PRIMARY KEY,
  mx_hosts TEXT NOT NULL,
  resolved_ip VARCHAR(255),
  last_checked TIMESTAMP NOT NULL,
  expires_at TIMESTAMP
);

CREATE TABLE IF NOT EXISTS validation_cache (
  id SERIAL PRIMARY KEY,
  cache_key VARCHAR(128) NOT NULL,
  cache_type VARCHAR(20) NOT NULL DEFAULT 'email' CHECK (cache_type IN ('email','dns','disposable','domain','ratelimit')),
  result TEXT NOT NULL,
  cached_at TIMESTAMP NOT NULL,
  expires_at TIMESTAMP NOT NULL,
  hit_count INTEGER DEFAULT 0
);
CREATE UNIQUE INDEX IF NOT EXISTS validation_cache_idx_key_type ON validation_cache (cache_key, cache_type);
CREATE INDEX IF NOT EXISTS validation_cache_idx_expires ON validation_cache (expires_at);
CREATE INDEX IF NOT EXISTS validation_cache_idx_type_expires ON validation_cache (cache_type, expires_at);
