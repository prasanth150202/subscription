<?php

declare(strict_types=1);

namespace App\Services;

use App\Config;
use App\Db;
use App\Logger;

/**
 * The Shopify Admin API access token.
 *
 * Three ways to get it, in this order:
 * 1. Connected: an admin approved the app once at /admin/shopify (OAuth, expiring offline token). The access
 *    token lasts about 1 hour and the refresh token 90 days; both are kept in the database (shared by every
 *    server) and renewed here automatically. Needed for apps created from 1 Dec 2026 on stores outside the
 *    app's organization, where the client credentials grant answers "shop_not_permitted".
 * 2. Client credentials (SHOPIFY_CLIENT_ID + SHOPIFY_CLIENT_SECRET, app and store in the same organization):
 *    24-hour tokens cached in a file and fetched again shortly before they expire.
 * 3. Without a client ID: the fixed SHOPIFY_ADMIN_TOKEN.
 */
final class ShopifyToken
{
    /** Renew this many seconds before the token expires. */
    private const RENEW_MARGIN = 300;

    /** Within one request, avoid reading the cache file for every API call. */
    private static ?array $memory = null;

    public static function usesClientCredentials(): bool
    {
        return Config::get('SHOPIFY_CLIENT_ID') !== null;
    }

    /**
     * @param string|null $rejected A token Shopify just refused (HTTP 401). If the cache still holds it,
     *                              a new one is fetched even though it has not expired.
     */
    public static function get(?string $rejected = null): string
    {
        if (!self::usesClientCredentials()) {
            return Config::str('SHOPIFY_ADMIN_TOKEN');
        }
        if ((self::$memory['mode'] ?? null) === 'connected' && self::usable(self::$memory, $rejected)) {
            return self::$memory['token'];
        }
        $connected = self::connection();
        if ($connected !== null) {
            if (self::usable($connected, $rejected)) {
                self::$memory = $connected;
                return $connected['token'];
            }
            return self::renewConnected($rejected);
        }

        $cached = self::$memory ?? self::readCache();
        if (self::usable($cached, $rejected)) {
            self::$memory = $cached;
            return $cached['token'];
        }

        // Only one process fetches at a time; the others wait, then use what it saved.
        $dir = dirname(self::cacheFile());
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new ShopifyError("Cannot create the token cache folder $dir");
        }
        $lock = @fopen(self::cacheFile() . '.lock', 'c');
        if ($lock === false) {
            throw new ShopifyError('Cannot open the Shopify token lock file in ' . $dir);
        }
        try {
            flock($lock, LOCK_EX);
            $cached = self::readCache();
            if (self::usable($cached, $rejected)) {
                self::$memory = $cached;
                return $cached['token'];
            }
            $fresh = self::fetch();
            self::writeCache($fresh);
            self::$memory = $fresh;
            return $fresh['token'];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Fetches a new token now and saves it. Used by bin/shopify-token.php.
     *
     * @return array{expiresAt: int, scope: string}
     */
    public static function refresh(): array
    {
        $current = self::connection() ?? self::readCache();
        self::$memory = null;
        self::get($current['token'] ?? '');
        return ['expiresAt' => self::$memory['expiresAt'], 'scope' => self::$memory['scope']];
    }

    /** @return array{expiresAt: int, scope: string}|null What is cached now, without the token. */
    public static function status(): ?array
    {
        $cached = self::connection() ?? self::readCache();
        return $cached ? ['expiresAt' => $cached['expiresAt'], 'scope' => $cached['scope']] : null;
    }

    private static function usable(?array $cached, ?string $rejected): bool
    {
        return $cached !== null
            && ($cached['expiresAt'] === null || $cached['expiresAt'] - self::RENEW_MARGIN > time())
            && ($rejected === null || !hash_equals($cached['token'], $rejected));
    }

    /** @return array{token: string, expiresAt: int, scope: string} */
    private static function fetch(): array
    {
        try {
            $body = self::tokenRequest(['grant_type' => 'client_credentials']);
        } catch (ShopifyError $error) {
            if (str_contains($error->getMessage(), 'shop_not_permitted')) {
                throw new ShopifyError($error->getMessage() . ' The app and the store are in different organizations: connect the store once at '
                    . Config::str('APP_URL') . '/admin/shopify');
            }
            throw $error;
        }
        $expiresIn = (int) ($body['expires_in'] ?? 0);
        $fresh = [
            'token' => (string) $body['access_token'],
            // No expiry given: assume the documented 24 hours.
            'expiresAt' => time() + ($expiresIn > 0 ? $expiresIn : 86400),
            'scope' => (string) ($body['scope'] ?? ''),
        ];
        Logger::info('Fetched a new Shopify access token', [
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $fresh['expiresAt']),
            'scope' => $fresh['scope'],
        ]);
        return $fresh;
    }

