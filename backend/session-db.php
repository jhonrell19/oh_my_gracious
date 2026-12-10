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
    public function read(string $id): string|false
    {
        $s = $this->pdo->prepare('SELECT data FROM php_sessions WHERE id=? AND updated_at > now() - make_interval(secs => ?)');
        $s->execute([self::key($id), $this->lifetime]);
        $v = $s->fetchColumn();
        return $v === false ? '' : (string)$v;
    }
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
    // Strict mode: only ids the server issued are accepted.
    public function validateId(string $id): bool
    {
        $s = $this->pdo->prepare('SELECT 1 FROM php_sessions WHERE id=?'); $s->execute([self::key($id)]);
        return (bool)$s->fetchColumn();
    }
    public function updateTimestamp(string $id, string $data): bool { return $this->write($id, $data); }
}

/** Installs the database handler; on any problem keeps PHP's default file sessions. */
function omgUseDatabaseSessions(int $lifetime): void
{
    if ((string)env('DB_DRIVER', '') !== 'pgsql') return;
    try {
        $pdo = omgSupabaseSharedPdo();
        if (!$pdo->query("SELECT to_regclass('php_sessions') IS NOT NULL")->fetchColumn()) return;
        session_set_save_handler(new OmgDbSessionHandler($pdo, $lifetime), true);
    } catch (Throwable $e) {
        error_log('Database sessions unavailable (' . get_class($e) . '); using file sessions.');
    }
}
