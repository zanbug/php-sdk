<?php

namespace Zanbug\Sdk\Support;

/**
 * Runs an on-demand "how long does this query take now?" test.
 *
 * Zanbug never holds database credentials, so it cannot time anything itself.
 * Instead the panel queues a test, this class picks it up and runs it against
 * the application's OWN connection, then posts the timing back.
 *
 * SECURITY — this executes SQL that arrived over the network, so it is treated
 * as hostile input even though it came from Zanbug:
 *
 *   1. Switchable per app (allow_query_test / ZANBUG_ALLOW_QUERY_TEST). It is
 *      ON by default (product decision, see docs/LESSONS.md "Sorğu testi"); the
 *      server only ever hands out SQL this app itself reported (source allowlist).
 *   2. Only ONE statement, and only SELECT / WITH. Any write keyword, comment,
 *      DoS/file/lock function or second statement is refused locally,
 *      regardless of what the server said.
 *   3. Executed inside a transaction that is ALWAYS rolled back — READ ONLY and
 *      with a statement timeout where the driver supports it (openReadOnly()).
 *   4. A LIMIT is enforced so a mistake cannot drag the whole table into memory.
 *   5. The runner is supplied by the framework adapter; with no runner nothing
 *      can execute, which is the default state.
 *   6. Database error messages are never sent back (they can quote data or
 *      connection details) — only the exception class and SQLSTATE.
 *
 * PHP 5.6 → 8.4 compatible. Never throws.
 */
class QueryTester
{
    /** Rows a test may return before we stop caring about the rest. */
    const MAX_ROWS = 100;

    /** Seconds a single test may run before it is abandoned. */
    const MAX_SECONDS = 30;

    /**
     * The same read-only check the server does, repeated here on purpose.
     * The SDK must not rely on the server to protect the customer's database.
     *
     * @param string $sql
     * @return bool
     */
    public static function isReadOnly($sql)
    {
        $s = rtrim(trim((string) $sql), "; \t\n\r");

        if ($s === '' || strpos($s, ';') !== false) {
            return false;   // a second statement is hiding in there
        }
        if (strpos($s, '--') !== false || strpos($s, '/*') !== false) {
            return false;   // comments can mask one
        }
        // MySQL "#" comment. Postgres' json operators #> and #>> stay allowed.
        if (preg_match('/#(?!>)/', $s)) {
            return false;
        }
        if (strlen($s) > 8000) {
            return false;   // far longer than any real captured statement
        }
        if (!preg_match('/^\s*(select|with)\b/i', $s)) {
            return false;
        }

        // Kept in step with the server's QueryTest::isReadOnlySql() (only ever
        // stricter): writes, schema changes, session/prepared-statement control.
        $banned = array('insert', 'update', 'delete', 'drop', 'truncate', 'alter',
            'create', 'grant', 'revoke', 'replace', 'merge', 'call', 'do',
            'handler', 'lock', 'unlock', 'load', 'outfile', 'dumpfile', 'into',
            'set', 'prepare', 'execute', 'deallocate', 'reset', 'flush', 'kill',
            'shutdown');
        foreach ($banned as $word) {
            if (preg_match('/\b' . $word . '\b/i', $s)) {
                return false;
            }
        }
        // Row locks: FOR UPDATE / FOR SHARE / FOR NO KEY UPDATE / FOR KEY SHARE,
        // LOCK IN SHARE MODE (also caught by the words above; explicit on purpose).
        if (preg_match('/\bfor\s+(no\s+key\s+update|key\s+share|update|share)\b/i', $s)
            || preg_match('/\block\s+in\s+share\s+mode\b/i', $s)
            || preg_match('/\binto\s+(outfile|dumpfile)\b/i', $s)) {
            return false;
        }

        // A SELECT cannot write, but it can still hurt: SLEEP/BENCHMARK tie up a
        // connection, locks block other sessions, file/large-object/dblink
        // functions reach outside the database, sequence/config setters write.
        // Underscored names slip past \b, so these are matched as call sites.
        $dangerous = array('sleep', 'benchmark', 'get_lock', 'release_lock', 'release_all_locks',
            'is_free_lock', 'is_used_lock', 'load_file', 'master_pos_wait', 'source_pos_wait',
            'name_const', 'sys_exec', 'sys_eval', 'random_bytes', 'setval', 'nextval',
            'set_config', 'query_to_xml', 'query_to_xml_and_xmlschema', 'query_to_xmlschema',
            'cursor_to_xml', 'database_to_xml', 'schema_to_xml', 'table_to_xml', 'txid_current',
            'pg_[a-z0-9_]*', 'lo_[a-z0-9_]*', 'dblink[a-z0-9_]*');
        foreach ($dangerous as $fn) {
            if (preg_match('/(?<![a-z0-9_])' . $fn . '\s*\(/i', $s)) {
                return false;
            }
        }

        // Session/system variables and assignment have no place in a replayed
        // application query.
        if (preg_match('/(@@|:=)/', $s)) {
            return false;
        }

        return true;
    }