    // ------------------------------------------------------------------ connected (OAuth, expiring tokens)

    public const SCOPES = 'read_products,write_customers,write_orders';

    public static function redirectUri(): string
    {
        return Config::str('APP_URL') . '/admin/shopify/callback';
    }

    /** Shopify's approval page for this app and store. */
    public static function authorizeUrl(string $state): string
    {
        return 'https://' . Config::str('SHOPIFY_STORE_DOMAIN') . '/admin/oauth/authorize?' . http_build_query([
            'client_id' => Config::str('SHOPIFY_CLIENT_ID'),
            'scope' => self::SCOPES,
            'redirect_uri' => self::redirectUri(),
            'state' => $state,
        ]);
    }

    /** Checks the hmac Shopify adds to the callback (signed with the client secret). */
    public static function validCallback(array $query): bool
    {
        $hmac = $query['hmac'] ?? null;
        if (!is_string($hmac) || $hmac === '' || ($query['shop'] ?? null) !== Config::str('SHOPIFY_STORE_DOMAIN')) {
            return false;
        }
        $params = array_filter($query, static fn ($v, $k) => $k !== 'hmac' && $k !== 'signature' && is_string($v), ARRAY_FILTER_USE_BOTH);
        ksort($params);
        $message = implode('&', array_map(static fn ($k, $v) => "$k=$v", array_keys($params), $params));
        $expected = hash_hmac('sha256', $message, Config::str('SHOPIFY_CLIENT_SECRET'));
        $fresh = abs(time() - (int) ($query['timestamp'] ?? 0)) < 86400;
        return $fresh && hash_equals($expected, strtolower($hmac));
    }

    /**
     * Swaps the one-time code from the approval for an expiring access token + refresh token and saves them.
     * @return array{scope: string, expiresAt: ?int, refreshExpiresAt: ?int}
     */
    public static function connect(string $code): array
    {
        $body = self::tokenRequest(['code' => $code, 'expiring' => '1']);
        $saved = self::saveConnection($body);
        Logger::info('Connected Shopify with an expiring offline token', [
            'scope' => $saved['scope'],
            'expiresAt' => $saved['expiresAt'] ? gmdate('Y-m-d\TH:i:s\Z', $saved['expiresAt']) : null,
            'hasRefreshToken' => $saved['refreshExpiresAt'] !== null,
        ]);
        return $saved;
    }

    /**
     * What the admin page shows. No tokens in it.
     * @return array{mode: string, scope: string, expiresAt: ?int, refreshExpiresAt: ?int, connectedAt: ?string, updatedAt: ?string}
     */
    public static function details(): array
    {
        if (!self::usesClientCredentials()) {
            return ['mode' => 'fixed', 'scope' => '', 'expiresAt' => null, 'refreshExpiresAt' => null, 'connectedAt' => null, 'updatedAt' => null];
        }
        $row = self::connection();
        if ($row !== null) {
            return ['mode' => 'connected'] + array_intersect_key($row, array_flip(['scope', 'expiresAt', 'refreshExpiresAt', 'connectedAt', 'updatedAt']));
        }
        $cached = self::readCache();
        return ['mode' => 'client_credentials', 'scope' => $cached['scope'] ?? '', 'expiresAt' => $cached['expiresAt'] ?? null,
            'refreshExpiresAt' => null, 'connectedAt' => null, 'updatedAt' => null];
    }

