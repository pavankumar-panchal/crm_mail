<?php
/**
 * Connection config for the single_email bulk validation service — a separate, independently
 * running app (see backend/single_email, exposed to Apache via the /opt/lampp/htdocs/
 * single_email_mailpilot and single_email_dashboard symlinks — it lives inside backend/ but is
 * NOT reached through MailPilot's own routes/api.php or db.php) that does real
 * SMTP-level email validation (MX lookup + live RCPT TO checks, per-provider concurrency limits,
 * Redis-queued parallel workers) rather than MailPilot's own simpler domain-only check.
 *
 * Authenticates as a dedicated "MailPilot Integration" account provisioned inside single_email's
 * own user/oauth tables (id 107, client_id "api:user:107") — not a real human user, just an
 * integration identity so MailPilot's usage is attributable/revocable independently of any
 * person's account there. The token below is long-lived (1 year from creation) rather than
 * refreshed per-request; single_email's own client_credentials token endpoint (oauth/token.php)
 * isn't wired into its router, so an HTTP refresh flow isn't available today — rotate manually
 * before expiry by minting a new token for client_id "api:user:107" directly in single_email's
 * oauth_access_tokens table.
 */

return [
    'base_url' => getenv('SINGLE_EMAIL_API_BASE') ?: 'http://localhost/single_email_mailpilot',
    'bearer_token' => getenv('SINGLE_EMAIL_API_TOKEN') ?: '3c99111f6c6974eddb2213c75729b5b6381f2d5b50d2480e2f1df48c22b3e545',
];
