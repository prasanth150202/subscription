<?php

declare(strict_types=1);

namespace App\Routes;

use App\Config;
use App\Http\Request;
use App\Http\Response;
use App\Logger;
use App\Repo;
use App\Services\CheckoutResult;
use App\Services\SavedCustomer;

/**
 * The two storefront steps around paying:
 *
 * - POST /api/customers/lookup {email} or {phone}: finds a returning customer and answers with a masked
 *   preview and a token (see SavedCustomer). The real details never reach the browser.
 * - GET /pay?subscription_id=…&token=…: hands the customer to Razorpay's payment page for a subscription
 *   the basket page just created.
 */
final class Checkout
{
    public static function customerLookup(Request $request): void
    {
        header('Cache-Control: no-store');
        $body = $request->body();
        $email = is_array($body) && is_string($body['email'] ?? null) ? strtolower(trim($body['email'])) : '';
        $digits = is_array($body) && is_string($body['phone'] ?? null) ? (string) preg_replace('/\D/', '', $body['phone']) : '';
        $phone10 = (string) preg_replace('/^(91|0)(?=\d{10}$)/', '', $digits);
        $email = $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($email) <= 120 ? $email : null;
        $phone10 = preg_match('/^[6-9]\d{9}$/', $phone10) ? $phone10 : null;
        if ($email === null && $phone10 === null) {
            Response::json(['error' => 'Enter your email or 10-digit mobile number'], 400);
            return;
        }

        $found = SavedCustomer::find($email, $phone10);
        if (!$found) {
            Response::json(['found' => false]);
            return;
        }
        Logger::info('Returning customer found', ['source' => $found['source']]);
        Response::json(['found' => true, 'savedDetailsToken' => SavedCustomer::token($found)] + SavedCustomer::preview($found));
    }

    /**
     * GET /pay?subscription_id=…&token=…: sends the customer to Razorpay's own payment page (Hosted
     * Checkout) for this subscription. Razorpay posts the result to our callback, which forwards to the
     * result page; "Cancel" / back on Razorpay goes to the result page as cancelled (with "Try again"
     * coming back here). Paid or ended subscriptions go straight to the result page.
     */
    public static function pay(Request $request): void
    {
        header('Cache-Control: no-store');
        $id = is_string($_GET['subscription_id'] ?? null) ? trim($_GET['subscription_id']) : '';
        $token = is_string($_GET['token'] ?? null) ? trim($_GET['token']) : '';
        if (!preg_match('/^sub_[A-Za-z0-9]{6,40}$/', $id) || !CheckoutResult::verify($id, '', $token)) {
            Response::html(self::page('This payment link is not valid', '<p>Please go back to the shop and try again.</p><p><a href="' . self::e(Config::str('STORE_URL')) . '">Back to the shop</a></p>'), 403);
            return;
        }
        $details = Repo::subscriptionWithDetails($id);
        if (!$details) {
            Response::html(self::page('Subscription not found', '<p><a href="' . self::e(Config::str('STORE_URL')) . '">Back to the shop</a></p>'), 404);
            return;
        }
        [$s, $items, $payments] = $details;
        $paid = array_filter($payments, static fn (array $p): bool => in_array($p['status'], ['captured', 'authorized', 'refunded', 'refund_pending'], true));
        if ($paid || $s['status'] !== 'created') {
            Response::redirect(CheckoutResult::url($paid || in_array($s['status'], ['authenticated', 'active'], true) ? 'success' : 'cancelled', $id));
            return;
        }

        $months = $s['planMonths'];
        $monthly = $s['monthlyAmountPaise'];
        $quantity = array_sum(array_column($items, 'quantity'));
        $itemsText = $quantity === 1 && $items ? $items[0]['title'] : "$quantity items";
        $fields = [
            'key_id' => Config::str('RAZORPAY_KEY_ID'),
            'subscription_id' => $id,
            'name' => $months ? "$months-month subscription" : 'Subscription',
            'description' => $months && $monthly !== null ? "$itemsText · ₹" . number_format($monthly / 100, 2) . "/month for $months months" : $itemsText,
            'prefill[name]' => $s['name'],
            'prefill[email]' => $s['email'],
            'prefill[contact]' => $s['phone'],
            'callback_url' => Config::str('APP_URL') . '/api/subscriptions/callback?subscription_id=' . rawurlencode($id),
            'cancel_url' => CheckoutResult::url('cancelled', $id),
        ];
        $inputs = '';
        foreach ($fields as $name => $value) {
            $inputs .= '<input type="hidden" name="' . self::e($name) . '" value="' . self::e((string) $value) . '">';
        }
        // This page only posts to Razorpay: its own CSP allows that form and the one inline script.
        $nonce = base64_encode(random_bytes(16));
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-$nonce'; form-action " . self::RAZORPAY_HOSTED . "; base-uri 'none'; frame-ancestors 'none'");
        Response::html(self::page(
            'Taking you to secure payment…',
            '<form id="rzp" method="POST" action="' . self::RAZORPAY_HOSTED . '/v1/checkout/embedded">' . $inputs
                . '<p>Opening Razorpay\'s secure payment page. If nothing happens, tap the button.</p>'
                . '<button type="submit">Continue to payment</button></form>'
                . '<script nonce="' . $nonce . '">document.getElementById("rzp").submit();</script>'
        ));
    }

    private const RAZORPAY_HOSTED = 'https://api.razorpay.com';

    private static function page(string $title, string $body): string
    {
        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>' . self::e($title) . '</title><style>'
            . 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#FDF4E3;color:#15130F;font:16px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;padding:16px}'
            . 'main{max-width:420px;text-align:center}h1{font-size:22px;margin:0 0 8px}p{color:#5C5A52;margin:0 0 16px}a{color:#15130F;font-weight:700}'
            . 'button{border:1.5px solid #15130F;border-radius:999px;background:#E85B2E;color:#fff;font:inherit;font-weight:800;padding:14px 26px;cursor:pointer;box-shadow:3px 3px 0 #15130F}'
            . '</style></head><body><main><h1>' . self::e($title) . '</h1>' . $body . '</main></body></html>';
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
