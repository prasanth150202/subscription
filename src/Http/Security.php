<?php

declare(strict_types=1);

namespace App\Http;

use App\Config;

final class Security
{
    /** Helmet's default headers, plus what Razorpay Checkout needs: its script and its payment iframe. */
    public static function sendHeaders(): void
    {
        header_remove('X-Powered-By');
        $csp = [
            "default-src 'self'",
            "base-uri 'self'",
            "font-src 'self' https: data:",
            "form-action 'self'",
            "frame-ancestors 'self'",
            "img-src 'self' data: https://*.razorpay.com",
            "object-src 'none'",
            "script-src 'self' https://checkout.razorpay.com",
            "script-src-attr 'none'",
            "style-src 'self' https: 'unsafe-inline'",
            "frame-src 'self' https://api.razorpay.com https://checkout.razorpay.com",
            "connect-src 'self' https://*.razorpay.com",
            'upgrade-insecure-requests',
        ];
        header('Content-Security-Policy: ' . implode(';', $csp));
        header('Cross-Origin-Opener-Policy: same-origin');
        header('Cross-Origin-Resource-Policy: same-origin');
        header('Origin-Agent-Cluster: ?1');
        header('Referrer-Policy: no-referrer');
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        header('X-Content-Type-Options: nosniff');
        header('X-DNS-Prefetch-Control: off');
        header('X-Download-Options: noopen');
        header('X-Frame-Options: SAMEORIGIN');
        header('X-Permitted-Cross-Domain-Policies: none');
        header('X-XSS-Protection: 0');
    }

    /** The storefront calls /api from the browser. Returns true when the request was a preflight that is now answered. */
    public static function cors(Request $request): bool
    {
        $store = self::origin(Config::str('STORE_URL'));
        // The store address with and without "www." (customers can arrive on either).
        $twin = preg_match('#^(https?://)www\.(.+)$#', $store, $m) ? $m[1] . $m[2] : preg_replace('#^(https?://)#', '$1www.', $store);
        $allowed = [$store, $twin, 'https://' . Config::str('SHOPIFY_STORE_DOMAIN')];
        $origin = $request->header('origin');
        header('Vary: Origin', false);
        if ($origin !== null && in_array($origin, $allowed, true)) {
            header('Access-Control-Allow-Origin: ' . $origin);
        }

        if ($request->method !== 'OPTIONS') {
            return false;
        }
        header('Access-Control-Allow-Methods: GET,HEAD,PUT,PATCH,POST,DELETE');
        $requested = $request->header('access-control-request-headers');
        if ($requested !== null) {
            header('Access-Control-Allow-Headers: ' . str_replace(["\r", "\n"], '', $requested));
            header('Vary: Access-Control-Request-Headers', false);
        }
        header('Content-Length: 0');
        http_response_code(204);
        return true;
    }

    /**
     * Fixed-window limit per client IP, kept in files under storage/ratelimit.
     * Returns false (after sending a 429) when the client is over the limit.
     */
    public static function rateLimit(Request $request, string $name, int $limit, int $windowSeconds): bool
    {
        $dir = APP_ROOT . '/storage/ratelimit';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $file = $dir . '/' . hash('sha256', $name . '|' . $request->ip()) . '.json';
        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            return true; // Never block real traffic because the limiter itself is broken.
        }

        try {
            flock($handle, LOCK_EX);
            $now = time();
            $state = json_decode((string) stream_get_contents($handle), true);
            if (!is_array($state) || ($state['reset'] ?? 0) <= $now) {
                $state = ['count' => 0, 'reset' => $now + $windowSeconds];
            }
            $state['count']++;
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($state));
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        $remaining = max(0, $limit - $state['count']);
        $resetIn = max(0, $state['reset'] - $now);
        $policy = sprintf('"%d-in-%dmin"', $limit, intdiv($windowSeconds, 60));
        header(sprintf('RateLimit-Policy: %s; q=%d; w=%d', $policy, $limit, $windowSeconds));
        header(sprintf('RateLimit: %s; r=%d; t=%d', $policy, $remaining, $resetIn));

        if ($state['count'] > $limit) {
            header('Retry-After: ' . $resetIn);
            Response::text('Too many requests, please try again later.', 429);
            return false;
        }
        return true;
    }

    private static function origin(string $url): string
    {
        $parts = parse_url($url);
        $origin = strtolower(($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? ''));
        return isset($parts['port']) ? $origin . ':' . $parts['port'] : $origin;
    }
}
