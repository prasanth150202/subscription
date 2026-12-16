<?php

declare(strict_types=1);

namespace App\Services;

use App\Config;
use App\Logger;

/**
 * The Shopify Admin API access token.
 *
 * With SHOPIFY_CLIENT_ID and SHOPIFY_CLIENT_SECRET set, the token comes from Shopify's client credentials
 * grant (Dev Dashboard apps). Those tokens expire after 24 hours, so this class caches the token in a file
 * and fetches a new one shortly before it expires, or straight away when Shopify rejects it.
 * Without them, the fixed SHOPIFY_ADMIN_TOKEN is used.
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
        $current = self::readCache();
        self::$memory = null;
        self::get($current['token'] ?? '');
        return ['expiresAt' => self::$memory['expiresAt'], 'scope' => self::$memory['scope']];
    }

    /** @return array{expiresAt: int, scope: string}|null What is cached now, without the token. */
    public static function status(): ?array
    {
        $cached = self::readCache();
        return $cached ? ['expiresAt' => $cached['expiresAt'], 'scope' => $cached['scope']] : null;
    }

    private static function usable(?array $cached, ?string $rejected): bool
    {
        return $cached !== null
            && $cached['expiresAt'] - self::RENEW_MARGIN > time()
            && ($rejected === null || !hash_equals($cached['token'], $rejected));
    }

    /** @return array{token: string, expiresAt: int, scope: string} */
    private static function fetch(): array
    {
        $url = 'https://' . Config::str('SHOPIFY_STORE_DOMAIN') . '/admin/oauth/access_token';
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'client_credentials',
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

        $expiresIn = (int) ($body['expires_in'] ?? 0);
        $fresh = [
            'token' => $token,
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
