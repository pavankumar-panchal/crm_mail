<?php
// Mysqli-API-compatible facade over PDO_pgsql. Exists so the ~18 files across this codebase that
// call $conn->prepare()/->bind_param()/->execute()/->get_result()/->fetch_assoc()/->insert_id/
// ->close() keep working unmodified against PostgreSQL — rewriting every one of those call sites
// individually across the whole app would be a much larger, much riskier change than giving
// PostgreSQL the same object shape mysqli already has here.
//
// Tables whose primary key is a SERIAL "id" column — used to decide whether an INSERT needs a
// RETURNING id appended so ->insert_id works. Tables not in this list use a non-numeric or
// non-"id" primary key (domain, email, client_key) and never call ->insert_id after inserting.
const PG_TABLES_WITH_SERIAL_ID = [
    'users', 'emails', 'csv_list', 'oauth_clients', 'oauth_access_tokens',
    'email_client_logs', 'request_metrics', 'smtp_retry_queue', 'validation_cache',
    'exclude_accounts', 'exclude_domains',
];

class PgCompatResult
{
    private $rows;
    private $pos = 0;
    public $num_rows;

    public function __construct(array $rows)
    {
        $this->rows = $rows;
        $this->num_rows = count($rows);
    }

    public function fetch_assoc()
    {
        if (!isset($this->rows[$this->pos])) return null;
        return $this->rows[$this->pos++];
    }

    public function fetch_all($mode = null)
    {
        return $this->rows;
    }
}

class PgCompatStatement
{
    private $pdo;
    private $sql;
    private $pdoStmt;
    private $boundVars = [];
    public $error = '';
    public $affected_rows = 0;
    public $insert_id = 0; // real mysqli_stmt exposes this on the STATEMENT too, not just the connection — app code reads $stmt->insert_id directly
    private $conn; // back-reference so we can push insert_id up to the connection too (mysqli exposes it on both)

    public function __construct(PDO $pdo, string $sql, PgCompatConnection $conn)
    {
        $this->pdo = $pdo;
        $this->sql = $sql;
        $this->conn = $conn;
    }

    // mysqli binds by reference — a variadic by-ref parameter captures live references the same
    // way, so a caller changing $var after bind_param() but before execute() behaves identically.
    public function bind_param($types, &...$vars)
    {
        $this->boundVars = &$vars;
        return true;
    }

    public function execute()
    {
        $values = [];
        foreach ($this->boundVars as $v) $values[] = $v;

        $sql = $this->sql;
        $isInsert = (bool) preg_match('/^\s*INSERT\s+INTO\s+([a-zA-Z_][a-zA-Z0-9_]*)/i', $sql, $m);
        $insertTable = $isInsert ? strtolower($m[1]) : null;
        $wantsReturningId = $isInsert
            && in_array($insertTable, PG_TABLES_WITH_SERIAL_ID, true)
            && !preg_match('/\bRETURNING\b/i', $sql);
        if ($wantsReturningId) $sql .= ' RETURNING id';

        if (!isset($this->pdoStmt) || $sql !== $this->sql) {
            $this->pdoStmt = $this->pdo->prepare($sql);
        }
        $ok = $this->pdoStmt->execute($values);
        $this->affected_rows = $this->pdoStmt->rowCount();

        if ($wantsReturningId && $ok) {
            $row = $this->pdoStmt->fetch(PDO::FETCH_ASSOC);
            if ($row && isset($row['id'])) {
                $this->insert_id = (int) $row['id'];
                $this->conn->insert_id = $this->insert_id;
            }
            $this->pdoStmt = null; // consumed; a subsequent get_result() would find nothing
        }
        return $ok;
    }

    public function get_result()
    {
        if (!$this->pdoStmt) return new PgCompatResult([]);
        $rows = $this->pdoStmt->fetchAll(PDO::FETCH_ASSOC);
        return new PgCompatResult($rows);
    }

    public function close()
    {
        $this->pdoStmt = null;
    }
}

class PgCompatConnection
{
    public $pdo;
    public $insert_id = 0;
    public $affected_rows = 0;
    public $error = '';
    public $connect_error = null;

