# Local setup

1. Import the schema:
   ```
   /opt/lampp/bin/mysql -u root -e "CREATE DATABASE IF NOT EXISTS single_email"
   /opt/lampp/bin/mysql -u root single_email < single_email.sql
   ```
2. Create the DB user the app connects as (this step is easy to miss — the
   database can exist while the user doesn't, which fails with
   `Access denied for user 'single_email'@'localhost'`):
   ```
   /opt/lampp/bin/mysql -u root < setup_db_user.sql
   ```
3. (Optional, recommended for anything beyond local dev) Override the
   defaults in `config/db.php` via environment variables instead of editing
   the file: `DB_HOST`, `DB_USERNAME`, `DB_PASSWORD`, `DB_NAME`, `DB_PORT`,
   `OAUTH_SECRET`. Set these in your Apache vhost / `.htaccess` (`SetEnv`) or
   process manager — `config/db.php` falls back to the local-dev values only
   when they're unset.
4. Verify:
   ```
   curl -X POST http://localhost/API_Email_validation/single_email1/single_email/public/api/register \
     -H "Content-Type: application/json" -d '{"email":"you@example.com"}'
   ```
   A `Database connection failed` response means step 2 was skipped or the
   password in `setup_db_user.sql` / env vars doesn't match `config/db.php`.
