<?php

declare(strict_types=1);

namespace App;

final class ConfigError extends \RuntimeException
{
}

/** Reads .env (real environment variables win) and validates it, like the old zod schema. */
final class Config
{
    /** @var array<string, mixed> */
    private static array $values = [];

    public static function get(string $key): mixed
    {
        return self::$values[$key] ?? null;
    }

    public static function str(string $key): string
    {
        return (string) (self::$values[$key] ?? '');
    }

    public static function int(string $key): int
    {
        return (int) (self::$values[$key] ?? 0);
    }

    /** @return array<int, int> plan length in months => discount percent */
    public static function subscriptionPlans(): array
    {
        return self::$values['SUBSCRIPTION_PLANS'] ?? [];
    }

    public static function isProduction(): bool
    {
        return (self::$values['APP_ENV'] ?? null) === 'production';
    }

    public static function load(string $root): void
    {
        $file = is_file($root . '/.env') ? self::parseDotEnv((string) file_get_contents($root . '/.env')) : [];

        // Treat `KEY=` (blank) the same as a missing key.
        $raw = static function (string $key) use ($file): ?string {
            $value = getenv($key);
            if ($value === false) {
                $value = $_ENV[$key] ?? $file[$key] ?? null;
            }
            if ($value === null) {
                return null;
            }
            $value = trim((string) $value);
            return $value === '' ? null : $value;
        };

        $errors = [];
        $v = [];

        $required = static function (string $key, string $message = 'is required') use ($raw, &$errors): ?string {
            $value = $raw($key);
            if ($value === null) {
                $errors[] = "$key: $message";
            }
            return $value;
        };

        $integer = static function (string $key, int $default, int $min, int $max) use ($raw, &$errors): int {
            $value = $raw($key);
            if ($value === null) {
                return $default;
            }
            if (!preg_match('/^-?\d+$/', $value) || (int) $value < $min || (int) $value > $max) {
                $errors[] = "$key: must be a whole number between $min and $max";
                return $default;
            }
            return (int) $value;
        };

        $isUrl = static fn (?string $value): bool =>
            $value !== null && filter_var($value, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', $value) === 1;

        $env = $raw('APP_ENV') ?? $raw('NODE_ENV') ?? 'development';
        if (!in_array($env, ['development', 'production', 'test'], true)) {
            $errors[] = 'APP_ENV: must be development, production or test';
        }
        $v['APP_ENV'] = $env;
        $v['PORT'] = $integer('PORT', 3000, 1, 65535);

        // Public URL of this server, used for the Razorpay checkout callback.
        $appUrl = $raw('APP_URL');
        if ($appUrl !== null && !$isUrl($appUrl)) {
            $errors[] = 'APP_URL: must be a full URL';
        }
        $v['APP_URL'] = rtrim($appUrl ?? 'http://localhost:' . $v['PORT'], '/');

        $v['RAZORPAY_KEY_ID'] = $required('RAZORPAY_KEY_ID');
        $v['RAZORPAY_KEY_SECRET'] = $required('RAZORPAY_KEY_SECRET');
        $v['RAZORPAY_WEBHOOK_SECRET'] = $required('RAZORPAY_WEBHOOK_SECRET');
        // Number of billing cycles a new subscription runs for (Razorpay requires one).
        $v['SUBSCRIPTION_TOTAL_COUNT'] = $integer('SUBSCRIPTION_TOTAL_COUNT', 12, 1, 1000);

        // Basket plans: months => discount %. The storefront shows the same numbers, but the server
        // only trusts this list when it prices a basket.
        $plans = [];
        foreach (explode(',', $raw('SUBSCRIPTION_PLANS') ?? '3:15,6:30,12:40') as $pair) {
            if (!preg_match('/^\s*(\d{1,3})\s*:\s*(\d{1,2})\s*$/', $pair, $m) || (int) $m[1] < 1 || (int) $m[1] > 120) {
                $errors[] = 'SUBSCRIPTION_PLANS: must look like 3:15,6:30,12:40 (months:discount%)';
                $plans = [];
                break;
            }
            $plans[(int) $m[1]] = (int) $m[2];
        }
        $v['SUBSCRIPTION_PLANS'] = $plans;

        $databaseUrl = $required('DATABASE_URL');
        if ($databaseUrl !== null) {
            $parts = parse_url($databaseUrl);
            if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['postgres', 'postgresql'], true) || ($parts['pass'] ?? '') === '') {
                $errors[] = 'DATABASE_URL: must be a postgres:// URL that includes the password, '
                    . 'e.g. postgres://user:password@localhost:5432/db';
            }
        }
        $v['DATABASE_URL'] = $databaseUrl;

        $domain = $required('SHOPIFY_STORE_DOMAIN');
        if ($domain !== null && !preg_match('/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/', $domain)) {
            $errors[] = 'SHOPIFY_STORE_DOMAIN: must look like your-store.myshopify.com';
        }
        $v['SHOPIFY_STORE_DOMAIN'] = $domain;