    /** The saved connection for this store and app, or null. */
    private static function connection(bool $forUpdate = false): ?array
    {
        $row = Db::one(
            'SELECT * FROM "shopify_token" WHERE "shop" = ? AND "clientId" = ?' . ($forUpdate ? ' FOR UPDATE' : ''),
            [Config::str('SHOPIFY_STORE_DOMAIN'), Config::str('SHOPIFY_CLIENT_ID')]
        );
        if ($row === null) {
            return null;
        }
        $time = static fn (?string $t): ?int => $t === null ? null : (new \DateTimeImmutable($t))->getTimestamp();
        return [
            'mode' => 'connected',
            'token' => (string) $row['accessToken'],
            'expiresAt' => $time($row['accessExpiresAt']),
            'refreshToken' => $row['refreshToken'],
            'refreshExpiresAt' => $time($row['refreshExpiresAt']),
            'scope' => (string) $row['scope'],
            'connectedAt' => Db::iso($row['connectedAt']),
            'updatedAt' => Db::iso($row['updatedAt']),
        ];
    }

    /** Renews the connected token with the refresh token. One server at a time (row lock). */
    private static function renewConnected(?string $rejected): string
    {
        return Db::transaction(static function () use ($rejected): string {
            $row = self::connection(true);
            if ($row === null) {
                throw new ShopifyError('The Shopify connection was removed. Connect again at ' . Config::str('APP_URL') . '/admin/shopify');
            }
            if (self::usable($row, $rejected)) {
                self::$memory = $row; // another server renewed it while we waited
                return $row['token'];
            }
            if (!$row['refreshToken'] || ($row['refreshExpiresAt'] !== null && $row['refreshExpiresAt'] <= time())) {
                self::alertOnce('The Shopify connection has expired');
                throw new ShopifyError('The Shopify connection has expired. Connect again at ' . Config::str('APP_URL') . '/admin/shopify');
            }
            $params = ['grant_type' => 'refresh_token', 'refresh_token' => $row['refreshToken']];
            try {
                $body = self::tokenRequest($params);
            } catch (ShopifyError $error) {
                // A timeout or 5xx can be retried with the same refresh token (Shopify returns the same new pair).
                if (!preg_match('/HTTP (0|5\d\d)\b|request failed/', $error->getMessage())) {
                    self::alertOnce('Shopify token renewal failed: ' . $error->getMessage());
                    throw new ShopifyError($error->getMessage() . '. Connect again at ' . Config::str('APP_URL') . '/admin/shopify');
                }
                sleep(1);
                $body = self::tokenRequest($params);
            }
            self::saveConnection($body, $row['refreshToken'], $row['refreshExpiresAt']);
            $fresh = self::connection();
            self::$memory = $fresh;
            Logger::info('Renewed the Shopify access token', ['expiresAt' => $fresh['expiresAt'] ? gmdate('Y-m-d\TH:i:s\Z', $fresh['expiresAt']) : null]);
            return $fresh['token'];
        });
    }

    /** @return array{scope: string, expiresAt: ?int, refreshExpiresAt: ?int} */
    private static function saveConnection(array $body, ?string $oldRefresh = null, ?int $oldRefreshExpiresAt = null): array
    {
        $expiresIn = (int) ($body['expires_in'] ?? 0);
        $refresh = is_string($body['refresh_token'] ?? null) && $body['refresh_token'] !== '' ? $body['refresh_token'] : $oldRefresh;
        $refreshIn = (int) ($body['refresh_token_expires_in'] ?? 0);
        $expiresAt = $expiresIn > 0 ? time() + $expiresIn : null;
        $refreshExpiresAt = $refreshIn > 0 ? time() + $refreshIn : ($refresh === $oldRefresh ? $oldRefreshExpiresAt : null);
        Db::run(
            'INSERT INTO "shopify_token" ("shop", "clientId", "accessToken", "accessExpiresAt", "refreshToken", "refreshExpiresAt", "scope")
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT ("shop", "clientId") DO UPDATE SET "accessToken" = EXCLUDED."accessToken", "accessExpiresAt" = EXCLUDED."accessExpiresAt",
                "refreshToken" = EXCLUDED."refreshToken", "refreshExpiresAt" = EXCLUDED."refreshExpiresAt",
                "scope" = CASE WHEN EXCLUDED."scope" = \'\' THEN "shopify_token"."scope" ELSE EXCLUDED."scope" END,
                "connectedAt" = CASE WHEN ? THEN now() ELSE "shopify_token"."connectedAt" END, "updatedAt" = now()',
            [Config::str('SHOPIFY_STORE_DOMAIN'), Config::str('SHOPIFY_CLIENT_ID'), (string) $body['access_token'],
                Db::fromUnix($expiresAt), $refresh, Db::fromUnix($refreshExpiresAt), (string) ($body['scope'] ?? ''),
                $oldRefresh === null ? 'true' : 'false']
        );
        self::$memory = null;
        return ['scope' => (string) ($body['scope'] ?? ''), 'expiresAt' => $expiresAt, 'refreshExpiresAt' => $refreshExpiresAt];
    }

