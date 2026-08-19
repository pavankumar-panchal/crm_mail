<?php
/**
 * mysqli-compatible shim backed by PDO/pgsql.
 *
 * Why this exists: ~200 files in this backend call the mysqli OOP API
 * directly (->query, ->prepare/->bind_param/->execute/->get_result,
 * ->real_escape_string, ->insert_id, ->affected_rows, etc.) with raw SQL
 * strings. Rewriting every call site to a Postgres driver would touch the
 * entire codebase.
 *
 * IMPORTANT: PHP's real mysqli extension IS present on the PHP that
 * actually serves this app (XAMPP's bundled PHP), so `class mysqli` etc.
 * already exist and can't be redefined. Subclassing them was tried and
 * abandoned: mysqli's error/errno/insert_id/affected_rows/connect_error/
 * connect_errno/sqlstate (and mysqli_result's num_rows, mysqli_stmt's
 * equivalents) are populated by a C-level object handler that rejects
 * *any* userland write — even via a subclass, even via Reflection. Since
 * this shim's entire job is to populate those exact properties with
 * Postgres-derived values, subclassing was a dead end. These are instead
 * standalone classes (PgMysqli / PgMysqliStmt / PgMysqliResult) that do
 * NOT extend the real mysqli/mysqli_stmt/mysqli_result classes.
 *
 * Consequences of that, both handled at their call sites (not here):
 *  - The handful of `mysqli $x` function/method type hints in the
 *    codebase had the type hint removed (includes/smtp_usage.php,
 *    scripts/stop_campaign.php, includes/RedisCampaignCache.php).
 *  - The `$x instanceof mysqli` checks were changed to
 *    `$x instanceof PgMysqli`.
 *  - mysqli_init()/mysqli_report()/mysqli_connect_error() are real
 *    built-in functions once the extension is loaded, so they can't be
 *    overridden either. Call sites were pointed at PgMysqli::create() /
 *    PgMysqli::$throwOnError / PgMysqli::$lastConnectError instead. See
 *    config/db.php, config/db_campaign.php, includes/progress.php (the old
 *    worker/smtp_worker_parallel.php and worker/smtp_worker_redis.php this
 *    was also fixed in have since been removed — see
 *    includes/single_email_bulk_bridge.php, their replacement).
 *
 * Included here:
 *  - Mechanical, safe SQL-dialect translation (backticks, CURDATE/CURTIME,
 *    DATE_ADD/DATE_SUB, INSERT IGNORE -> ON CONFLICT DO NOTHING, the old
 *    "CRM."/"email_id." cross-database prefixes, SHOW TABLES/DESCRIBE,
 *    DATABASE(), TIMESTAMPDIFF, STRAIGHT_JOIN).
 *  - Ad-hoc "CREATE TABLE IF NOT EXISTS" statements (written in MySQL DDL
 *    syntax at a few call sites) are no-ops here since every table they
 *    name is already provisioned by postgresql/schema.sql.
 *  - Per-statement SAVEPOINTs when inside a transaction, so a failed
 *    statement doesn't poison the whole transaction the way it would in
 *    Postgres by default (MySQL allows continuing after a non-fatal error
 *    inside a transaction; Postgres aborts the transaction until rollback).
 *  - A case-restoring fetch step scoped to queries that touch
 *    imported_recipients, whose columns were declared quoted/MixedCase in
 *    Postgres (see postgresql/schema.sql) because the app reads them back
 *    by exact Excel-import casing (e.g. $row['CustomerID']).
 *
 * What it does NOT do: genuinely incompatible statements (ON DUPLICATE KEY
 * UPDATE, GROUP_CONCAT, DATE_FORMAT, the IF() SQL function) were hand
 * patched at their call sites instead of guessed at generically here,
 * since a wrong guess there is a silent data bug, not a fatal error.
 */

if (!class_exists('mysqli_sql_exception')) {
    class mysqli_sql_exception extends RuntimeException
    {
    }
}

class PgMysqliResult
{
    public int $num_rows = 0;
    public int $field_count = 0;

    private array $rows;