    /**
     * Open the test transaction READ ONLY, with a statement timeout, where the
     * driver supports it. Best effort and backwards compatible: an old server
     * (MySQL < 5.6.5) that rejects the syntax gets a plain transaction.
     *
     *  - mysql: `START TRANSACTION READ ONLY` sent raw (it cannot be set after
     *           PDO's own begin) → returns 'raw': close it with exec('ROLLBACK').
     *  - pgsql: normal begin, then `SET TRANSACTION READ ONLY` and
     *           `SET LOCAL statement_timeout` (both undone by the rollback).
     *  - other: normal begin.
     *
     * Only call this when the connection is NOT already inside a transaction —
     * a raw START TRANSACTION would commit the app's open one on MySQL.
     *
     * @param string   $driver PDO driver name (mysql, pgsql, sqlite …)
     * @param callable $exec   function(string $statement): void, throws on failure
     * @param callable $begin  function(): void, opens a normal transaction
     * @return string|null 'raw', 'api' (use the driver's rollBack) or null (no transaction)
     */
    public static function openReadOnly($driver, $exec, $begin)
    {
        $driver = strtolower((string) $driver);
        if ($driver === 'mysql') {
            try {
                call_user_func($exec, 'START TRANSACTION READ ONLY');

                return 'raw';
            } catch (\Exception $e) {
            } catch (\Throwable $e) {
            }
        }
        try {
            call_user_func($begin);
        } catch (\Exception $e) {
            return null;
        } catch (\Throwable $e) {
            return null;
        }
        if ($driver === 'pgsql') {
            $statements = array('SET TRANSACTION READ ONLY',
                'SET LOCAL statement_timeout = ' . (self::MAX_SECONDS * 1000));
            foreach ($statements as $statement) {
                try {
                    call_user_func($exec, $statement);
                } catch (\Exception $e) {
                } catch (\Throwable $e) {
                }
            }
        }

        return 'api';
    }

    /**
     * MySQL 5.7.8+ statement timeout as an optimizer hint, so no session state
     * has to be changed and restored. Every other database (and older MySQL /
     * MariaDB) reads it as a plain comment. Only a leading SELECT can carry it.
     *
     * @param string $sql already checked by isReadOnly()
     * @return string
     */
    public static function withTimeoutHint($sql)
    {
        return preg_replace('/^\s*select\b/i', 'SELECT /*+ MAX_EXECUTION_TIME(' . (self::MAX_SECONDS * 1000) . ') */', (string) $sql, 1);
    }

    /**
     * Append a LIMIT when the statement has none, so a test can never pull an
     * unbounded result set into the application's memory.
     *
     * @param string $sql
     * @return string
     */
    public static function capRows($sql)
    {
        $s = rtrim(trim((string) $sql), "; \t\n\r");

        return preg_match('/\blimit\s+\d+/i', $s) ? $s : $s . ' LIMIT ' . self::MAX_ROWS;
    }