    /** Emails the admin, at most once every 6 hours, so a broken connection is noticed. */
    private static function alertOnce(string $message): void
    {
        $file = dirname(self::cacheFile()) . '/shopify-alert.txt';
        if (is_file($file) && filemtime($file) > time() - 6 * 3600) {
            return;
        }
        @file_put_contents($file, gmdate('c'));
        try {
            Email::sendAdminAlert('Shopify connection needs attention', $message
                . "\n\nOrders can't be created until this is fixed. Open " . Config::str('APP_URL') . '/admin/shopify and click Connect Shopify.');
        } catch (\Throwable $error) {
            Logger::error('Could not send the Shopify alert', ['err' => $error]);
        }
    }

    /**
     * POSTs to Shopify's token endpoint with the client ID and secret added.
     * @return array<string, mixed> The JSON answer, with a non-empty access_token.
     */
    private static function tokenRequest(array $params): array
    {
        $url = 'https://' . Config::str('SHOPIFY_STORE_DOMAIN') . '/admin/oauth/access_token';
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => http_build_query($params + [
                'client_id' => Config::str('SHOPIFY_CLIENT_ID'),
                'client_secret' => Config::str('SHOPIFY_CLIENT_SECRET'),
            ]),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 15,
        ]);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        if ($response === false) {
            throw new ShopifyError("Shopify token request failed: $curlError");
        }
        $body = json_decode((string) $response, true);
        $token = is_array($body) ? ($body['access_token'] ?? null) : null;
        if ($status !== 200 || !is_string($token) || $token === '') {
            // The error body never contains the secret; keep it short in case it is HTML.
            $detail = is_array($body)
                ? trim(($body['error'] ?? '') . ' ' . ($body['error_description'] ?? ''))
                : substr(trim(strip_tags((string) $response)), 0, 200);
            throw new ShopifyError("Shopify token request returned HTTP $status: $detail");
        }
        return $body;
    }

    /** @return array{token: string, expiresAt: int, scope: string}|null */
    private static function readCache(): ?array
    {
        $raw = @file_get_contents(self::cacheFile());
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        if (
            !is_array($data)
            || !is_string($data['token'] ?? null)
            || !is_int($data['expiresAt'] ?? null)
            // A token belongs to one app on one store: ignore it if either setting changed.
            || ($data['owner'] ?? null) !== self::owner()
        ) {
            return null;
        }
        return ['token' => $data['token'], 'expiresAt' => $data['expiresAt'], 'scope' => (string) ($data['scope'] ?? '')];
    }

    private static function writeCache(array $fresh): void
    {
        $file = self::cacheFile();
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $json = json_encode($fresh + ['owner' => self::owner()], JSON_UNESCAPED_SLASHES);
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            throw new ShopifyError('Cannot write the Shopify token cache in ' . dirname($file));
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            throw new ShopifyError('Cannot save the Shopify token cache in ' . dirname($file));
        }
    }

    private static function owner(): string
    {
        return hash('sha256', Config::str('SHOPIFY_STORE_DOMAIN') . '|' . Config::str('SHOPIFY_CLIENT_ID'));
    }

    private static function cacheFile(): string
    {
        return Config::str('SHOPIFY_TOKEN_CACHE');
    }
}