    private static array $recipientCaseMap = [
        'slno' => 'SlNo', 'customerid' => 'CustomerID', 'billedname' => 'BilledName',
        'contactperson' => 'ContactPerson', 'productgroup' => 'ProductGroup',
        'lastproduct' => 'LastProduct', 'usagetype' => 'UsageType', 'lastyear' => 'LastYear',
        'lastlicenses' => 'LastLicenses', 'lastregdate' => 'LastRegDate', 'dealername' => 'DealerName',
        'dealeremail' => 'DealerEmail', 'dealercell' => 'DealerCell', 'netprice' => 'NetPrice',
        'billnumber' => 'BillNumber', 'billdate' => 'BillDate', 'executivename' => 'ExecutiveName',
        'executivecontact' => 'ExecutiveContact', 'pincode' => 'Pincode', 'emails' => 'Emails',
        // This map only ever applies to queries whose SQL text mentions
        // imported_recipients (see $fixCase below), so generic-looking keys
        // like "emails" are safe here even though the same word is used as
        // an unrelated COUNT(*) alias elsewhere in the app — those queries
        // never set $fixCase and never go through remapRow().
        // Still excluded: type, category, state, address, price, tax, days,
        // phone, cell, region, branch, company, amount, place, district,
        // edition — genuinely ambiguous even within imported_recipients
        // call sites that select a subset of columns without qualifying them.
    ];

    private int $pos = 0;

    public function __construct(array $rows, bool $fixCase = false)
    {
        if ($fixCase) {
            $rows = array_map([self::class, 'remapRow'], $rows);
        }
        $this->rows = $rows;
        $this->num_rows = count($rows);
        $this->field_count = count($rows) ? count($rows[0]) : 0;
    }

