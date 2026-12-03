<?php
/**
 * One-time copy of the live MariaDB/MySQL data into the Supabase omg_staging schema.
 *
 * Runs only from the CLI, only while the app is still on MySQL (DB_DRIVER != pgsql),
 * and only when OMG_COPY_MYSQL_TO_SUPABASE=run (see deploy/render-entrypoint.sh).
 * Everything happens in one PostgreSQL transaction: if any table fails, or any row
 * count differs afterwards, nothing in Supabase is changed.
 * Output contains table names and row counts only: never row data or credentials.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../backend/config.php';
require_once __DIR__ . '/../backend/pg-connection.php';

function out(string $msg): void { echo '[OMG COPY] ' . $msg . PHP_EOL; }

if (strtolower((string)env('DB_DRIVER', 'mysql')) === 'pgsql') {
    out('SKIP: DB_DRIVER is pgsql; refusing to overwrite the live Supabase data.');
    exit(0);
}

try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $my = mysqli_init();
    $my->options(MYSQLI_OPT_CONNECT_TIMEOUT, 20);
    $host = (string)env('DB_HOST', '127.0.0.1');
    $user = (string)env('DB_USER', 'root');
    $pass = (string)env('DB_PASSWORD', '');
    $name = (string)env('DB_NAME', 'oh_my_gracious');
    $port = (int)env('DB_PORT', '3306');
    if (filter_var(env('DB_SSL', 'false'), FILTER_VALIDATE_BOOLEAN)) {
        $my->ssl_set(null, null, null, null, null);
        $my->real_connect($host, $user, $pass, $name, $port, null, MYSQLI_CLIENT_SSL);
    } else {
        $my->real_connect($host, $user, $pass, $name, $port);
    }
    $my->set_charset('utf8mb4');
    // Same session time zone as the app, so TIMESTAMP columns read exactly as the app sees them.
    $my->query("SET time_zone = '" . date('P') . "'");
    $pg = omgSupabasePdo();
} catch (Throwable $e) {
    out('FAIL: could not connect (' . get_class($e) . ').');
    exit(1);
}

// --- Discover tables and columns on both sides -------------------------------
$myTables = [];
$r = $my->query("SELECT table_name t FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE'");
while ($row = $r->fetch_assoc()) $myTables[strtolower((string)$row['t'])] = (string)$row['t'];

$pgCols = [];
foreach ($pg->query("SELECT table_name, column_name, data_type, is_nullable, column_default, is_identity FROM information_schema.columns WHERE table_schema=current_schema() ORDER BY table_name, ordinal_position") as $row) {
    $pgCols[$row['table_name']][$row['column_name']] = $row;
}

$copy = []; $problems = [];
foreach ($pgCols as $table => $cols) {
    if (!isset($myTables[$table])) continue;
    $myColList = [];
    $r = $my->query("SELECT column_name c FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='" . $my->real_escape_string($myTables[$table]) . "' ORDER BY ordinal_position");
    while ($row = $r->fetch_assoc()) $myColList[] = (string)$row['c'];
    $common = array_values(array_filter($myColList, fn($c) => isset($cols[$c])));
    $onlyMy = array_values(array_diff($myColList, $common));
    if ($onlyMy) $problems[] = "$table has MySQL-only columns: " . implode(',', $onlyMy);
    $copy[$table] = ['src' => $myTables[$table], 'cols' => $common, 'types' => array_map(fn($c) => $cols[$c]['data_type'], array_combine($common, $common))];
}
$onlyMyTables = array_values(array_diff(array_keys($myTables), array_keys($pgCols)));
if ($onlyMyTables) out('NOTE: MySQL tables with no Supabase table (not copied): ' . implode(',', $onlyMyTables));
if ($problems) { out('FAIL: ' . implode(' | ', $problems) . '. Nothing changed.'); exit(1); }

// --- Order tables so parents load before children ---------------------------
$deps = array_fill_keys(array_keys($copy), []);
foreach ($pg->query("SELECT c.conrelid::regclass::text child, c.confrelid::regclass::text parent FROM pg_constraint c JOIN pg_namespace n ON n.oid=c.connamespace WHERE n.nspname=current_schema() AND c.contype='f'") as $row) {
    $child = preg_replace('/^.*\./', '', trim($row['child'], '"'));
    $parent = preg_replace('/^.*\./', '', trim($row['parent'], '"'));
    if (isset($deps[$child], $copy[$parent]) && $child !== $parent) $deps[$child][] = $parent;
}
$order = [];
while (count($order) < count($deps)) {
    $progress = false;
    foreach ($deps as $t => $ps) {
        if (in_array($t, $order, true)) continue;
        if (!array_diff($ps, $order)) { $order[] = $t; $progress = true; }
    }
    if (!$progress) { out('FAIL: circular foreign keys. Nothing changed.'); exit(1); }
}

// --- Copy inside one transaction ---------------------------------------------
$counts = [];
$current = '';
try {
    $pg->beginTransaction();
    $pg->exec('TRUNCATE ' . implode(',', array_map(fn($t) => '"' . $t . '"', $order)) . ' CASCADE');
    foreach ($order as $table) {
        $current = $table;
        $spec = $copy[$table];
        $cols = $spec['cols'];
        $quoted = implode(',', array_map(fn($c) => '"' . $c . '"', $cols));
        $ph = implode(',', array_fill(0, count($cols), '?'));
        $ins = $pg->prepare("INSERT INTO \"$table\" ($quoted) OVERRIDING SYSTEM VALUE VALUES ($ph)");
        $res = $my->query('SELECT ' . implode(',', array_map(fn($c) => '`' . $c . '`', $cols)) . ' FROM `' . $spec['src'] . '`', MYSQLI_USE_RESULT);
        $n = 0;
        while ($row = $res->fetch_assoc()) {
            $i = 1;
            foreach ($cols as $c) {
                $v = $row[$c];
                $type = $spec['types'][$c];
                if (is_string($v) && in_array($type, ['date', 'timestamp without time zone', 'timestamp with time zone'], true) && str_starts_with($v, '0000-00-00')) $v = null;
                if ($type === 'boolean' && $v !== null) $v = ((string)$v !== '0') ? 'true' : 'false';
                $ins->bindValue($i++, $v, $v === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            }
            $ins->execute();
            $n++;
        }
        $res->free();
        $mysqlCount = (int)$my->query('SELECT COUNT(*) n FROM `' . $spec['src'] . '`')->fetch_assoc()['n'];
        $pgCount = (int)$pg->query("SELECT COUNT(*) FROM \"$table\"")->fetchColumn();
        $counts[$table] = [$mysqlCount, $pgCount];
        if ($mysqlCount !== $pgCount || $n !== $pgCount) throw new RuntimeException('count mismatch');
    }
    $current = 'sequences';
    $pg->exec(<<<'SQL'
DO $$
DECLARE r record; m bigint;
BEGIN
  FOR r IN
    SELECT s.oid::regclass AS seq, t.relname AS tbl, a.attname AS col
    FROM pg_class s
    JOIN pg_depend d ON d.objid=s.oid AND d.deptype IN ('a','i')
    JOIN pg_class t ON t.oid=d.refobjid
    JOIN pg_attribute a ON a.attrelid=t.oid AND a.attnum=d.refobjsubid
    JOIN pg_namespace n ON n.oid=s.relnamespace
    WHERE s.relkind='S' AND n.nspname=current_schema()
  LOOP
    EXECUTE format('SELECT max(%I) FROM %I', r.col, r.tbl) INTO m;
    IF m IS NULL THEN PERFORM setval(r.seq, 1, false); ELSE PERFORM setval(r.seq, m, true); END IF;
  END LOOP;
END $$;
SQL);
    $pg->commit();
} catch (Throwable $e) {
    if ($pg->inTransaction()) $pg->rollBack();
    $state = $e instanceof PDOException ? (string)$e->getCode() : get_class($e);
    out("FAIL at table '$current' ($state" . ($e->getMessage() === 'count mismatch' ? ', row count mismatch' : '') . '). Rolled back; nothing changed.');
    out('COUNTS ' . json_encode($counts));
    exit(1);
}
out('PASS: copied ' . count($order) . ' tables. COUNTS(mysql,supabase) ' . json_encode($counts));
