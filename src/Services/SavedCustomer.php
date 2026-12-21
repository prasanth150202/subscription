<?php

declare(strict_types=1);

namespace App\Services;

use App\Config;
use App\Logger;
use App\Repo;

/**
 * Returning customers on the basket form: they type their email OR mobile, and the server finds their
 * earlier details (latest subscription here, else their Shopify customer record).
 *
 * The browser only ever gets a masked preview ("M••• V••• · Tiruppur 641662 · ••••••6051") and a signed
 * token. The real name, email, phone and address stay on the server: POST /api/subscriptions takes the
 * token and fills in whatever the customer didn't type. So knowing someone's email doesn't reveal
 * their address. Tokens expire after 3 hours.
 */
final class SavedCustomer
{
    private const TTL = 3 * 3600;

    /**
     * @return array{source: string, ref: string, name: ?string, email: ?string, phone: ?string, address: ?array}|null
     */
    public static function find(?string $email, ?string $phone10): ?array
    {
        $phone = $phone10 !== null ? '+91' . $phone10 : null;
        $sub = Repo::latestSubscriptionByContact($email, $phone);
        $found = $sub ? self::fromSubscription($sub) : null;
        if ($found && !empty($found['address']['address1'])) {
            return $found;
        }
        try {
            $shop = ($email !== null ? Shopify::customerDetails('email', $email) : null)
                ?? ($phone !== null ? Shopify::customerDetails('phone', $phone) : null);
            if ($shop && (!$found || !empty($shop['address']['address1']))) {
                return ['source' => 'store'] + $shop;
            }
        } catch (\Throwable $error) {
            // A Shopify hiccup only means the customer types their details.
            Logger::warn('Customer lookup in Shopify failed', ['err' => $error->getMessage()]);
        }
        return $found;
    }

    /** What the form may show, and which details the customer still has to type. */
    public static function preview(array $d): array
    {
        $a = is_array($d['address'] ?? null) ? $d['address'] : [];
        $hasAddress = trim((string) ($a['address1'] ?? '')) !== '' && trim((string) ($a['city'] ?? '')) !== ''
            && preg_match('/^[A-Z]{2,3}$/', strtoupper((string) ($a['provinceCode'] ?? ''))) && preg_match('/^\d{6}$/', (string) ($a['zip'] ?? ''));
        $hasName = mb_strlen(trim((string) ($d['name'] ?? ''))) >= 2;
        return [
            'name' => $hasName ? self::maskName((string) $d['name']) : null,
            'email' => !empty($d['email']) ? self::maskEmail((string) $d['email']) : null,
            'phone' => !empty($d['phone']) ? '••••••' . substr((string) $d['phone'], -4) : null,
            'area' => $hasAddress ? trim($a['city']) . ', ' . strtoupper($a['provinceCode']) . ' ' . $a['zip'] : null,
            'has' => ['name' => $hasName, 'email' => !empty($d['email']), 'phone' => !empty($d['phone']), 'address' => (bool) $hasAddress],
        ];
    }

    public static function token(array $d): string
    {
        $payload = self::b64($d['source'] . '|' . $d['ref'] . '|' . (time() + self::TTL));
        return $payload . '.' . self::sign($payload);
    }

    /** The full details behind a token, or null when it is invalid, expired or the record is gone. */
    public static function resolve(string $token): ?array
    {
        [$payload, $sig] = array_pad(explode('.', $token, 2), 2, '');
        if ($payload === '' || !hash_equals(self::sign($payload), $sig)) {
            return null;
        }
        [$source, $ref, $exp] = array_pad(explode('|', (string) base64_decode(strtr($payload, '-_', '+/'), true), 3), 3, '');
        if ((int) $exp < time()) {
            return null;
        }
        if ($source === 'subscription' && ctype_digit($ref)) {
            $sub = Repo::subscriptionById((int) $ref);
            return $sub ? self::fromSubscription($sub) : null;
        }
        if ($source === 'store' && str_starts_with($ref, 'gid://shopify/Customer/')) {
            $shop = Shopify::customerDetails('id', $ref);
            return $shop ? ['source' => 'store'] + $shop : null;
        }
        return null;
    }

    private static function fromSubscription(array $s): array
    {
        return ['source' => 'subscription', 'ref' => (string) $s['id'], 'name' => $s['name'], 'email' => $s['email'], 'phone' => $s['phone'], 'address' => $s['shippingAddress']];
    }

    private static function maskName(string $name): string
    {
        return implode(' ', array_map(static fn (string $w): string => mb_substr($w, 0, 1) . (mb_strlen($w) > 1 ? '•••' : ''), preg_split('/\s+/', trim($name)) ?: []));
    }

    private static function maskEmail(string $email): string
    {
        [$user, $domain] = array_pad(explode('@', $email, 2), 2, '');
        return mb_substr($user, 0, 1) . '•••@' . $domain;
    }

    private static function sign(string $payload): string
    {
        $key = hash_hmac('sha256', 'saved-customer-details', Config::str('RAZORPAY_KEY_SECRET'), true);
        return substr(self::b64(hash_hmac('sha256', $payload, $key, true)), 0, 32);
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