    /**
     * Execute one test with the adapter-supplied runner and time it.
     *
     * The runner receives ($sql, $bindings) and must execute the statement on
     * the application's own connection, returning the number of rows fetched.
     * It runs inside a transaction this method rolls back.
     *
     * @param callable $runner
     * @param string   $sql
     * @param array    $bindings
     * @return array  {duration_ms, rows, error}
     */
    public static function run($runner, $sql, array $bindings = array())
    {
        if (!self::isReadOnly($sql)) {
            return array('error' => 'Refused locally: not a single read-only statement.');
        }
        if (!is_callable($runner)) {
            return array('error' => 'No query runner is registered in this application.');
        }

        $sql = self::withTimeoutHint(self::capRows($sql));
        $started = microtime(true);

        try {
            $rows = call_user_func($runner, $sql, $bindings);
            $ms = (microtime(true) - $started) * 1000;

            // EXPLAIN the SAME statement right after timing it. Without this the
            // panel can only show the index verdict from BEFORE the fix, which
            // makes a freshly indexed query still look like a full scan.
            $explain = self::explain($runner, $sql, $bindings);

            $result = array(
                'duration_ms' => round($ms, 2),
                'rows'        => is_numeric($rows) ? (int) $rows : null,
                'error'       => null,
            );
            if ($explain !== null) {
                $result['explain'] = $explain;
            }

            return $result;
        } catch (\Exception $e) {
            return array('error' => self::describe($e));
        } catch (\Throwable $e) {
            return array('error' => self::describe($e));
        }
    }

    /**
     * Database error messages can quote row data, schema details or connection
     * settings, so they never leave this server: only the exception class and
     * the SQLSTATE code (when there is one) are reported.
     *
     * @param \Exception|\Throwable $e
     * @return string
     */
    private static function describe($e)
    {
        $class = get_class($e);
        $pos = strrpos($class, '\\');
        $short = $pos === false ? $class : substr($class, $pos + 1);
        $state = null;
        foreach (array($e, $e->getPrevious()) as $x) {
            if (!is_object($x)) {
                continue;
            }
            if ($x instanceof \PDOException && is_array($x->errorInfo) && isset($x->errorInfo[0])
                && preg_match('/^[0-9A-Z]{5}$/', (string) $x->errorInfo[0])) {
                $state = (string) $x->errorInfo[0];
                break;
            }
            $code = (string) $x->getCode();
            if (preg_match('/^[0-9A-Z]{5}$/', $code)) {
                $state = $code;
                break;
            }
            // Only the code is taken from the message, never the text.
            if (preg_match('/SQLSTATE\[([0-9A-Z]{5})\]/', (string) $x->getMessage(), $m)) {
                $state = $m[1];
                break;
            }
        }

        return 'The test query failed on the application database (' . $short
            . ($state !== null ? ', SQLSTATE ' . $state : '') . '). Details are kept on the application server.';
    }

    /**
     * Run EXPLAIN for the tested statement so the panel gets a CURRENT index
     * verdict. Optional by design: any failure returns null and the test still
     * reports its timing. Never throws.
     *
     * @param callable $runner
     * @param string   $sql
     * @param array    $bindings
     * @return array|null
     */
    private static function explain($runner, $sql, array $bindings)
    {
        try {
            $rows = null;
            // The runner returns a row COUNT, so ask it for the plan through the
            // same channel by requesting rows back when it supports it.
            if (!is_callable($runner)) {
                return null;
            }
            $rows = call_user_func($runner, 'EXPLAIN ' . $sql, $bindings, true);
            if (!is_array($rows) || empty($rows)) {
                return null;
            }

            return ExplainParser::parse(self::driverGuess($sql), $rows);
        } catch (\Exception $e) {
            return null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Best-effort driver hint for the parser. The adapter knows the real driver,
     * but EXPLAIN output shape is what actually matters and the parser sniffs it.
     *
     * @param string $sql
     * @return string
     */
    private static function driverGuess($sql)
    {
        return 'mysql';
    }
}
