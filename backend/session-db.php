<?php
declare(strict_types=1);
/*
 * Keeps sign-ins in the database instead of files inside the server, so they survive
 * deploys and restarts. Session ids are stored as SHA-256 hashes only.
 */
require_once __DIR__ . '/pg-connection.php';

final class OmgDbSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    public function __construct(private PDO $pdo, private int $lifetime) {}
    private static function key(string $id): string { return hash('sha256', $id); }
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    private array $loaded = [];   // id => [data, updated_at unix], fetched once per request
    private function fetch(string $id): ?array
    {
        if (!array_key_exists($id, $this->loaded)) {
            $s = $this->pdo->prepare('SELECT data, extract(epoch from updated_at)::bigint t FROM php_sessions WHERE id=? AND updated_at > now() - make_interval(secs => ?)');
            $s->execute([self::key($id), $this->lifetime]);
            $r = $s->fetch(PDO::FETCH_ASSOC);
            $this->loaded[$id] = $r ? [(string)$r['data'], (int)$r['t']] : null;
        }
        return $this->loaded[$id];
    }
    public function read(string $id): string|false { $r = $this->fetch($id); return $r ? $r[0] : ''; }
    public function write(string $id, string $data): bool
    {
        $s = $this->pdo->prepare('INSERT INTO php_sessions(id,data,updated_at) VALUES(?,?,now()) ON CONFLICT (id) DO UPDATE SET data=EXCLUDED.data, updated_at=now()');
        return $s->execute([self::key($id), $data]);
    }
    public function destroy(string $id): bool { return $this->pdo->prepare('DELETE FROM php_sessions WHERE id=?')->execute([self::key($id)]); }
    public function gc(int $max): int|false
    {
        $s = $this->pdo->prepare('DELETE FROM php_sessions WHERE updated_at < now() - make_interval(secs => ?)');
        $s->execute([$this->lifetime]);
        return $s->rowCount();
    }
    /** After an id swap: keep the old id valid but EMPTY for a short grace period, so a request that was
     *  already on its way with the old cookie does not make PHP issue a fresh cookie that replaces the new sign-in. */
    public function retire(string $id, int $graceSeconds = 30): void
    {
        $this->pdo->prepare('UPDATE php_sessions SET data=\'\', updated_at=now() - make_interval(secs => ?) WHERE id=?')
            ->execute([max(0, $this->lifetime - $graceSeconds), self::key($id)]);
        unset($this->loaded[$id]);
    }
    // Strict mode: only ids the server issued are accepted.
    public function validateId(string $id): bool { return $this->fetch($id) !== null; }   // same query as read()
    // Unchanged session: refresh its timestamp at most once a minute instead of on every page.
    public function updateTimestamp(string $id, string $data): bool
    {
        $r = $this->loaded[$id] ?? null;
        if ($r && time() - $r[1] < 60) return true;
        if ($r && $data === '') return true;                       // retired (empty) id: let it expire
        return $this->pdo->prepare('UPDATE php_sessions SET updated_at=now() WHERE id=?')->execute([self::key($id)]);
    }
}

/** Installs the database handler; on any problem keeps PHP's default file sessions. */
function omgUseDatabaseSessions(int $lifetime): void
{
    if ((string)env('DB_DRIVER', '') !== 'pgsql') return;
    try {
        $pdo = omgSupabaseSharedPdo();
        // Check once and remember it in the temp folder for 10 minutes (no query on most pages).
        $flag = sys_get_temp_dir() . '/omg-php-sessions-ok';
        if (!(is_file($flag) && filemtime($flag) > time() - 600)) {
            if (!$pdo->query("SELECT to_regclass('php_sessions') IS NOT NULL")->fetchColumn()) return;
            @touch($flag);
        }
        ini_set('session.lazy_write', '1'); // unchanged data uses updateTimestamp() instead of write()
        $GLOBALS['omgSessionHandler'] = new OmgDbSessionHandler($pdo, $lifetime);
        session_set_save_handler($GLOBALS['omgSessionHandler'], true);
    } catch (Throwable $e) {
        error_log('Database sessions unavailable (' . get_class($e) . '); using file sessions.');
    }
}

/** Safe session id swap (sign-in, two-factor): new id for the browser, old id kept empty for 30 s. */
function omgRegenerateSession(): void
{
    $old = session_id();
    session_regenerate_id(false);
    $h = $GLOBALS['omgSessionHandler'] ?? null;
    if ($h instanceof OmgDbSessionHandler && $old !== '' && $old !== session_id()) {
        try { $h->retire($old); } catch (Throwable $e) { error_log('Session retire failed (' . get_class($e) . ').'); }
    }
}