    private static function remapRow($row)
    {
        if (!is_array($row)) {
            return $row;
        }
        $out = [];
        foreach ($row as $k => $v) {
            $lk = strtolower((string)$k);
            if (isset(self::$recipientCaseMap[$lk]) && !array_key_exists(self::$recipientCaseMap[$lk], $row)) {
                $out[self::$recipientCaseMap[$lk]] = $v;
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    public function fetch_assoc()
    {
        if ($this->pos >= count($this->rows)) {
            return null;
        }
        return $this->rows[$this->pos++];
    }

    public function fetch_array($mode = null)
    {
        return $this->fetch_assoc();
    }

    public function fetch_object($class = 'stdClass', array $constructor_args = [])
    {
        $row = $this->fetch_assoc();
        if ($row === null) {
            return null;
        }
        return empty($constructor_args) ? (object)$row : new $class(...$constructor_args);
    }

    public function fetch_all($mode = null)
    {
        return $this->rows;
    }

    public function fetch_row()
    {
        $row = $this->fetch_assoc();
        return $row === null ? null : array_values($row);
    }

    public function data_seek($offset)
    {
        $this->pos = $offset;
        return true;
    }

    public function free()
    {
    }
    public function free_result()
    {
    }
    public function close()
    {
    }
}

class PgMysqliStmt
{
    public $affected_rows = 0;
    public $insert_id = 0;
    public $num_rows = 0;
    public $error = '';
    public $errno = 0;

    private PgMysqli $conn;
    private PDOStatement $pdoStmt;
    private string $sql;
    private array $boundRefs = [];
    private bool $fixCase;

    public function __construct(PgMysqli $conn, PDOStatement $pdoStmt, string $sql)
    {
        $this->conn = $conn;
        $this->pdoStmt = $pdoStmt;
        $this->sql = $sql;
        $this->fixCase = (stripos($sql, 'imported_recipients') !== false);
    }

    public function bind_param($types, &...$vars)
    {
        $this->boundRefs = &$vars;
        return true;
    }

    public function execute($params = null)
    {
        $values = $params;
        if ($values === null) {
            $values = [];
            foreach ($this->boundRefs as $v) {
                $values[] = $v;
            }
        }
        try {
            $ok = $this->conn->withSavepoint(function () use ($values) {
                return $this->pdoStmt->execute($values ?: null);
            });
            $this->error = '';
            $this->errno = 0;
            $this->affected_rows = $this->pdoStmt->rowCount();
            if (preg_match('/^\s*INSERT/i', $this->sql)) {
                try {
                    $this->insert_id = (int)$this->conn->getPdo()->lastInsertId();
                } catch (Throwable $e) {
                    $this->insert_id = 0;
                }
            }
            return $ok;
        } catch (PDOException $e) {
            $this->error = $e->getMessage();
            $this->errno = (int)($e->errorInfo[1] ?? 0);
            $this->conn->error = $this->error;
            $this->conn->errno = $this->errno;
            if (PgMysqli::$throwOnError) {
                throw new mysqli_sql_exception($e->getMessage(), 0, $e);
            }
            return false;
        }
    }

    public function get_result()
    {
        return new PgMysqliResult($this->pdoStmt->fetchAll(PDO::FETCH_ASSOC), $this->fixCase);
    }

    public function close()
    {
        return true;
    }
    public function store_result()
    {
        return true;
    }
    public function free_result()
    {
    }
    public function data_seek($offset)
    {
        return true;
    }
}

class PgMysqli
{
    public $connect_error = null;
    public $connect_errno = 0;
    public $error = '';
    public $errno = 0;
    public $insert_id = 0;
    public $affected_rows = 0;

    public static bool $throwOnError = true; // matches PHP 8.1+ mysqli default (MYSQLI_REPORT_ERROR|STRICT)
    public static ?string $lastConnectError = null;

    private ?PDO $pdo = null;
    private int $connectTimeout = 5;
    private int $spCounter = 0;

    /** Use instead of the (unoverridable) global mysqli_init(). */
    public static function create(): self
    {
        return new self();
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    public function real_connect($host, $user, $pass, $dbname, $port = 5432)
    {
        $port = $port ?: 5432;
        try {
            $dsn = "pgsql:host={$host};port={$port};dbname={$dbname};connect_timeout={$this->connectTimeout}";
            $this->pdo = new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => true, // lenient param typing, closer to mysqli's behavior
            ]);
            $this->pdo->exec("SET TIME ZONE 'Asia/Kolkata'");
            return true;
        } catch (PDOException $e) {
            $this->connect_error = $e->getMessage();
            $this->connect_errno = (int)$e->getCode();
            self::$lastConnectError = $this->connect_error;
            return false;
        }
    }

    public function options($opt, $val)
    {
        if (defined('MYSQLI_OPT_CONNECT_TIMEOUT') && $opt === MYSQLI_OPT_CONNECT_TIMEOUT) {
            $this->connectTimeout = (int)$val;
        }
        return true; // other options (read timeout, compression) have no PDO_PGSQL equivalent; no-op
    }

    public function set_charset($cs)
    {
        return true; // Postgres connections here are always UTF8 (initdb default)
    }

    public function ping()
    {
        try {
            $this->pdo->query('SELECT 1');
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    public function autocommit($mode)
    {
        return true;
    }

    public function real_escape_string($s)
    {
        // Postgres standard_conforming_strings=on (default): escape a
        // single quote by doubling it, no backslash-escaping.
        return str_replace("'", "''", (string)$s);
    }

    public function escape_string($s)
    {
        return $this->real_escape_string($s);
    }

    /** @internal used by PgMysqliStmt too */
    public function withSavepoint(callable $fn)
    {
        $inTx = $this->pdo->inTransaction();
        $sp = null;
        if ($inTx) {
            $sp = 'compat_sp_' . (++$this->spCounter);
            $this->pdo->exec("SAVEPOINT {$sp}");
        }
        try {
            $result = $fn();
            if ($inTx) {
                $this->pdo->exec("RELEASE SAVEPOINT {$sp}");
            }
            return $result;
        } catch (Throwable $e) {
            if ($inTx) {
                try {
                    $this->pdo->exec("ROLLBACK TO SAVEPOINT {$sp}");
                } catch (Throwable $e2) {
                    // ignore
                }
            }
            throw $e;
        }
    }

    private function translate(string $sql): string
    {
        // Two logical MySQL databases (email_id + CRM) collapsed into one
        // local Postgres database; drop the old cross-database prefixes.
        $sql = preg_replace('/\bCRM\.(?=[A-Za-z_])/', '', $sql);
        $sql = preg_replace('/\bemail_id\.(?=[A-Za-z_])/', '', $sql);

        // MySQL backtick identifier quoting -> Postgres double-quote quoting.
        $sql = str_replace('`', '"', $sql);

        $sql = preg_replace('/\bCURDATE\s*\(\s*\)/i', 'CURRENT_DATE', $sql);
        $sql = preg_replace('/\bCURTIME\s*\(\s*\)/i', 'CURRENT_TIME', $sql);

        // mail_blaster.delivery_time is a plain TIME column (no date part) —
        // comparing it against a full NOW()-derived timestamp is a type
        // error in Postgres (MySQL coerced this implicitly). Cast the
        // NOW()-side to TIME too so the comparison stays "time of day
        // within the last N minutes", matching the original's effective
        // behavior. Must run before the generic DATE_SUB/DATE_ADD rule below.
        $sql = preg_replace_callback(
            '/(\b\w+\.)?delivery_time(\s*(?:>=|<=|>|<|=)\s*)DATE_SUB\s*\(\s*NOW\(\)\s*,\s*INTERVAL\s+(\d+)\s+(SECOND|MINUTE|HOUR|DAY|WEEK|MONTH|YEAR)\s*\)/i',
            fn($m) => "{$m[1]}delivery_time{$m[2]}(LOCALTIME - INTERVAL '{$m[3]} {$m[4]}')",
            $sql
        );
        $sql = preg_replace_callback(
            '/(\b\w+\.)?delivery_time(\s*(?:>=|<=|>|<|=)\s*)DATE_ADD\s*\(\s*NOW\(\)\s*,\s*INTERVAL\s+(\d+)\s+(SECOND|MINUTE|HOUR|DAY|WEEK|MONTH|YEAR)\s*\)/i',
            fn($m) => "{$m[1]}delivery_time{$m[2]}(LOCALTIME + INTERVAL '{$m[3]} {$m[4]}')",
            $sql
        );

        $sql = preg_replace_callback(
            '/DATE_SUB\s*\(\s*NOW\(\)\s*,\s*INTERVAL\s+(\d+)\s+(SECOND|MINUTE|HOUR|DAY|WEEK|MONTH|YEAR)\s*\)/i',
            fn($m) => "(NOW() - INTERVAL '{$m[1]} {$m[2]}')",
            $sql
        );
        $sql = preg_replace_callback(
            '/DATE_ADD\s*\(\s*NOW\(\)\s*,\s*INTERVAL\s+(\d+)\s+(SECOND|MINUTE|HOUR|DAY|WEEK|MONTH|YEAR)\s*\)/i',
            fn($m) => "(NOW() + INTERVAL '{$m[1]} {$m[2]}')",
            $sql
        );

        if (preg_match('/^\s*INSERT\s+IGNORE\s+INTO/i', $sql)) {
            $sql = preg_replace('/^(\s*)INSERT\s+IGNORE\s+INTO/i', '$1INSERT INTO', $sql, 1);
            $sql = rtrim($sql, "; \t\n\r") . ' ON CONFLICT DO NOTHING';
        }

        if (preg_match('/^\s*SHOW\s+TABLES\s+LIKE\s+[\'"]([^\'"]+)[\'"]/i', $sql, $m)) {
            $sql = "SELECT table_name FROM information_schema.tables WHERE table_schema='public' AND table_name ILIKE '{$m[1]}'";
        }

        if (preg_match('/^\s*DESCRIBE\s+"?([A-Za-z_][A-Za-z0-9_]*)"?\s*;?\s*$/i', $sql, $m)
            || preg_match('/^\s*SHOW\s+COLUMNS\s+FROM\s+"?([A-Za-z_][A-Za-z0-9_]*)"?/i', $sql, $m)) {
            $tbl = strtolower($m[1]);
            $sql = "SELECT column_name AS \"Field\", data_type AS \"Type\", is_nullable AS \"Null\", column_default AS \"Default\" "
                 . "FROM information_schema.columns WHERE table_schema='public' AND table_name='{$tbl}' ORDER BY ordinal_position";
        }

        $sql = preg_replace('/\bDATABASE\s*\(\s*\)/i', 'current_database()', $sql);

        // MySQL optimizer hint, no Postgres equivalent needed.
        $sql = preg_replace('/\bSELECT\s+STRAIGHT_JOIN\b/i', 'SELECT', $sql);

        // Deliberately narrow (simple identifier + literal NOW()), not a generic two-arg
        // parser: a naive (.+?)\) capture for the second argument breaks the moment that
        // argument is itself a function call like NOW() — its own closing paren satisfies
        // the non-greedy match first, truncating the expression. Only usage in this
        // codebase is TIMESTAMPDIFF(SECOND, <column>, NOW()), so match that precisely.
        $sql = preg_replace('/\bTIMESTAMPDIFF\s*\(\s*SECOND\s*,\s*([A-Za-z_][A-Za-z0-9_.]*)\s*,\s*NOW\(\)\s*\)/i', 'EXTRACT(EPOCH FROM (NOW() - $1))', $sql);

        return $sql;
    }

    public function query($sql)
    {
        // Some call sites drive transactions with raw SQL instead of
        // begin_transaction()/commit()/rollback(). Route those through
        // PDO's own tracking too, so inTransaction() (used by
        // withSavepoint()) stays accurate no matter which style a given
        // file uses.
        $trimmed = strtoupper(trim($sql));
        if ($trimmed === 'START TRANSACTION' || $trimmed === 'BEGIN') {
            return $this->pdo->beginTransaction();
        }
        if ($trimmed === 'COMMIT') {
            return $this->pdo->inTransaction() ? $this->pdo->commit() : true;
        }
        if ($trimmed === 'ROLLBACK') {
            return $this->pdo->inTransaction() ? $this->pdo->rollBack() : true;
        }

        // MySQL/InnoDB session tuning knobs (lock wait timeout, isolation
        // level, buffer settings, etc.) that the app always wraps in
        // "ignore if not supported" try/catch. Postgres has no matching
        // session variables for most of these (lock_timeout is already
        // set once at connect time in db.php), so just no-op rather than
        // throwing into call sites that don't expect a hard failure here.
        if (preg_match('/^\s*SET\s+(SESSION\s+|GLOBAL\s+)?(sql_|innodb_|tx_isolation|transaction_isolation|autocommit|max_execution_time|wait_timeout|interactive_timeout)/i', $sql)) {
            return true;
        }

        // Ad-hoc "ensure table exists" DDL sprinkled through a few files,
        // written in MySQL syntax (ENGINE=, AUTO_INCREMENT, inline KEY).
        // Every table any of them name is already provisioned by
        // postgresql/schema.sql, so this is always a no-op here.
        if (preg_match('/^\s*CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS/i', $sql)) {
            return true;
        }

        $translated = $this->translate($sql);
        $fixCase = (stripos($sql, 'imported_recipients') !== false);
        try {
            $stmt = $this->withSavepoint(function () use ($translated) {
                return $this->pdo->query($translated);
            });
            $this->error = '';
            $this->errno = 0;
            if (preg_match('/^\s*(INSERT|UPDATE|DELETE)/i', ltrim($translated))) {
                $this->affected_rows = $stmt->rowCount();
                if (stripos(ltrim($translated), 'INSERT') === 0) {
                    try {
                        $this->insert_id = (int)$this->pdo->lastInsertId();
                    } catch (Throwable $e) {
                        $this->insert_id = 0;
                    }
                }
                return true;
            }
            return new PgMysqliResult($stmt->fetchAll(PDO::FETCH_ASSOC), $fixCase);
        } catch (PDOException $e) {
            $this->error = $e->getMessage();
            $this->errno = (int)($e->errorInfo[1] ?? 0);
            if (self::$throwOnError) {
                throw new mysqli_sql_exception($e->getMessage(), 0, $e);
            }
            return false;
        }
    }

    public function prepare($sql)
    {
        $translated = $this->translate($sql);
        try {
            $pdoStmt = $this->pdo->prepare($translated);
            return new PgMysqliStmt($this, $pdoStmt, $translated);
        } catch (PDOException $e) {
            $this->error = $e->getMessage();
            $this->errno = (int)($e->errorInfo[1] ?? 0);
            return false;
        }
    }

    public function begin_transaction()
    {
        return $this->pdo->beginTransaction();
    }
    public function commit()
    {
        return $this->pdo->commit();
    }
    public function rollback()
    {
        return $this->pdo->rollBack();
    }

    public function close()
    {
        $this->pdo = null;
        return true;
    }
}

if (!defined('MYSQLI_ASSOC')) {
    define('MYSQLI_ASSOC', 1);
    define('MYSQLI_NUM', 2);
    define('MYSQLI_BOTH', 3);
}
if (!defined('MYSQLI_OPT_CONNECT_TIMEOUT')) {
    define('MYSQLI_OPT_CONNECT_TIMEOUT', 0);
}

if (!function_exists('mysqli_pg_compat_init')) {
    function mysqli_pg_compat_init(): PgMysqli
    {
        return PgMysqli::create();
    }
}
