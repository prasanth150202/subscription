<?php

declare(strict_types=1);

namespace App;

use PDO;
use PDOStatement;

final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $url = parse_url(Config::str('DATABASE_URL'));
            parse_str($url['query'] ?? '', $query);

            $dsn = sprintf(
                'pgsql:host=%s;port=%d;dbname=%s',
                $url['host'] ?? 'localhost',
                $url['port'] ?? 5432,
                rawurldecode(ltrim($url['path'] ?? '', '/'))
            );
            // Hosted databases (Supabase and the like) need SSL; a local server usually has none.
            $host = $url['host'] ?? 'localhost';
            $local = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
            $sslmode = isset($query['sslmode']) && is_string($query['sslmode']) ? $query['sslmode'] : ($local ? null : 'require');
            if ($sslmode !== null) {
                $dsn .= ';sslmode=' . $sslmode;
            }

            // No named server-side prepared statements: a transaction-mode pooler (Supabase port 6543)
            // may run the PREPARE and the EXECUTE on different connections. Parameters stay server-side.
            $disablePrepares = defined('Pdo\Pgsql::ATTR_DISABLE_PREPARES')
                ? constant('Pdo\Pgsql::ATTR_DISABLE_PREPARES')
                : PDO::PGSQL_ATTR_DISABLE_PREPARES;

            // No session settings (SET ...) either, for the same pooler reason: timestamps are always
            // read with their UTC offset and written as UTC, so the session time zone does not matter.
            self::$pdo = new PDO($dsn, rawurldecode($url['user'] ?? ''), rawurldecode($url['pass'] ?? ''), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 10,
                $disablePrepares => true,
                // Web requests reuse the PHP worker's connection: opening one to the hosted database
                // (TLS + pooler sign-in) takes over a second, and the result page polls every 2 seconds.
                PDO::ATTR_PERSISTENT => PHP_SAPI !== 'cli' && Config::get('DB_PERSISTENT') !== 'false',
            ]);
            // A reused connection must never carry an open transaction into the next request.
            register_shutdown_function(static function (): void {
                if (self::$pdo !== null && self::$pdo->inTransaction()) {
                    self::$pdo->rollBack();
                }
            });
        }
        return self::$pdo;
    }

    /** True when a reused connection has been closed by the server (idle timeout, pooler restart). */
    private static function connectionLost(\PDOException $error): bool
    {
        return (bool) preg_match('/server closed the connection|no connection to the server|SSL SYSCALL|connection.*(reset|terminated|lost)|SQLSTATE\[(08|57P)/i', $error->getMessage());
    }

    public static function run(string $sql, array $params = []): PDOStatement
    {
        try {
            $statement = self::pdo()->prepare($sql);
            $statement->execute(array_values($params));
            return $statement;
        } catch (\PDOException $error) {
            // A stale reused connection: reconnect once (never inside a transaction, which would be lost).
            if (self::$pdo === null || self::$pdo->inTransaction() || !self::connectionLost($error)) {
                throw $error;
            }
            self::$pdo = null;
            $statement = self::pdo()->prepare($sql);
            $statement->execute(array_values($params));
            return $statement;
        }
    }

    /** @return list<array<string, mixed>> */
    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function transaction(callable $callback): mixed
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $result = $callback();
            $pdo->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    /** Applies migrations/*.sql files that have not run yet. Returns the names applied. */
    public static function migrate(string $directory): array
    {
        $pdo = self::pdo();
        $pdo->exec('CREATE TABLE IF NOT EXISTS "php_migration" ("name" varchar PRIMARY KEY, "runAt" timestamptz NOT NULL DEFAULT now())');

        $applied = [];
        $files = glob(rtrim($directory, '/') . '/*.sql') ?: [];
        sort($files);
        foreach ($files as $file) {
            $name = basename($file);
            if (self::one('SELECT 1 FROM "php_migration" WHERE "name" = ?', [$name])) {
                continue;
            }
            self::transaction(static function () use ($pdo, $file, $name): void {
                $pdo->exec((string) file_get_contents($file));
                self::run('INSERT INTO "php_migration" ("name") VALUES (?)', [$name]);
            });
            $applied[] = $name;
        }
        return $applied;
    }

    /** Postgres timestamp text to an ISO 8601 UTC string, like JSON.stringify(Date) gave. */
    public static function iso(?string $timestamp): ?string
    {
        if ($timestamp === null) {
            return null;
        }
        return (new \DateTimeImmutable($timestamp))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /** Razorpay sends Unix seconds; null/0 means "not scheduled". */
    public static function fromUnix(mixed $seconds): ?string
    {
        return $seconds ? gmdate('Y-m-d\TH:i:s\Z', (int) $seconds) : null;
    }
}