        // Dev Dashboard apps: with the app's client ID and secret, the app fetches and renews its own
        // access token (they last 24 hours). Otherwise a fixed SHOPIFY_ADMIN_TOKEN is needed.
        $clientId = $raw('SHOPIFY_CLIENT_ID');
        $clientSecret = $raw('SHOPIFY_CLIENT_SECRET');
        if (($clientId === null) !== ($clientSecret === null)) {
            $errors[] = 'SHOPIFY_CLIENT_ID and SHOPIFY_CLIENT_SECRET: set both, or neither';
        }
        $v['SHOPIFY_CLIENT_ID'] = $clientId;
        $v['SHOPIFY_CLIENT_SECRET'] = $clientSecret;
        $v['SHOPIFY_ADMIN_TOKEN'] = $clientId !== null && $clientSecret !== null
            ? $raw('SHOPIFY_ADMIN_TOKEN')
            : $required('SHOPIFY_ADMIN_TOKEN', 'is required (or set SHOPIFY_CLIENT_ID and SHOPIFY_CLIENT_SECRET)');
        $v['SHOPIFY_TOKEN_CACHE'] = $raw('SHOPIFY_TOKEN_CACHE') ?? $root . '/storage/cache/shopify-token.json';
        $v['SHOPIFY_API_VERSION'] = $raw('SHOPIFY_API_VERSION') ?? '2025-10';

        $storeUrl = $raw('STORE_URL');
        if (!$isUrl($storeUrl)) {
            $errors[] = 'STORE_URL: must be a full URL, e.g. https://your-store.com';
        }
        $v['STORE_URL'] = rtrim((string) $storeUrl, '/');

        // Where customers land after Razorpay Checkout (success, failure, cancelled, timed out).
        $resultUrl = $raw('CHECKOUT_RESULT_URL');
        if ($resultUrl !== null && !$isUrl($resultUrl)) {
            $errors[] = 'CHECKOUT_RESULT_URL: must be a full URL, e.g. https://your-store.com/pages/subscriptioncheckout';
        }
        $v['CHECKOUT_RESULT_URL'] = rtrim($resultUrl ?? $v['STORE_URL'] . '/pages/subscriptioncheckout', '/');
        // The store page that opens Razorpay Checkout after the basket page creates the subscription.
        $payUrl = $raw('PAYMENT_PAGE_URL');
        if ($payUrl !== null && !$isUrl($payUrl)) {
            $errors[] = 'PAYMENT_PAGE_URL: must be a full URL, e.g. https://your-store.com/pages/subscription-payment';
        }
        $v['PAYMENT_PAGE_URL'] = rtrim($payUrl ?? $v['STORE_URL'] . '/pages/subscription-payment', '/');
        // The customer's "Manage subscription" page (linked from emails and the result page).
        $manageUrl = $raw('MANAGE_SUBSCRIPTION_URL');
        if ($manageUrl !== null && !$isUrl($manageUrl)) {
            $errors[] = 'MANAGE_SUBSCRIPTION_URL: must be a full URL, e.g. https://your-store.com/pages/manage-subscription';
        }
        $v['MANAGE_SUBSCRIPTION_URL'] = rtrim($manageUrl ?? $v['STORE_URL'] . '/pages/manage-subscription', '/');
        // Razorpay Checkout closes itself after this many seconds (0 = never).
        $v['CHECKOUT_TIMEOUT_SECONDS'] = $integer('CHECKOUT_TIMEOUT_SECONDS', 900, 0, 86400);

        // Email is optional: without SMTP settings, emails are written to the log instead.
        $v['SMTP_HOST'] = $raw('SMTP_HOST');
        $v['SMTP_PORT'] = $integer('SMTP_PORT', 587, 1, 65535);
        $v['SMTP_USER'] = $raw('SMTP_USER');
        $v['SMTP_PASS'] = $raw('SMTP_PASS');
        $v['EMAIL_FROM'] = $raw('EMAIL_FROM') ?? $v['SMTP_USER'];
        $adminEmail = $raw('ADMIN_EMAIL');
        if ($adminEmail !== null && filter_var($adminEmail, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'ADMIN_EMAIL: must be an email address';
        }
        $v['ADMIN_EMAIL'] = $adminEmail ?? $v['SMTP_USER'];

        $password = $required('ADMIN_PASSWORD');
        if ($password !== null && strlen($password) < 12) {
            $errors[] = 'ADMIN_PASSWORD: must be at least 12 characters';
        }
        $v['ADMIN_PASSWORD'] = $password;

        $v['LOG_FILE'] = $raw('LOG_FILE') ?? $root . '/storage/logs/app.log';

        if ($errors) {
            throw new ConfigError("Invalid .env configuration:\n  - " . implode("\n  - ", $errors));
        }
        self::$values = $v;
    }

    /** @return array<string, string> */
    private static function parseDotEnv(string $content): array
    {
        $vars = [];
        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (!preg_match('/^(?:export\s+)?([A-Za-z_][A-Za-z0-9_.-]*)\s*=\s*(.*)$/', $line, $m)) {
                continue;
            }
            $value = $m[2];
            if (preg_match('/^(["\'`])(.*?)\1(?:\s+#.*)?$/', $value, $q)) {
                $value = $q[1] === '"' ? str_replace(['\n', '\r'], ["\n", "\r"], $q[2]) : $q[2];
            } else {
                $value = trim((string) preg_replace('/\s+#.*$/', '', $value));
            }
            $vars[$m[1]] = $value;
        }
        return $vars;
    }
}