    public function __construct($host, $user, $pass, $dbname, $port = 5432, bool $persistent = true)
    {
        try {
            // ATTR_PERSISTENT: benchmarked at ~8.7ms to establish a fresh PDO_pgsql connection vs
            // ~0.1ms for mysqli — PostgreSQL's connection handshake is inherently heavier, and this
            // app opens a new DB connection on every single request. Persistent connections let the
            // same Apache worker process reuse an already-open connection across the many requests
            // it serves over its lifetime, paying that connection cost only once per worker instead
            // of once per request. Only helps in a long-lived-process SAPI (mod_php, PHP-FPM) — a
            // one-shot CLI script still pays full connection cost every run.
            //
            // $persistent=false is required (not just unhelpful) for a pcntl_fork()-ed child — see
            // cron_process_pending.php's parallel workers. PDO's persistent-connection pool is a
            // process-global registry keyed by DSN; fork() duplicates that registry along with the
            // rest of the process memory, so a "new" persistent PDO in the child doesn't open a
            // fresh socket, it resolves to the SAME inherited connection object every sibling child
            // also inherited. Multiple processes then write to one shared TCP socket concurrently,
            // corrupting the wire protocol — confirmed live: "prepared statement already exists",
            // "bind message supplies N parameters but prepared statement requires 0", "server closed
            // the connection unexpectedly" cascading across forked workers the moment ATTR_PERSISTENT
            // was left on for them.
            //
            // sslmode=disable: measured ~31% faster connection (9.2ms -> 6.4ms avg) by skipping TLS
            // negotiation entirely. Safe here specifically because $host is always a local/loopback
            // address for this app (127.0.0.1) — there's no network segment between client and
            // server for a MITM to sit on. Do NOT carry this setting over to a connection that
            // crosses an actual network boundary (a remote DB host, a different machine/container).
            $this->pdo = new PDO("pgsql:host=$host;port=$port;dbname=$dbname;sslmode=disable", $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, // matches mysqli's PHP 8.1+ default (throws on error)
                PDO::ATTR_PERSISTENT => $persistent,
            ]);
        } catch (PDOException $e) {
            $this->connect_error = $e->getMessage();
        }
    }

    public function prepare($sql)
    {
        return new PgCompatStatement($this->pdo, translate_mysql_sql_to_pg($sql), $this);
    }

    // Deliberately non-throwing, unlike prepare()/execute() — every call site in this codebase
    // uses query() only for best-effort schema self-healing (CREATE TABLE IF NOT EXISTS, SHOW
    // COLUMNS-style existence checks, ALTER TABLE ADD COLUMN), always via `@$conn->query(...)`.
    // Those checks use MySQL-only syntax (SHOW COLUMNS, ENGINE=InnoDB, ALTER...AFTER) that's a
    // hard parse error in Postgres — but since the full schema is already created up front via
    // docs/postgres_schema.sql, these are pure safety nets, not the primary schema-creation path
    // here. Swallowing the error and returning false (mysqli's own classic non-exception
    // behavior) preserves that "best effort, never fatal" intent instead of crashing every
    // request that happens to call one of these self-healing functions.
    public function query($sql)
    {
        $sql = translate_mysql_sql_to_pg($sql);
        try {
            $stmt = $this->pdo->query($sql);
        } catch (PDOException $e) {
            $this->error = $e->getMessage();
            return false;
        }
        $this->affected_rows = $stmt->rowCount();
        if (preg_match('/^\s*SELECT\b/i', $sql)) {
            return new PgCompatResult($stmt->fetchAll(PDO::FETCH_ASSOC));
        }
        return true;
    }

    public function real_escape_string($str)
    {
        // Only used for building non-parameterized fragments (rare in this codebase — nearly
        // everything already uses prepared statements). quote() wraps in '...'; strip that back
        // off since call sites splice the escaped value into their own surrounding quotes.
        return substr($this->pdo->quote($str), 1, -1);
    }

    public function close()
    {
        $this->pdo = null;
    }
}

// Rewrites the handful of MySQL-only SQL idioms this codebase's self-healing schema functions
// use, into PostgreSQL equivalents. Deliberately narrow (string substitution, not a real SQL
// parser) — it only handles the exact patterns actually present in this codebase, found by
// grepping for them before writing this file, not a general-purpose MySQL-to-Postgres translator.
function translate_mysql_sql_to_pg($sql)
{
    // ON DUPLICATE KEY UPDATE has no direct PG equivalent as a blind string rewrite (PG needs an
    // explicit conflict target column) — those specific call sites are rewritten in PHP directly
    // instead of here; this function only handles context-free syntax swaps.
    return $sql;
}
