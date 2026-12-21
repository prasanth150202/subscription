<?php

declare(strict_types=1);

namespace App\Routes;

use App\Config;
use App\Db;
use App\Http\Fields;
use App\Http\Request;
use App\Http\Response;
use App\Http\Security;
use App\Jobs\DailyCheck;
use App\Logger;
use App\Repo;
use App\Services\BasketError;
use App\Services\BasketSubscriptions;
use App\Services\Cancellation;
use App\Services\ManageLink;
use App\Services\Plans;
use App\Services\Razorpay;
use App\Services\RazorpayError;
use App\Services\Shopify;
use App\Services\ShopifyToken;

/**
 * /admin pages, behind HTTP Basic auth.
 *
 * - GET  /admin                              subscriptions, filtered by status group and search
 * - GET  /admin/subscriptions/{id}           one subscription: basket, payments, orders, actions
 * - GET  /admin/new, POST /admin/subscriptions   create a subscription and get its payment link
 * - POST /admin/subscriptions/{id}/edit      change customer details and address for future orders
 * - POST /admin/subscriptions/{id}/{cancel|pause|resume|sync|delete}
 * - GET  /admin/plans                        Razorpay plans the server created, with usage
 */
final class Admin
{
    /** Razorpay subscription statuses: label, colour class and the filter tab they belong to. */
    private const STATUSES = [
        'created' => ['Draft – not paid yet', 'muted', 'draft'],
        'authenticated' => ['Authorised – first charge due', 'info', 'active'],
        'active' => ['Active', 'good', 'active'],
        'pending' => ['Payment retrying', 'warn', 'problems'],
        'halted' => ['Halted – payments failed', 'bad', 'problems'],
        'paused' => ['Paused', 'info', 'paused'],
        'cancelled' => ['Cancelled', 'muted', 'ended'],
        'completed' => ['Completed', 'muted', 'ended'],
        'expired' => ['Expired – never paid', 'muted', 'ended'],
    ];

    private const GROUPS = [
        'all' => 'All',
        'active' => 'Active',
        'draft' => 'Drafts',
        'problems' => 'Payment problems',
        'paused' => 'Paused',
        'ended' => 'Ended',
    ];

    private const STATES = [
        'AN' => 'Andaman and Nicobar Islands', 'AP' => 'Andhra Pradesh', 'AR' => 'Arunachal Pradesh', 'AS' => 'Assam',
        'BR' => 'Bihar', 'CH' => 'Chandigarh', 'CG' => 'Chhattisgarh', 'DN' => 'Dadra and Nagar Haveli', 'DD' => 'Daman and Diu',
        'DL' => 'Delhi', 'GA' => 'Goa', 'GJ' => 'Gujarat', 'HR' => 'Haryana', 'HP' => 'Himachal Pradesh',
        'JK' => 'Jammu and Kashmir', 'JH' => 'Jharkhand', 'KA' => 'Karnataka', 'KL' => 'Kerala', 'LA' => 'Ladakh',
        'LD' => 'Lakshadweep', 'MP' => 'Madhya Pradesh', 'MH' => 'Maharashtra', 'MN' => 'Manipur', 'ML' => 'Meghalaya',
        'MZ' => 'Mizoram', 'NL' => 'Nagaland', 'OR' => 'Odisha', 'PY' => 'Puducherry', 'PB' => 'Punjab', 'RJ' => 'Rajasthan',
        'SK' => 'Sikkim', 'TN' => 'Tamil Nadu', 'TS' => 'Telangana', 'TR' => 'Tripura', 'UP' => 'Uttar Pradesh',
        'UK' => 'Uttarakhand', 'WB' => 'West Bengal',
    ];

    /** HTTP Basic auth: any , the password must equal ADMIN_PASSWORD. Returns false after sending a 401. */
    private const SHOP_COOKIE = 'admin_shop';
    private const SHOP_PATTERN = '/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/';

    /** GET /admin/store?shop=…: picks the store the admin pages show ("" = all stores), then goes back. */
    public static function store(Request $request): void
    {
        $shop = is_string($_GET['shop'] ?? null) ? trim($_GET['shop']) : '';
        $valid = $shop === '' || (preg_match(self::SHOP_PATTERN, $shop) && isset(Repo::shops()[$shop]));
        if ($valid) {
            setcookie(self::SHOP_COOKIE, $shop, [
                'expires' => $shop === '' ? time() - 3600 : time() + 365 * 86400,
                'path' => '/admin', 'httponly' => true, 'samesite' => 'Lax',
                'secure' => str_starts_with(Config::str('APP_URL'), 'https://'),
            ]);
        }
        // Back to the page the picker was on (admin pages send their own address as Referer).
        $back = parse_url((string) ($request->header('referer') ?? ''));
        $path = ($back['path'] ?? '') === '/admin' || str_starts_with($back['path'] ?? '', '/admin/') ? $back['path'] : '/admin';
        $query = isset($back['query']) ? '?' . $back['query'] : '';
        Response::redirect($path === '/admin/store' ? '/admin' : $path . $query);
    }

    /** "80e9ef-8d.myshopify.com" → "80e9ef-8d" (+ "· current" for the store this app uses now). */
    private static function shopLabel(string $domain): string
    {
        return preg_replace('/\.myshopify\.com$/', '', $domain) . ($domain === Config::str('SHOPIFY_STORE_DOMAIN') ? ' · current' : '');
    }

    /** The store picker in the header. */
    private static function shopPicker(): string
    {
        $options = '<option value="">All stores</option>';
        foreach (Repo::shops() as $domain => $n) {
            $options .= '<option value="' . self::e($domain) . '"' . ($domain === Repo::$shop ? ' selected' : '') . '>'
                . self::e(self::shopLabel($domain)) . ' (' . $n . ')</option>';
        }
        return '<form class="shop" method="get" action="/admin/store"><label>Store <select name="shop" data-autosubmit>' . $options
            . '</select></label><button class="small">Show</button></form>';
    }

    private const SESSION_COOKIE = 'admin_session';
    private const SESSION_IDLE = 2 * 3600;      // signed out after 2 hours without using the admin
    private const SESSION_MAX = 12 * 3600;      // and always after 12 hours

    /**
     * Every /admin page needs a signed-in session (the login page itself excepted). Pages send you to the
     * login page; the JSON API answers 401.
     */
    public static function requireAdmin(Request $request): bool
    {
        $path = $request->path;
        if ($path === '/admin/login') {
            return true;
        }
        // Only the login page's session counts. (The old browser password pop-up is gone: browsers
        // resend those details by themselves, so "Log out" could never really sign out.)
        if (!self::validSession()) {
            if (str_starts_with($path, '/admin/api/')) {
                Response::json(['error' => 'Login required'], 401);
            } else {
                $next = $request->method === 'GET' ? ($_SERVER['REQUEST_URI'] ?? '/admin') : '/admin';
                Response::redirect('/admin/login' . ($next !== '/admin' ? '?next=' . rawurlencode($next) : ''));
            }
            return false;
        }
        // The store picked in the header (remembered in a cookie) filters every list.
        $shop = is_string($_COOKIE[self::SHOP_COOKIE] ?? null) ? $_COOKIE[self::SHOP_COOKIE] : '';
        Repo::$shop = preg_match(self::SHOP_PATTERN, $shop) ? $shop : null;
        return true;
    }

    /** GET /admin/login: the sign-in form. POST: checks the password and starts a session. */
    public static function login(Request $request): void
    {
        $next = is_string($_GET['next'] ?? $_POST['next'] ?? null) ? (string) ($_GET['next'] ?? $_POST['next']) : '/admin';
        // Only back into the admin, never to another site.
        if (!preg_match('#^/admin(/[A-Za-z0-9/_.?=&%-]*)?$#', $next) || str_starts_with($next, '/admin/login')) {
            $next = '/admin';
        }
        $error = '';
        if ($request->method === 'POST') {
            if (!Security::rateLimit($request, 'admin-login', 10, 900)) {
                return;
            }
            $user = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
            $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
            if (self::checkLogin($user, $password)) {
                Logger::info('Admin signed in');
                self::issueSession(time());
                Response::redirect($next);
                return;
            }
            Logger::warn('Admin sign-in failed');
            usleep(400000);
            $error = 'Wrong ' . (Config::str('ADMIN_USER') !== '' ? 'username or password' : 'password') . '. Please try again.';
        } elseif (self::validSession()) {
            Response::redirect($next);
            return;
        }
        $signedOut = isset($_GET['signed_out']);
        $needUser = Config::str('ADMIN_USER') !== '';
        Response::html('<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex"><title>Sign in · Subscriptions admin</title><style>
  :root { --ink:#1a1a1a; --muted:#667085; --line:#e4e7ec; --bg:#f8f9fb; --bad:#b42318; --good:#067647; }
  * { box-sizing: border-box; }
  body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; background: var(--bg); color: var(--ink); font: 15px/1.5 system-ui, -apple-system, Segoe UI, sans-serif; }
  main { width: 100%; max-width: 360px; background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 28px 24px; box-shadow: 0 1px 3px rgba(16,24,40,.08); }
  h1 { font-size: 20px; margin: 0 0 4px; } p { margin: 0 0 18px; color: var(--muted); font-size: 14px; }
  label { display: block; font-weight: 600; font-size: 13px; margin-bottom: 14px; }
  input { display: block; width: 100%; margin-top: 6px; padding: 10px 12px; border: 1px solid var(--line); border-radius: 8px; font: inherit; }
  input:focus { outline: 2px solid #175cd3; outline-offset: -1px; }
  button { width: 100%; padding: 11px; border: 0; border-radius: 8px; background: var(--ink); color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
  .msg { padding: 10px 12px; border-radius: 8px; font-size: 14px; margin-bottom: 16px; }
  .bad { background: #fef3f2; color: var(--bad); } .good { background: #ecfdf3; color: var(--good); }
</style></head><body><main>
<h1>Subscriptions admin</h1><p>Sign in to continue.</p>'
            . ($error !== '' ? '<div class="msg bad" role="alert">' . self::e($error) . '</div>' : '')
            . ($signedOut && $error === '' ? '<div class="msg good">You have signed out.</div>' : '')
            . (isset($_GET['expired']) && $error === '' ? '<div class="msg bad">Your session ended. Please sign in again.</div>' : '')
            . '<form method="post" action="/admin/login"><input type="hidden" name="next" value="' . self::e($next) . '">'
            . ($needUser ? '<label>Username<input name="username" autocomplete="username" required autofocus></label>' : '')
            . '<label>Password<input type="password" name="password" autocomplete="current-password" required' . ($needUser ? '' : ' autofocus') . '></label>'
            . '<button>Sign in</button></form></main></body></html>', $error !== '' ? 401 : 200);
    }

    /** POST /admin/logout */
    public static function logout(Request $request): void
    {
        self::sessionCookie('', time() - 3600);
        Logger::info('Admin signed out');
        Response::redirect('/admin/login?signed_out=1');
    }

    /** Password (and username, when ADMIN_USER is set), compared in constant time. */
    private static function checkLogin(string $user, string $password): bool
    {
        $passOk = hash_equals(hash('sha256', Config::str('ADMIN_PASSWORD'), true), hash('sha256', $password, true));
        $wantUser = Config::str('ADMIN_USER');
        $userOk = $wantUser === '' || hash_equals(hash('sha256', $wantUser, true), hash('sha256', $user, true));
        return $passOk && $userOk;
    }

    /**
     * The session is a signed cookie: "signed in at | last used". The key includes the admin password,
     * so changing ADMIN_PASSWORD signs everyone out. Each request slides "last used" forward.
     */
    private static function validSession(): bool
    {
        $raw = is_string($_COOKIE[self::SESSION_COOKIE] ?? null) ? $_COOKIE[self::SESSION_COOKIE] : '';
        if (!preg_match('/^(\d{10})\.(\d{10})\.([a-f0-9]{64})$/', $raw, $m) || !hash_equals(self::sessionSig($m[1] . '.' . $m[2]), $m[3])) {
            return false;
        }
        $now = time();
        if ((int) $m[1] < $now - self::SESSION_MAX || (int) $m[2] < $now - self::SESSION_IDLE) {
            return false;
        }
        if ((int) $m[2] < $now - 60) {
            self::issueSession((int) $m[1]);
        }
        return true;
    }

    private static function issueSession(int $signedInAt): void
    {
        $value = $signedInAt . '.' . time();
        self::sessionCookie($value . '.' . self::sessionSig($value), min($signedInAt + self::SESSION_MAX, time() + self::SESSION_IDLE));
    }

    private static function sessionSig(string $value): string
    {
        $key = hash_hmac('sha256', 'admin-session|' . Config::str('ADMIN_USER') . '|' . Config::str('ADMIN_PASSWORD'), Config::str('RAZORPAY_KEY_SECRET'), true);
        return hash_hmac('sha256', $value, $key);
    }

    private static function sessionCookie(string $value, int $expires): void
    {
        // Lax, not Strict: Shopify's connect step returns to /admin/shopify/callback from another site.
        // Cross-site POSTs are refused by sameOriginPosts().
        setcookie(self::SESSION_COOKIE, $value, [
            'expires' => $expires, 'path' => '/admin', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => str_starts_with(Config::str('APP_URL'), 'https://'),
        ]);
    }

    /** Browsers resend Basic auth on cross-site form posts, so POSTs must come from this site. */
    public static function sameOriginPosts(Request $request): bool
    {
        // The site-wide "no-referrer" policy makes browsers send "Origin: null" (and no Referer) on form
        // posts, so admin pages send their origin to themselves (and to nobody else).
        header('Referrer-Policy: same-origin');
        if ($request->method !== 'POST') {
            return true;
        }
        // Modern browsers say directly whether the request came from this site.
        $fetchSite = $request->header('sec-fetch-site');
        if ($fetchSite === 'same-origin') {
            return true;
        }
        if ($fetchSite === 'cross-site' || $fetchSite === 'same-site') {
            Response::text('Cross-site request blocked', 403);
            return false;
        }
        $source = $request->header('origin') ?? $request->header('referer');
        $parts = $source ? parse_url($source) : false;
        if (is_array($parts) && isset($parts['host'])) {
            $host = strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
            if ($host === strtolower((string) $request->header('host'))) {
                return true;
            }
        }
        Response::text('Cross-site request blocked', 403);
        return false;
    }

    // ---------------------------------------------------------------- list

    /** GET /admin */
    public static function index(Request $request): void
    {
        $group = is_string($_GET['status'] ?? null) && isset(self::GROUPS[$_GET['status']]) ? $_GET['status'] : 'all';
        $search = is_string($_GET['q'] ?? null) ? trim(mb_substr($_GET['q'], 0, 100)) : '';

        $counts = Repo::statusCounts();
        $groupCounts = array_fill_keys(array_keys(self::GROUPS), 0);
        foreach ($counts as $status => $n) {
            $groupCounts['all'] += $n;
            if (isset(self::STATUSES[$status])) {
                $groupCounts[self::STATUSES[$status][2]] += $n;
            }
        }

        $statuses = $group === 'all' ? null : array_keys(array_filter(self::STATUSES, static fn ($s) => $s[2] === $group));
        $subs = Repo::searchSubscriptions($statuses, $search, 300);
        $items = Repo::itemsForSubscriptions(array_column($subs, 'id'));
        $payments = Repo::paymentCounts();

        $tabs = '';
        foreach (self::GROUPS as $key => $label) {
            $query = http_build_query(array_filter(['status' => $key === 'all' ? null : $key, 'q' => $search ?: null]));
            $tabs .= '<a class="tab' . ($key === $group ? ' on' : '') . '" href="/admin' . ($query ? "?$query" : '') . '">'
                . self::e($label) . ' <span class="count">' . $groupCounts[$key] . '</span></a>';
        }

        $rows = '';
        foreach ($subs as $s) {
            $lines = $items[$s['id']] ?? [];
            $paid = $payments[$s['id']]['paid'] ?? 0;
            $missing = $payments[$s['id']]['missing'] ?? 0;
            $charges = $s['planMonths'] ? "$paid of {$s['planMonths']}" : (string) $paid;
            if ($missing) {
                $charges .= ' <span class="bad">(' . $missing . ' without order)</span>';
            }
            $rows .= '<tr>
                <td><a href="/admin/subscriptions/' . $s['id'] . '"><strong>' . self::e($s['name']) . '</strong></a>
                    <br><span class="muted">' . self::e($s['email']) . ' · ' . self::e($s['phone']) . '</span></td>
                <td>' . self::planText($s) . '<br><span class="muted">' . self::e(self::basketSummary($lines, $s)) . '</span></td>
                <td>' . ($s['monthlyAmountPaise'] ? self::money($s['monthlyAmountPaise']) . '<span class="muted">/mo</span>' : '—') . '</td>
                <td>' . self::badge($s['status']) . '</td>
                <td>' . $charges . '</td>
                <td>' . self::formatDate($s['nextChargeAt']) . '</td>
                <td>' . self::formatDate($s['createdAt']) . (Repo::$shop === null && !empty($s['shopDomain']) ? '<br><span class="muted">' . self::e(self::shopLabel($s['shopDomain'])) . '</span>' : '') . '</td>
                <td><a class="btn small" href="/admin/subscriptions/' . $s['id'] . '">Open</a></td>
              </tr>';
        }

        $body = self::flash() . '
            <div class="cards">' . self::card('Active', $groupCounts['active'], 'good') . self::card('Drafts', $groupCounts['draft'], 'muted')
            . self::card('Payment problems', $groupCounts['problems'], $groupCounts['problems'] ? 'bad' : 'muted')
            . self::card('Paused', $groupCounts['paused'], 'info') . self::card('Ended', $groupCounts['ended'], 'muted') . '</div>
            <div class="tabs">' . $tabs . '</div>
            <form class="search" method="get" action="/admin">'
            . ($group !== 'all' ? '<input type="hidden" name="status" value="' . self::e($group) . '">' : '') . '
              <input type="search" name="q" value="' . self::e($search) . '" placeholder="Search name, email, phone or sub_…">
              <button>Search</button>' . ($search !== '' ? ' <a href="/admin' . ($group !== 'all' ? '?status=' . $group : '') . '">Clear</a>' : '') . '
            </form>
            <div class="table-wrap"><table><thead><tr><th>Customer</th><th>Plan</th><th>Monthly</th><th>Status</th>
            <th>Charges</th><th>Next charge</th><th>Created</th><th></th></tr></thead>
            <tbody>' . ($rows ?: '<tr><td colspan="8" class="muted">No subscriptions here.</td></tr>') . '</tbody></table></div>
            <p class="muted">Showing up to 300, newest first. JSON: <a href="/admin/api/subscriptions">/admin/api/subscriptions</a></p>';

        Response::html(self::page('Subscriptions', $body, 'subs'));
    }

    // ---------------------------------------------------------------- detail

    /** GET /admin/subscriptions/{id} */
    public static function show(Request $request, string $id): void
    {
        $s = Repo::subscriptionById((int) $id);
        if (!$s) {
            Response::html(self::page('Not found', '<p>Subscription not found. <a href="/admin">Back</a></p>', 'subs'), 404);
            return;
        }
        $lines = Repo::subscriptionItems($s['id']);
        $payments = Repo::paymentsForSubscription($s['id']);

        // Live numbers from Razorpay (paid count, link for drafts); the page still works without them.
        $rz = null;
        $rzError = null;
        try {
            $rz = Razorpay::fetchSubscription($s['razorpaySubscriptionId']);
        } catch (RazorpayError $error) {
            $rzError = $error->getMessage();
        }

        $base = '/admin/subscriptions/' . $s['id'];
        $status = $s['status'];
        $final = in_array($status, Repo::FINAL_STATUSES, true);

        // Actions that make sense for this status.
        $actions = self::action("$base/sync", 'Sync from Razorpay', null, 'Reload the status and next charge date from Razorpay.');
        if ($status === 'active') {
            $actions .= self::action("$base/pause", 'Pause', 'Pause this subscription now? No charges until you resume it.');
        }
        if ($status === 'paused') {
            $actions .= self::action("$base/resume", 'Resume', 'Resume charging this subscription?');
        }
        if (in_array($status, ['active', 'authenticated'], true) && !$s['cancelRequestedAt']) {
            $actions .= self::action("$base/cancel", 'Cancel at cycle end', 'Cancel after the current month? The customer is not charged again after that.', null, ['when' => 'cycle_end']);
        }
        if (!$final) {
            $actions .= self::action("$base/cancel", 'Cancel now', 'Cancel this subscription immediately? This cannot be undone.', null, ['when' => 'now'], 'danger');
        }
        // The latest order hasn't shipped: cancel it and refund (also after the subscription has ended).
        $refundable = Cancellation::refundableOrder($s);
        if ($refundable) {
            $label = 'Cancel order ' . ($refundable['orderName'] ?? '') . ' and refund ' . self::money($refundable['amountPaise']);
            $actions .= self::action("$base/refund", $label, $label . '? The subscription is also cancelled now if it is still running. The customer is not emailed.', null, [], 'danger');
        }
        if (!$payments && in_array($status, ['created', 'cancelled', 'expired'], true)) {
            $actions .= self::action("$base/delete", 'Delete draft', 'Delete this unpaid subscription? It is cancelled in Razorpay first if needed, then removed from this list.', null, [], 'danger');
        }

        // Basket.
        $basket = '';
        if ($lines) {
            $subtotal = 0;
            $rows = '';
            foreach ($lines as $l) {
                $line = $l['unitPricePaise'] * $l['quantity'];
                $subtotal += $line;
                $rows .= '<tr><td>' . self::e($l['title']) . '</td><td>' . $l['quantity'] . '</td><td>' . self::money($l['unitPricePaise'])
                    . '</td><td class="num">' . self::money($line) . '</td></tr>';
            }
            $monthly = $s['monthlyAmountPaise'] ?? $subtotal;
            $basket = '<table><thead><tr><th>Product</th><th>Qty</th><th>Unit price</th><th class="num">Line</th></tr></thead><tbody>' . $rows
                . '<tr><td colspan="3">Basket total</td><td class="num">' . self::money($subtotal) . '</td></tr>'
                . '<tr><td colspan="3">Plan discount (' . (int) $s['discountPercent'] . '%)</td><td class="num">−' . self::money($subtotal - $monthly) . '</td></tr>'
                . '<tr class="total"><td colspan="3">Charged every month</td><td class="num">' . self::money($monthly) . '</td></tr></tbody></table>'
                . '<p class="muted">Prices are locked at signup; every monthly order uses them.</p>';
        } else {
            $basket = '<p>Single product: <code>' . self::e($s['shopifyVariantId']) . '</code> on Razorpay plan <code>' . self::e($s['planId']) . '</code>.</p>';
        }

        // Payments and orders.
        $payRows = '';
        foreach ($payments as $i => $p) {
            $order = match (true) {
                (bool) $p['shopifyOrderName'] => self::e($p['shopifyOrderName']) . (!empty($p['orderCancelledAt']) ? ' <span class="muted">(cancelled)</span>' : ''),
                in_array($p['status'], ['refunded', 'refund_pending'], true) => '<span class="muted">None (refunded)</span>',
                default => '<span class="bad">No order yet</span> <span class="muted">(run the daily check)</span>',
            };
            if (!empty($p['razorpayRefundId'])) {
                $order .= '<br><span class="muted">Refund <code>' . self::e($p['razorpayRefundId']) . '</code></span>';
            }
            $payRows .= '<tr><td>' . ($i + 1) . '</td><td><code>' . self::e($p['razorpayPaymentId']) . '</code></td><td>' . self::money($p['amountPaise'])
                . '</td><td>' . self::e($p['status']) . '</td><td>' . self::formatDate($p['paidAt']) . '</td><td>' . $order . '</td></tr>';
        }
        $paymentsTable = '<table><thead><tr><th>#</th><th>Razorpay payment</th><th>Amount</th><th>Status</th><th>Paid</th><th>Shopify order</th></tr></thead>
            <tbody>' . ($payRows ?: '<tr><td colspan="6" class="muted">No payments yet.</td></tr>') . '</tbody></table>';

        // Facts.
        $a = $s['shippingAddress'] ?? [];
        $facts = [
            'Status' => self::badge($status),
            'Plan' => self::planText($s),
            'Charges' => $rz
                ? (int) ($rz['paid_count'] ?? 0) . ' paid of ' . (int) ($rz['total_count'] ?? 0) . ', ' . (int) ($rz['remaining_count'] ?? 0) . ' remaining'
                : count($payments) . ' paid',
            'Next charge' => self::formatDate($s['nextChargeAt']),
            'Razorpay subscription' => '<code>' . self::e($s['razorpaySubscriptionId']) . '</code>',
            'Razorpay plan' => '<code>' . self::e($s['planId']) . '</code>',
            'Shopify customer' => $s['shopifyCustomerId'] ? '<code>' . self::e($s['shopifyCustomerId']) . '</code>' : '<span class="muted">Created with the first order</span>',
            'Created' => self::formatDate($s['createdAt']),
            'Updated' => self::formatDate($s['updatedAt']),
        ];
        if ($s['cancelRequestedAt']) {
            $facts['Cancellation'] = 'Requested by ' . self::e((string) ($s['cancelledBy'] ?? 'unknown')) . ' on ' . self::formatDate($s['cancelRequestedAt'])
                . ($s['cancelEffectiveAt'] ? ', ends ' . self::formatDate($s['cancelEffectiveAt']) : '')
                . ($s['cancelReason'] ? '<br><span class="muted">Reason: ' . self::e($s['cancelReason']) . '</span>' : '');
        }
        $facts['Customer manage link'] = '<a href="' . self::e(ManageLink::url($s['razorpaySubscriptionId'])) . '" target="_blank" rel="noopener">Open</a>'
            . ' <span class="muted">(the link in the customer\'s emails; anyone with it can cancel)</span>';
        if ($rz && $status === 'created' && !empty($rz['short_url'])) {
            $facts['Payment link'] = '<a href="' . self::e($rz['short_url']) . '" target="_blank" rel="noopener">' . self::e($rz['short_url']) . '</a>'
                . '<br><span class="muted">Send this to the customer to pay and start the subscription.</span>';
        }
        $factsHtml = '';
        foreach ($facts as $label => $value) {
            $factsHtml .= '<dt>' . self::e($label) . '</dt><dd>' . $value . '</dd>';
        }

        $body = self::flash()
            . '<p><a href="/admin">← All subscriptions</a></p>
            <h1>' . self::e($s['name']) . ' ' . self::badge($status) . '</h1>
            <p class="muted">' . self::e($s['email']) . ' · ' . self::e($s['phone']) . '</p>'
            . ($rzError ? '<div class="notice">Could not load live details from Razorpay: ' . self::e($rzError) . '</div>' : '') . '
            <div class="actions">' . $actions . '</div>
            <div class="grid">
              <section><h2>Subscription</h2><dl>' . $factsHtml . '</dl></section>
              <section><h2>Basket</h2>' . $basket . '</section>
            </div>
            <section><h2>Payments and orders</h2>' . $paymentsTable . '</section>
            <section><h2>Customer and delivery address</h2>
              <p class="muted">Used for the next orders. Orders already created in Shopify don\'t change.</p>
              <form method="post" action="' . $base . '/edit" class="form">
                ' . self::customerFields([
                    'name' => $s['name'], 'email' => $s['email'], 'phone' => preg_replace('/^\+91/', '', (string) $s['phone']),
                    'address1' => $a['address1'] ?? '', 'address2' => $a['address2'] ?? '', 'city' => $a['city'] ?? '',
                    'provinceCode' => $a['provinceCode'] ?? '', 'zip' => $a['zip'] ?? '',
                ]) . '
                <div><button class="primary">Save changes</button></div>
              </form>
            </section>';

        Response::html(self::page($s['name'], $body, 'subs'));
    }

    // ---------------------------------------------------------------- actions

    /** POST /admin/subscriptions/{id}/cancel  (when=now|cycle_end) */
    public static function cancel(Request $request, string $id): void
    {
        $atCycleEnd = (($request->body() ?? [])['when'] ?? null) === 'cycle_end';
        if ($atCycleEnd) {
            $s = Repo::subscriptionById((int) $id);
            if (!$s) {
                Response::redirect('/admin?err=' . rawurlencode('Subscription not found.'));
                return;
            }
            try {
                // The admin's cycle-end button only stops future charges; refunds have their own button.
                $outcome = Cancellation::request($s, 'admin', null, false);
            } catch (RazorpayError $error) {
                self::back($s['id'], null, 'Razorpay: ' . $error->getMessage());
                return;
            }
            self::back($s['id'], [
                'scheduled' => 'Will be cancelled at the end of the current cycle.',
                'cancelled' => 'It was not active, so it was cancelled now.',
                'already_scheduled' => 'Already set to cancel at the end of the cycle.',
                'already_ended' => 'This subscription had already ended.',
            ][$outcome['result']]);
            return;
        }
        self::razorpayAction($id, static fn (array $s) => Razorpay::cancelSubscription($s['razorpaySubscriptionId'], $atCycleEnd),
            $atCycleEnd ? 'Will be cancelled at the end of the current cycle.' : 'Cancelled.');
    }

    /** POST /admin/subscriptions/{id}/pause */
    public static function pause(Request $request, string $id): void
    {
        self::razorpayAction($id, static fn (array $s) => Razorpay::pauseSubscription($s['razorpaySubscriptionId']), 'Paused.');
    }

    /** POST /admin/subscriptions/{id}/resume */
    public static function resume(Request $request, string $id): void
    {
        self::razorpayAction($id, static fn (array $s) => Razorpay::resumeSubscription($s['razorpaySubscriptionId']), 'Resumed.');
    }

    /** POST /admin/subscriptions/{id}/refund: cancel the unshipped latest order, refund it, and stop the subscription. */
    public static function refund(Request $request, string $id): void
    {
        $s = Repo::subscriptionById((int) $id);
        if (!$s) {
            Response::redirect('/admin?err=' . rawurlencode('Subscription not found.'));
            return;
        }
        $refundable = Cancellation::refundableOrder($s);
        if (!$refundable) {
            self::back($s['id'], null, 'Nothing to refund: the latest order has shipped, was already refunded, or could not be checked.');
            return;
        }
        try {
            if (!in_array($s['status'], Repo::FINAL_STATUSES, true)) {
                // Cancels now (the order is refundable, so no cycle-end) and refunds.
                $outcome = Cancellation::request($s, 'admin');
                $r = $outcome['refund'] ?? Cancellation::refundOrder($s, $refundable['payment'], 'admin');
            } else {
                $r = Cancellation::refundOrder($s, $refundable['payment'], 'admin');
            }
        } catch (RazorpayError $error) {
            self::back($s['id'], null, 'Razorpay: ' . $error->getMessage());
            return;
        }
        $text = 'Order ' . ($r['orderName'] ?? '(none)') . ': ' . ($r['orderCancelled'] || !$r['orderName'] ? 'cancelled' : 'NOT cancelled (see the log)')
            . '. Refund of ' . self::money($r['amountPaise']) . ': ' . ($r['refunded'] ? 'done' : 'FAILED (refund it in Razorpay)') . '.';
        $r['refunded'] && ($r['orderCancelled'] || !$r['orderName']) ? self::back($s['id'], $text) : self::back($s['id'], null, $text);
    }

    /** POST /admin/subscriptions/{id}/sync */
    public static function sync(Request $request, string $id): void
    {
        self::razorpayAction($id, static fn (array $s) => Razorpay::fetchSubscription($s['razorpaySubscriptionId']), 'Synced from Razorpay.');
    }

    /** POST /admin/subscriptions/{id}/delete: only unpaid drafts; cancelled in Razorpay first so the old link can't be paid. */
    public static function delete(Request $request, string $id): void
    {
        $s = Repo::subscriptionById((int) $id);
        if (!$s) {
            Response::redirect('/admin?err=' . rawurlencode('Subscription not found.'));
            return;
        }
        if (Repo::countPayments($s['id']) > 0) {
            self::back($s['id'], null, 'This subscription has payments, so it can\'t be deleted. Cancel it instead.');
            return;
        }
        try {
            $rz = Razorpay::fetchSubscription($s['razorpaySubscriptionId']);
            if (!in_array($rz['status'], Repo::FINAL_STATUSES, true)) {
                $rz = Razorpay::cancelSubscription($s['razorpaySubscriptionId'], false);
            }
            if ((int) ($rz['paid_count'] ?? 0) > 0) {
                self::back($s['id'], null, 'Razorpay shows payments for this subscription, so it was not deleted.');
                return;
            }
        } catch (RazorpayError $error) {
            // A draft that Razorpay doesn't know any more is safe to remove; anything else is not.
            if ($error->statusCode !== 400 && $error->statusCode !== 404) {
                self::back($s['id'], null, 'Razorpay: ' . $error->getMessage());
                return;
            }
        }
        Repo::deleteSubscription($s['id']);
        Logger::info('Admin deleted draft subscription', ['razorpaySubscriptionId' => $s['razorpaySubscriptionId']]);
        Response::redirect('/admin?msg=' . rawurlencode("Deleted draft {$s['razorpaySubscriptionId']}."));
    }

    /** POST /admin/subscriptions/{id}/edit */
    public static function edit(Request $request, string $id): void
    {
        $s = Repo::subscriptionById((int) $id);
        if (!$s) {
            Response::redirect('/admin?err=' . rawurlencode('Subscription not found.'));
            return;
        }
        $form = $request->body() ?? [];
        $fields = new Fields();
        $input = CreateSubscription::validateCustomer(self::customerBody($form), $fields);
        if (!$fields->ok()) {
            self::back($s['id'], null, 'Not saved: ' . self::fieldErrors($fields));
            return;
        }
        Repo::updateCustomer($s['id'], $input['name'], $input['email'], $input['phone'], $input['shippingAddress'], $input['email'] !== $s['email']);
        Logger::info('Admin updated subscription customer details', ['razorpaySubscriptionId' => $s['razorpaySubscriptionId']]);
        self::back($s['id'], 'Saved. The next orders use these details.');
    }

    // ---------------------------------------------------------------- create

    /** GET /admin/new */
    public static function newForm(Request $request): void
    {
        try {
            $products = Shopify::listActiveProducts();
        } catch (\Throwable $error) {
            Logger::error('Admin could not load products', ['err' => $error]);
            $products = [];
        }

        $rows = '';
        foreach ($products as $p) {
            foreach ($p['variants'] as $v) {
                $name = $p['title'] . ($v['title'] === 'Default Title' ? '' : ' – ' . $v['title']);
                $paise = (int) round((float) $v['price'] * 100);
                $rows .= '<tr' . ($v['availableForSale'] ? '' : ' class="muted"') . '><td>' . self::e($name) . '</td><td>' . self::money($paise) . '</td><td>'
                    . ($v['availableForSale']
                        ? '<input class="qty" type="number" min="0" max="99" value="0" name="qty[' . self::e($v['id']) . ']" data-price="' . $paise . '">'
                        : 'Sold out')
                    . '</td></tr>';
            }
        }

        $planOptions = '';
        foreach (Config::subscriptionPlans() as $months => $discount) {
            $planOptions .= '<option value="' . $months . '" data-discount="' . $discount . '"' . ($months === 6 ? ' selected' : '') . '>'
                . $months . ' months – ' . $discount . '% off</option>';
        }

        $body = self::flash() . '
            <h1>New subscription</h1>
            <p class="muted">Creates the subscription in Razorpay and gives you a payment link to send the customer.
              Prices come from Shopify and the discount from SUBSCRIPTION_PLANS, the same as the storefront.</p>
            <form method="post" action="/admin/subscriptions" class="form" id="new-sub">
              <section><h2>1. Products</h2>
                <div class="table-wrap"><table><thead><tr><th>Product</th><th>Price</th><th>Quantity</th></tr></thead>
                <tbody>' . ($rows ?: '<tr><td colspan="3" class="bad">Could not load products from Shopify.</td></tr>') . '</tbody></table></div>
              </section>
              <section><h2>2. Plan</h2>
                <label>Plan length <select name="planMonths" id="plan">' . $planOptions . '</select></label>
                <p class="summary" id="summary">Choose at least one product.</p>
              </section>
              <section><h2>3. Customer and delivery address</h2>' . self::customerFields([]) . '</section>
              <div><button class="primary">Create subscription and payment link</button></div>
            </form>';

        Response::html(self::page('New subscription', $body, 'new'));
    }

    /** POST /admin/subscriptions */
    public static function create(Request $request): void
    {
        $form = $request->body() ?? [];
        $fields = new Fields();
        $customer = CreateSubscription::validateCustomer(self::customerBody($form), $fields);

        $items = [];
        foreach ((array) ($form['qty'] ?? []) as $variantId => $qty) {
            $qty = (int) $qty;
            if ($qty > 0 && preg_match('#^gid://shopify/ProductVariant/\d+$#', (string) $variantId)) {
                $items[(string) $variantId] = min($qty, 99);
            }
        }
        if (!$items) {
            $fields->fail('items', 'Choose at least one product');
        }
        $months = (int) ($form['planMonths'] ?? 0);
        if (!isset(Config::subscriptionPlans()[$months])) {
            $fields->fail('planMonths', 'Choose a plan');
        }
        if (!$fields->ok()) {
            Response::redirect('/admin/new?err=' . rawurlencode('Not created: ' . self::fieldErrors($fields)));
            return;
        }

        try {
            $result = BasketSubscriptions::create($customer + ['items' => $items, 'planMonths' => $months, 'expectedMonthlyAmount' => null]);
        } catch (BasketError $error) {
            Response::redirect('/admin/new?err=' . rawurlencode('Not created: ' . $error->getMessage()));
            return;
        } catch (RazorpayError $error) {
            Response::redirect('/admin/new?err=' . rawurlencode('Razorpay: ' . $error->getMessage()));
            return;
        }
        $link = $result['rzSubscription']['short_url'] ?? '';
        self::back($result['id'], 'Created. Send the customer the payment link' . ($link ? ": $link" : ' shown below.'));
    }

    // ---------------------------------------------------------------- plans

    /** GET /admin/plans */
    /** GET /admin/cancellations: who cancelled, when, why, and what was refunded. */
    public static function cancellations(Request $request): void
    {
        $list = Repo::cancellations();
        $by = is_string($_GET['by'] ?? null) && in_array($_GET['by'], ['customer', 'admin'], true) ? $_GET['by'] : null;

        $counts = ['all' => count($list), 'customer' => 0, 'admin' => 0, 'ending' => 0, 'refunds' => 0];
        $refundedPaise = 0;
        $reasons = [];
        foreach ($list as $c) {
            $counts[$c['cancelledBy'] === 'admin' ? 'admin' : 'customer']++;
            if (!in_array($c['status'], Repo::FINAL_STATUSES, true)) {
                $counts['ending']++;
            }
            if ($c['refundId']) {
                $counts['refunds']++;
                $refundedPaise += (int) $c['refundAmountPaise'];
            }
            if ($c['cancelledBy'] !== 'admin') {
                // "Too expensive: free text" → group by the chosen option.
                $key = trim(explode(':', (string) ($c['cancelReason'] ?? ''), 2)[0]) ?: 'No reason given';
                $reasons[$key] = ($reasons[$key] ?? 0) + 1;
            }
        }
        arsort($reasons);

        $rows = '';
        foreach ($list as $c) {
            if ($by && ($c['cancelledBy'] === 'admin' ? 'admin' : 'customer') !== $by) {
                continue;
            }
            $ended = in_array($c['status'], Repo::FINAL_STATUSES, true);
            // Cancelled on the spot, or ended before its scheduled date (refunded early).
            $immediate = $c['cancelEffectiveAt'] === null || $c['cancelEffectiveAt'] === $c['cancelRequestedAt']
                || strtotime($c['cancelEffectiveAt']) > time();
            $outcome = match (true) {
                !$ended => '<span class="warn">Ends ' . self::formatDate($c['cancelEffectiveAt']) . '</span><br><span class="muted">active until then</span>',
                $immediate => '<span class="bad">Cancelled immediately</span>',
                default => '<span class="muted">Ended ' . self::formatDate($c['cancelEffectiveAt']) . '</span>',
            };
            $refund = $c['refundId'] || $c['orderCancelledAt']
                ? ($c['refundOrderName'] ? 'Order ' . self::e($c['refundOrderName']) . ($c['orderCancelledAt'] ? ' cancelled' : ' <span class="bad">NOT cancelled</span>') . '<br>' : '')
                    . ($c['refundId'] ? '<span class="good">' . self::money((int) $c['refundAmountPaise']) . ' refunded</span><br><code>' . self::e($c['refundId']) . '</code>' : '<span class="bad">Refund missing</span>')
                : '<span class="muted">No refund' . ($c['paymentCount'] ? ' (paid month kept)' : ' (never paid)') . '</span>';
            $rows .= '<tr>
                <td>' . self::formatDate($c['cancelRequestedAt']) . '</td>
                <td><a href="/admin/subscriptions/' . $c['id'] . '">' . self::e($c['name']) . '</a><br><span class="muted">' . self::e($c['email']) . '</span></td>
                <td>' . self::planText($c) . '<br><code class="muted">' . self::e($c['razorpaySubscriptionId']) . '</code></td>
                <td>' . ($c['cancelledBy'] === 'admin' ? 'Admin' : 'Customer') . '</td>
                <td>' . ($c['cancelReason'] ? self::e($c['cancelReason']) : '<span class="muted">—</span>') . '</td>
                <td>' . $outcome . '</td>
                <td>' . $refund . '</td>
            </tr>';
        }

        $reasonRows = '';
        foreach ($reasons as $reason => $n) {
            $reasonRows .= '<tr><td>' . self::e($reason) . '</td><td class="num">' . $n . '</td></tr>';
        }
        $tab = static fn (?string $key, string $label, int $n): string =>
            '<a class="tab' . ($by === $key ? ' on' : '') . '" href="/admin/cancellations' . ($key ? '?by=' . $key : '') . '">' . $label . ' (' . $n . ')</a>';

        $body = '<h1>Cancellations</h1>
            <div class="cards">' . self::card('Cancellations', $counts['all'], '') . self::card('By customers', $counts['customer'], 'info')
            . self::card('By admin', $counts['admin'], 'muted') . self::card('Ending after this month', $counts['ending'], 'warn')
            . '<div class="card"><div class="card-n good">' . self::money($refundedPaise) . '</div><div class="muted">Refunded (' . $counts['refunds'] . ' orders)</div></div></div>
            <div class="tabs">' . $tab(null, 'All', $counts['all']) . $tab('customer', 'Customers', $counts['customer']) . $tab('admin', 'Admin', $counts['admin']) . '</div>
            <div class="table-wrap"><table><thead><tr><th>Requested</th><th>Customer</th><th>Plan</th><th>By</th><th>Reason</th><th>Outcome</th><th>Order / refund</th></tr></thead>
            <tbody>' . ($rows ?: '<tr><td colspan="7" class="muted">No cancellations yet.</td></tr>') . '</tbody></table></div>
            <section style="margin-top:1rem"><h2>Why customers cancel</h2>
            <table><thead><tr><th>Reason</th><th class="num">Customers</th></tr></thead><tbody>'
            . ($reasonRows ?: '<tr><td colspan="2" class="muted">No customer cancellations yet.</td></tr>') . '</tbody></table></section>';
        Response::html(self::page('Cancellations', $body, 'cancellations'));
    }

    private const PAYMENT_STATUSES = [
        'captured' => ['Collected', 'good'],
        'authorized' => ['Authorised – being collected', 'info'],
        'created' => ['Started – not paid', 'muted'],
        'failed' => ['Failed', 'bad'],
        'refunded' => ['Refunded', 'warn'],
        'refund_pending' => ['Refund pending', 'bad'],
    ];

    /** GET /admin/payments: payment tracker – money collected, every payment, upcoming charges, failing payments. */
    public static function payments(Request $request): void
    {
        $show = is_string($_GET['show'] ?? null) && in_array($_GET['show'], ['collected', 'refunded', 'attention'], true) ? $_GET['show'] : null;
        $q = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
        $list = self::syncRefundStatuses(Repo::paymentTracker());
        $totals = Repo::paymentTotals();
        $days = in_array((int) ($_GET["days"] ?? 35), [7, 35, 90], true) ? (int) ($_GET["days"] ?? 35) : 35;
        $upcoming = Repo::upcomingCharges(max($days, 7));
        $failing = Repo::failingSubscriptions();

        // Needs attention: money taken but no order, refund stuck, or stuck in authorised for over an hour.
        $attention = static fn (array $p): bool =>
            ($p['status'] === 'captured' && !$p['shopifyOrderName'] && !$p['orderCancelledAt'])
            || $p['status'] === 'refund_pending'
            || $p['refundStatus'] === 'failed'
            || ($p['status'] === 'authorized' && strtotime((string) $p['paidAt']) < time() - 3600);
        $groupOf = static fn (array $p): string => match (true) {
            $attention($p) => 'attention',
            $p['razorpayRefundId'] !== null || $p['status'] === 'refunded' => 'refunded',
            $p['status'] === 'captured' => 'collected',
            default => 'other',
        };
        $counts = ['all' => count($list), 'collected' => 0, 'refunded' => 0, 'attention' => 0];
        foreach ($list as $p) {
            $g = $groupOf($p);
            if (isset($counts[$g])) {
                $counts[$g]++;
            }
        }
        $dueSoon = 0;
        $dueWeekPaise = 0;
        foreach ($upcoming as $u) {
            if (strtotime($u['nextChargeAt']) < time() + 7 * 86400) {
                $dueSoon++;
                $dueWeekPaise += (int) $u['monthlyAmountPaise'];
            }
        }

        $rows = '';
        foreach ($list as $p) {
            if ($show && $groupOf($p) !== $show) {
                continue;
            }
            if ($q !== '' && stripos($p['name'] . ' ' . $p['email'] . ' ' . $p['razorpayPaymentId'] . ' ' . $p['shopifyOrderName'] . ' ' . $p['razorpaySubscriptionId'], $q) === false) {
                continue;
            }
            [$label, $class] = self::PAYMENT_STATUSES[$p['status']] ?? [$p['status'], 'muted'];
            $order = match (true) {
                (bool) $p['shopifyOrderName'] => self::e($p['shopifyOrderName']) . ($p['orderCancelledAt'] ? ' <span class="muted">(cancelled)</span>' : ''),
                $p['status'] === 'captured' => '<span class="bad">No order yet</span>',
                default => '<span class="muted">—</span>',
            };
            $refund = $p['razorpayRefundId'] ? self::refundCell($p) : '';
            $rows .= '<tr' . ($attention($p) ? ' class="attn"' : '') . '>
                <td>' . self::formatDate($p['paidAt']) . '</td>
                <td><a href="/admin/subscriptions/' . $p['subscriptionId'] . '">' . self::e($p['name']) . '</a><br><span class="muted">' . self::e($p['email']) . '</span></td>
                <td class="num">' . self::money($p['amountPaise']) . '</td>
                <td>' . $p['chargeNo'] . ($p['planMonths'] ? ' of ' . $p['planMonths'] : '') . '</td>
                <td><span class="badge ' . $class . '">' . self::e($label) . '</span>' . ($refund ? '<br>' . $refund : '') . '</td>
                <td>' . $order . '</td>
                <td><code class="muted">' . self::e($p['razorpayPaymentId']) . '</code></td>
            </tr>';
        }

        $upRows = '';
        foreach ($upcoming as $u) {
            $overdue = strtotime($u['nextChargeAt']) < time();
            $upRows .= '<tr>
                <td>' . ($overdue ? '<span class="warn">' . self::formatDate($u['nextChargeAt']) . '</span><br><span class="muted">waiting for Razorpay</span>' : self::formatDate($u['nextChargeAt'])) . '</td>
                <td><a href="/admin/subscriptions/' . $u['id'] . '">' . self::e($u['name']) . '</a><br><span class="muted">' . self::e($u['email']) . '</span></td>
                <td class="num">' . ($u['monthlyAmountPaise'] !== null ? self::money($u['monthlyAmountPaise']) : '—') . '</td>
                <td>' . ($u['paid'] + 1) . ($u['planMonths'] ? ' of ' . $u['planMonths'] : '') . '</td>
                <td>' . self::badge($u['status']) . '</td>
            </tr>';
        }

        $failRows = '';
        foreach ($failing as $f) {
            $failRows .= '<tr>
                <td><a href="/admin/subscriptions/' . $f['id'] . '">' . self::e($f['name']) . '</a><br><span class="muted">' . self::e($f['email']) . '</span></td>
                <td class="num">' . ($f['monthlyAmountPaise'] !== null ? self::money($f['monthlyAmountPaise']) : '—') . '</td>
                <td>' . ($f['paid'] + 1) . ($f['planMonths'] ? ' of ' . $f['planMonths'] : '') . '</td>
                <td>' . self::badge($f['status']) . '<br><span class="muted">since ' . self::formatDate($f['updatedAt']) . '</span></td>
                <td>' . ($f['status'] === 'pending' ? 'Razorpay is retrying. The customer was emailed.' : 'Razorpay stopped retrying. Contact the customer.') . '</td>
            </tr>';
        }

        $tab = static function (?string $key, string $label, int $n) use ($show, $q): string {
            $query = array_filter(['show' => $key, 'q' => $q]);
            return '<a class="tab' . ($show === $key ? ' on' : '') . '" href="/admin/payments' . ($query ? '?' . http_build_query($query) : '') . '">' . $label . ' (' . $n . ')</a>';
        };
        $moneyCard = static fn (string $amount, string $label, string $class): string =>
            '<div class="card"><div class="card-n ' . $class . '">' . $amount . '</div><div class="muted">' . $label . '</div></div>';

        $body = '<h1>Payments</h1>
            <div class="cards">'
            . $moneyCard(self::money($totals['thisMonth'] ?? 0), 'Collected this month (' . ($totals['thisMonthCount'] ?? 0) . ')', 'good')
            . $moneyCard(self::money($totals['collected'] ?? 0), 'Collected in all', '')
            . $moneyCard(self::money($totals['refunded'] ?? 0), 'Refunded (' . ($totals['refundedCount'] ?? 0) . ')', 'warn')
            . $moneyCard(self::money($dueWeekPaise), 'Due in the next 7 days (' . $dueSoon . ')', 'info')
            . self::card('Need attention', $counts['attention'] + count($failing), $counts['attention'] + count($failing) ? 'bad' : 'muted')
            . '</div>'
            . ($failing ? '<section><h2>Failed monthly payments</h2>
                <div class="table-wrap"><table><thead><tr><th>Customer</th><th class="num">Amount</th><th>Charge</th><th>Status</th><th>What happens</th></tr></thead>
                <tbody>' . $failRows . '</tbody></table></div></section>' : '')
            . '<section><h2>Upcoming charges</h2>
                <div class="tabs">' . implode('', array_map(static fn (int $d): string => '<a class="tab' . ($d === $days ? ' on' : '') . '" href="/admin/payments?days=' . $d . '">Next ' . ($d === 35 ? '5 weeks' : $d . ' days') . '</a>', [7, 35, 90])) . '</div>
                <p class="muted">Razorpay takes these automatically. Each one becomes a new Shopify order.</p>
                <div class="table-wrap"><table><thead><tr><th>Due</th><th>Customer</th><th class="num">Amount</th><th>Charge</th><th>Status</th></tr></thead>
                <tbody>' . ($upRows ?: '<tr><td colspan="5" class="muted">Nothing due in this period.</td></tr>') . '</tbody></table></div></section>
            <section><h2>All payments</h2>
              <form class="search" method="get" action="/admin/payments">' . ($show ? '<input type="hidden" name="show" value="' . self::e($show) . '">' : '') . '
                <input name="q" value="' . self::e($q) . '" placeholder="Search name, email, order #, payment or subscription ID"><button>Search</button>'
                . ($q !== '' ? ' <a class="btn" href="/admin/payments' . ($show ? '?show=' . $show : '') . '">Clear</a>' : '') . '</form>
              <div class="tabs">' . $tab(null, 'All', $counts['all']) . $tab('collected', 'Collected', $counts['collected'])
                . $tab('refunded', 'Refunded', $counts['refunded']) . $tab('attention', 'Needs attention', $counts['attention']) . '</div>
              <div class="table-wrap"><table><thead><tr><th>Date</th><th>Customer</th><th class="num">Amount</th><th>Charge</th><th>Status</th><th>Shopify order</th><th>Payment ID</th></tr></thead>
              <tbody>' . ($rows ?: '<tr><td colspan="7" class="muted">No payments match.</td></tr>') . '</tbody></table></div>
              <p class="muted">Needs attention = money collected but no order yet, a refund that failed, or a payment authorised over an hour ago and not collected. The daily check retries missing orders.</p>
              <p class="muted">Refund status comes from Razorpay. <b>Sent to bank</b> = Razorpay has sent the money; it reaches the customer in 5–7 working days. The customer can give the <b>bank ref</b> (RRN for UPI, ARN for cards) to their bank to trace it. <b>Being processed</b> is checked again each time this page opens.</p>
            </section>';
        Response::html(self::page('Payments', $body, 'payments'));
    }

    private const REFUND_STATUSES = [
        'processed' => ['Sent to bank', 'good'],
        'pending' => ['Being processed', 'warn'],
        'created' => ['Being processed', 'warn'],
        'failed' => ['Refund FAILED – refund it in Razorpay', 'bad'],
        'not_found' => ['Not in this Razorpay account (made in test mode)', 'muted'],
    ];

    /** The refund part of a payment's status cell: amount, Razorpay's refund status, bank reference. */
    private static function refundCell(array $p): string
    {
        [$label, $class] = self::REFUND_STATUSES[$p['refundStatus'] ?? ''] ?? ['Status not checked yet', 'muted'];
        return '<span class="warn">' . self::money($p['amountPaise']) . ' refunded</span> <span class="muted">' . self::formatDate($p['refundedAt']) . '</span>'
            . '<br><span class="' . $class . '">' . self::e($label) . '</span>'
            . ($p['refundBankRef'] ? '<br><span class="muted">Bank ref</span> <code>' . self::e($p['refundBankRef']) . '</code>' : '')
            . '<br><code class="muted">' . self::e((string) $p['razorpayRefundId']) . '</code>';
    }

    /**
     * Asks Razorpay about refunds that aren't finished (or never checked), at most 10 per page load and
     * each at most every 10 minutes, and saves the answer. Processed and failed are final.
     */
    private static function syncRefundStatuses(array $list): array
    {
        $asked = 0;
        foreach ($list as $i => $p) {
            if (!$p['razorpayRefundId'] || in_array($p['refundStatus'], ['processed', 'failed', 'not_found'], true)
                || ($p['refundCheckedAt'] && strtotime($p['refundCheckedAt']) > time() - 600) || $asked >= 10) {
                continue;
            }
            $asked++;
            try {
                $r = Razorpay::fetchRefund($p['razorpayPaymentId'], (string) $p['razorpayRefundId']);
                $fields = [
                    'refundStatus' => isset($r['status']) ? (string) $r['status'] : null,
                    'refundBankRef' => Razorpay::refundBankRef($r) ?? $p['refundBankRef'],
                    'refundCheckedAt' => gmdate('Y-m-d\TH:i:s\Z'),
                ];
                Repo::updatePayment($p['id'], $fields);
                $list[$i] = array_merge($p, $fields);
            } catch (\Throwable $error) {
                // 400/404: this Razorpay account doesn't have the refund (made with the test keys) – final.
                // Anything else (network, 5xx): try again in 10 minutes.
                $missing = $error instanceof RazorpayError && in_array($error->statusCode, [400, 404], true);
                $fields = ['refundCheckedAt' => gmdate('Y-m-d\TH:i:s\Z')] + ($missing ? ['refundStatus' => 'not_found'] : []);
                Repo::updatePayment($p['id'], $fields);
                $list[$i] = array_merge($p, $fields);
                Logger::warn('Refund status check failed', ['refundId' => $p['razorpayRefundId'], 'err' => $error->getMessage()]);
            }
        }
        return $list;
    }

    /** GET /admin/shopify: how the app gets its Shopify token, a live check, and the Connect button. */
    public static function shopify(Request $request): void
    {
        $d = ShopifyToken::details();
        $check = null;
        $checkError = null;
        try {
            $check = Shopify::checkConnection();
        } catch (\Throwable $error) {
            $checkError = $error->getMessage();
        }
        $d = ShopifyToken::details(); // the check may have renewed the token
        $when = static function (?int $t): string {
            if ($t === null) {
                return '<span class="muted">—</span>';
            }
            $left = $t - time();
            $in = $left <= 0 ? 'expired' : ($left >= 86400 ? 'in ' . intdiv($left, 86400) . ' days' : 'in ' . intdiv($left, 3600) . 'h ' . intdiv($left % 3600, 60) . 'm');
            return self::formatDate(gmdate('c', $t)) . ' <span class="muted">(' . $in . ')</span>';
        };
        $mode = [
            'connected' => 'Connected (expiring token, renewed automatically with the refresh token)',
            'client_credentials' => 'Client credentials (24-hour token; only works when the app and the store are in the same organization)',
            'fixed' => 'Fixed token from SHOPIFY_ADMIN_TOKEN',
        ][$d['mode']];
        $status = $check
            ? '<span class="badge good">Working</span> ' . self::e($check['name']) . ' <span class="muted">(' . self::e($check['domain']) . ')</span>'
            : '<span class="badge bad">Not working</span><br><span class="bad">' . self::e($checkError) . '</span>';
        $scopes = $check ? implode(', ', $check['scopes']) : $d['scope'];
        $missing = $check ? array_diff(['read_products', 'write_customers', 'write_orders'], self::impliedScopes($check['scopes'])) : [];

        $rows = '<dt>Status</dt><dd>' . $status . '</dd>
            <dt>Store</dt><dd><code>' . self::e(Config::str('SHOPIFY_STORE_DOMAIN')) . '</code></dd>
            <dt>Method</dt><dd>' . self::e($mode) . '</dd>
            <dt>Scopes</dt><dd>' . ($scopes !== '' ? self::e($scopes) : '<span class="muted">—</span>')
                . ($missing ? '<br><span class="bad">Missing: ' . self::e(implode(', ', $missing)) . '</span>' : '') . '</dd>';
        if ($d['mode'] !== 'fixed') {
            $rows .= '<dt>Access token expires</dt><dd>' . $when($d['expiresAt']) . '</dd>';
        }
        if ($d['mode'] === 'connected') {
            $rows .= '<dt>Refresh token expires</dt><dd>' . $when($d['refreshExpiresAt']) . '<br><span class="muted">Moves forward every time the token is renewed (about every hour while the shop is in use).</span></dd>
                <dt>Connected</dt><dd>' . self::formatDate($d['connectedAt']) . '</dd>
                <dt>Last renewed</dt><dd>' . self::formatDate($d['updatedAt']) . '</dd>';
        }
        $canConnect = ShopifyToken::usesClientCredentials();
        $body = self::flash() . '<h1>Shopify connection</h1>
            <section><dl>' . $rows . '</dl>
              <div class="actions">' . ($canConnect
                ? '<a class="btn' . ($check ? '' : ' primary') . '" href="/admin/shopify/connect">' . ($d['mode'] === 'connected' ? 'Reconnect Shopify' : 'Connect Shopify') . '</a>'
                : '<span class="muted">Set SHOPIFY_CLIENT_ID and SHOPIFY_CLIENT_SECRET to connect.</span>') . '</div>
            </section>
            <section><h2>Connecting (one time)</h2>
              <ol>
                <li>In the Shopify Dev Dashboard, open the app → <b>Versions</b> → new version. Under <b>Redirect URLs</b> add<br><code>' . self::e(ShopifyToken::redirectUri()) . '</code><br>
                    Scopes: <code>' . self::e(str_replace(',', ', ', ShopifyToken::SCOPES)) . '</code>. Keep <b>Protected customer data</b> (Name, Email, Phone, Address). Release the version.</li>
                <li>Open this page on the live site (<code>' . self::e(Config::str('APP_URL')) . '/admin/shopify</code>) and click <b>Connect Shopify</b>.</li>
                <li>Approve the app on the Shopify page (log in to the store if asked). You come back here with “Connected”.</li>
              </ol>
              <p class="muted">The tokens are kept in the database, so the live site and local copies share them. Never paste them anywhere.
                If the refresh token ever expires (no Shopify use for 90 days) or the client secret is rotated, click Connect again; the admin gets an email when that is needed.</p>
            </section>';
        Response::html(self::page('Shopify', $body, 'shopify'));
    }

    /** GET /admin/shopify/connect: send the admin to Shopify's approval page. */
    public static function shopifyConnect(Request $request): void
    {
        if (!ShopifyToken::usesClientCredentials()) {
            Response::redirect('/admin/shopify?err=' . rawurlencode('Set SHOPIFY_CLIENT_ID and SHOPIFY_CLIENT_SECRET first.'));
            return;
        }
        $state = bin2hex(random_bytes(16));
        setcookie('shopify_oauth_state', $state, [
            'expires' => time() + 900, 'path' => '/admin/shopify', 'secure' => str_starts_with(Config::str('APP_URL'), 'https://'),
            'httponly' => true, 'samesite' => 'Lax',
        ]);
        Response::redirect(ShopifyToken::authorizeUrl($state), 302);
    }

    /** GET /admin/shopify/callback: Shopify sends the admin back here with a one-time code. */
    public static function shopifyCallback(Request $request): void
    {
        $query = array_filter($_GET, 'is_string');
        $state = $_COOKIE['shopify_oauth_state'] ?? '';
        setcookie('shopify_oauth_state', '', ['expires' => 1, 'path' => '/admin/shopify']);
        $fail = static fn (string $why) => Response::redirect('/admin/shopify?err=' . rawurlencode($why));
        if (!is_string($state) || $state === '' || !hash_equals($state, (string) ($query['state'] ?? ''))) {
            $fail('This approval did not start from this page (or took over 15 minutes). Click Connect Shopify again.');
            return;
        }
        if (!ShopifyToken::validCallback($query)) {
            $fail('Shopify\'s answer could not be verified (wrong store, old link, or the client secret in .env doesn\'t match the app).');
            return;
        }
        if (($query['code'] ?? '') === '') {
            $fail('Shopify did not send an approval code.');
            return;
        }
        try {
            $saved = ShopifyToken::connect($query['code']);
        } catch (\Throwable $error) {
            Logger::error('Shopify connect failed', ['err' => $error]);
            $fail('Shopify refused the approval: ' . $error->getMessage());
            return;
        }
        Response::redirect('/admin/shopify?msg=' . rawurlencode('Connected to Shopify. Scopes: ' . ($saved['scope'] ?: 'as configured on the app')
            . ($saved['refreshExpiresAt'] ? '. The token renews itself automatically.' : '. Shopify sent no refresh token, so this token does not expire.')));
    }

    /** write_x includes read_x. */
    private static function impliedScopes(array $scopes): array
    {
        $all = $scopes;
        foreach ($scopes as $scope) {
            if (str_starts_with($scope, 'write_')) {
                $all[] = 'read_' . substr($scope, 6);
            }
        }
        return array_unique($all);
    }

    /** GET /admin/plans: plan options, the Razorpay plans in use or retired, create and retire. */
    public static function plans(Request $request): void
    {
        $lengths = array_keys(Config::subscriptionPlans());
        $rows = '';
        foreach (Repo::plansWithUsage() as $p) {
            $mode = str_starts_with($p['razorpayKeyId'], 'rzp_live_') ? '<span class="good">Live</span>' : '<span class="muted">Test</span>';
            $retired = $p['retiredAt'] !== null;
            $state = $retired
                ? '<span class="badge muted">Retired</span><br><span class="muted">' . self::formatDate($p['retiredAt']) . '</span>'
                : '<span class="badge good">In use</span>';
            $action = $retired
                ? self::action('/admin/plans/' . $p['id'] . '/restore', 'Restore', 'Use this plan again for new subscriptions at this price and length?')
                : self::action('/admin/plans/' . $p['id'] . '/retire', 'Retire', 'Retire plan ' . $p['planId'] . '? New subscriptions at this price will get a new plan. The '
                    . $p['running'] . ' running subscription(s) on it keep being charged as now.', null, [], 'danger');
            $rows .= '<tr' . ($retired ? ' class="muted"' : '') . '>
                <td>' . self::e($p['name'] ?? $p['months'] . '-month subscription') . '<br><code>' . self::e($p['planId']) . '</code></td>
                <td>' . self::money($p['amountPaise']) . '<span class="muted">/mo</span></td>
                <td>' . $p['months'] . ' months<br><span class="muted">' . self::money($p['amountPaise'] * $p['months']) . ' in all</span></td>
                <td>' . $p['running'] . ' running / ' . $p['total'] . ' total</td>
                <td>' . ($p['createdBy'] === 'admin' ? 'Admin' : 'Automatic') . '<br><span class="muted">' . self::formatDate($p['createdAt']) . '</span></td>
                <td>' . $mode . '</td><td>' . $state . '</td><td>' . $action . '</td></tr>';
        }
        $discounts = '';
        foreach (Config::subscriptionPlans() as $months => $discount) {
            $discounts .= '<tr><td>' . $months . ' months</td><td>' . $discount . '% off</td><td>' . $months . ' monthly charges</td></tr>';
        }
        $lengthOptions = '';
        foreach ($lengths as $m) {
            $lengthOptions .= '<option value="' . $m . '">' . $m . ' months</option>';
        }

        $body = self::flash() . '<h1>Plans</h1>
            <section><h2>Create a plan</h2>
              <p class="muted">Creates the plan in Razorpay (monthly billing). Basket subscriptions whose monthly price and length match it will use it.
                The server also creates plans automatically when needed, so this is optional.</p>
              <form method="post" action="/admin/plans" class="form"><div class="fields">
                <label class="wide">Plan name <input name="name" required maxlength="100" placeholder="e.g. Glow box – 6 months"></label>
                <label>Monthly price (₹) <input name="amount" required inputmode="decimal" pattern="[0-9]+(\.[0-9]{1,2})?" placeholder="1499.00"></label>
                <label>Length <select name="months">' . $lengthOptions . '</select></label>
                <label class="wide">Description (optional) <input name="description" maxlength="255" placeholder="Shown on the Razorpay payment page"></label>
              </div>
                <div><button class="primary">Create plan in Razorpay</button></div>
              </form>
            </section>
            <section><h2>Razorpay plans</h2>
              <p class="muted">Razorpay doesn\'t allow plans to be edited or deleted. <b>Retire</b> stops new subscriptions using a plan
                (a new one is created when needed); subscriptions already on it keep running. To stop those, cancel them from their page.</p>
              <div class="table-wrap"><table><thead><tr><th>Plan</th><th>Monthly</th><th>Length</th><th>Subscriptions</th><th>Created</th><th>Mode</th><th>Status</th><th></th></tr></thead>
              <tbody>' . ($rows ?: '<tr><td colspan="8" class="muted">None yet.</td></tr>') . '</tbody></table></div>
            </section>
            <section><h2>Plan options on the store</h2>
              <p class="muted">From <code>SUBSCRIPTION_PLANS</code> in the server .env. The storefront must show the same numbers.</p>
              <table><thead><tr><th>Length</th><th>Discount</th><th>Billing</th></tr></thead><tbody>' . $discounts . '</tbody></table>
            </section>';
        Response::html(self::page('Plans', $body, 'plans'));
    }

    /** POST /admin/plans: create a plan in Razorpay. */
    public static function createPlan(Request $request): void
    {
        $form = $request->body() ?? [];
        $name = trim(strip_tags(is_string($form['name'] ?? null) ? $form['name'] : ''));
        $description = trim(strip_tags(is_string($form['description'] ?? null) ? $form['description'] : ''));
        $amount = is_string($form['amount'] ?? null) ? str_replace([',', '₹', ' '], '', $form['amount']) : '';
        $months = (int) ($form['months'] ?? 0);

        $back = static fn (?string $msg, ?string $err = null) => Response::redirect('/admin/plans?' . http_build_query(array_filter(['msg' => $msg, 'err' => $err])));
        if ($name === '' || mb_strlen($name) > 100) {
            $back(null, 'Enter a plan name (up to 100 characters).');
            return;
        }
        if (!preg_match('/^\d+(\.\d{1,2})?$/', $amount) || (float) $amount < 1 || (float) $amount > 500000) {
            $back(null, 'Enter a monthly price between ₹1 and ₹5,00,000, e.g. 1499 or 1499.50.');
            return;
        }
        if (!array_key_exists($months, Config::subscriptionPlans())) {
            $back(null, 'Choose one of the plan lengths offered on the store.');
            return;
        }
        $paise = (int) round(((float) $amount) * 100);
        try {
            $created = Plans::createFromAdmin($paise, $months, $name, mb_substr($description, 0, 255));
        } catch (BasketError $error) {
            $back(null, $error->getMessage());
            return;
        } catch (RazorpayError $error) {
            $back(null, 'Razorpay: ' . $error->getMessage());
            return;
        }
        $back($created['inUse']
            ? "Created {$created['planId']} (" . self::money($paise) . "/month, $months months). Baskets at this price will use it."
            : "Created {$created['planId']} in Razorpay, but another plan was saved for this price at the same moment and stays in use.");
    }

    /** POST /admin/plans/{id}/retire */
    public static function retirePlan(Request $request, string $id): void
    {
        $plan = Repo::planById((int) $id);
        if (!$plan) {
            Response::redirect('/admin/plans?err=' . rawurlencode('Plan not found.'));
            return;
        }
        Repo::retirePlan((int) $plan['id']);
        Logger::info('Admin retired plan', ['planId' => $plan['planId']]);
        Response::redirect('/admin/plans?msg=' . rawurlencode("Retired {$plan['planId']}. New subscriptions at this price get a new plan; existing ones keep running."));
    }

    /** POST /admin/plans/{id}/restore */
    public static function restorePlan(Request $request, string $id): void
    {
        $plan = Repo::planById((int) $id);
        if (!$plan) {
            Response::redirect('/admin/plans?err=' . rawurlencode('Plan not found.'));
            return;
        }
        if (!Repo::restorePlan((int) $plan['id'])) {
            Response::redirect('/admin/plans?err=' . rawurlencode('Another plan is in use for this price and length. Retire that one first.'));
            return;
        }
        Logger::info('Admin restored plan', ['planId' => $plan['planId']]);
        Response::redirect('/admin/plans?msg=' . rawurlencode("Restored {$plan['planId']}: new subscriptions at this price use it again."));
    }

    // ---------------------------------------------------------------- existing endpoints

    /** GET /admin/api/subscriptions */
    public static function apiSubscriptions(Request $request): void
    {
        $byId = [];
        foreach (Repo::allPayments() as $payment) {
            $byId[$payment['subscriptionId']][] = $payment;
        }
        $subs = Repo::latestSubscriptions(500);
        $items = Repo::itemsForSubscriptions(array_column($subs, 'id'));
        Response::json(array_map(
            static fn (array $s): array => $s + ['items' => $items[$s['id']] ?? [], 'payments' => $byId[$s['id']] ?? []],
            $subs
        ));
    }

    /** POST /admin/daily-check */
    public static function dailyCheck(Request $request): void
    {
        set_time_limit(0);
        $summary = DailyCheck::run();
        $list = static fn (array $items): string => $items
            ? '<ul>' . implode('', array_map(static fn ($i) => '<li>' . self::e($i) . '</li>', $items)) . '</ul>'
            : '<p>None.</p>';

        Response::html(self::page('Daily check', '<h1>Daily check finished</h1>
            <p>Checked ' . $summary['checked'] . ' subscriptions, ' . $summary['statusChanges'] . ' status changes,
               ' . $summary['missedPayments'] . ' missed payments recovered, ' . $summary['ordersCreated'] . ' orders created.</p>
            <h2>Payment problems</h2>' . $list($summary['needsAttention']) . '
            <h2>Errors</h2>' . $list($summary['errors']) . '
            <p><a href="/admin">Back to subscriptions</a></p>', 'subs'));
    }

    // ---------------------------------------------------------------- helpers

    /** Runs a Razorpay call for one subscription, saves the returned status, and goes back to its page. */
    private static function razorpayAction(string $id, callable $call, string $success): void
    {
        $s = Repo::subscriptionById((int) $id);
        if (!$s) {
            Response::redirect('/admin?err=' . rawurlencode('Subscription not found.'));
            return;
        }
        try {
            $rz = $call($s);
        } catch (RazorpayError $error) {
            self::back($s['id'], null, 'Razorpay: ' . $error->getMessage());
            return;
        }
        Repo::updateSubscription($s['id'], [
            'status' => (string) ($rz['status'] ?? $s['status']),
            'nextChargeAt' => Db::fromUnix($rz['charge_at'] ?? null),
        ]);
        Logger::info('Admin action', ['razorpaySubscriptionId' => $s['razorpaySubscriptionId'], 'result' => $success, 'status' => $rz['status'] ?? null]);
        self::back($s['id'], $success);
    }

    private static function back(int $id, ?string $message, ?string $error = null): void
    {
        $query = http_build_query(array_filter(['msg' => $message, 'err' => $error]));
        Response::redirect("/admin/subscriptions/$id" . ($query ? "?$query" : ''));
    }

    /** Form fields => the JSON shape CreateSubscription::validateCustomer expects. */
    private static function customerBody(array $form): array
    {
        $get = static fn (string $k): string => is_string($form[$k] ?? null) ? $form[$k] : '';
        return [
            'name' => $get('name'),
            'email' => $get('email'),
            'phone' => $get('phone'),
            'shippingAddress' => [
                'address1' => $get('address1'), 'address2' => $get('address2'), 'city' => $get('city'),
                'provinceCode' => $get('provinceCode'), 'zip' => $get('zip'),
            ],
        ];
    }

    private static function fieldErrors(Fields $fields): string
    {
        $parts = [];
        foreach ((array) $fields->errors() as $field => $messages) {
            $parts[] = preg_replace('/^shippingAddress\./', '', (string) $field) . ': ' . implode(', ', $messages);
        }
        return implode('; ', $parts);
    }

    /** @param array<string, string> $v */
    private static function customerFields(array $v): string
    {
        $val = static fn (string $k): string => self::e($v[$k] ?? '');
        $states = '<option value="">Select state</option>';
        foreach (self::STATES as $code => $name) {
            $states .= '<option value="' . $code . '"' . (($v['provinceCode'] ?? '') === $code ? ' selected' : '') . '>' . self::e($name) . '</option>';
        }
        return '<div class="fields">
            <label class="wide">Full name <input name="name" required maxlength="100" value="' . $val('name') . '"></label>
            <label>Email <input name="email" type="email" required maxlength="120" value="' . $val('email') . '"></label>
            <label>Mobile (10 digits) <input name="phone" required inputmode="numeric" pattern="[6-9][0-9]{9}" maxlength="10" value="' . $val('phone') . '"></label>
            <label class="wide">Address line 1 <input name="address1" required maxlength="200" value="' . $val('address1') . '"></label>
            <label class="wide">Address line 2 (optional) <input name="address2" maxlength="200" value="' . $val('address2') . '"></label>
            <label>City <input name="city" required maxlength="100" value="' . $val('city') . '"></label>
            <label>PIN code <input name="zip" required inputmode="numeric" pattern="[0-9]{6}" maxlength="6" value="' . $val('zip') . '"></label>
            <label class="wide">State <select name="provinceCode" required>' . $states . '</select></label>
          </div>';
    }

    /** A one-button POST form; `confirm` asks first (handled by /admin.js). */
    private static function action(string $url, string $label, ?string $confirm, ?string $title = null, array $hidden = [], string $class = ''): string
    {
        $inputs = '';
        foreach ($hidden as $name => $value) {
            $inputs .= '<input type="hidden" name="' . self::e($name) . '" value="' . self::e($value) . '">';
        }
        return '<form method="post" action="' . self::e($url) . '"' . ($confirm ? ' data-confirm="' . self::e($confirm) . '"' : '') . '>'
            . $inputs . '<button class="' . $class . '"' . ($title ? ' title="' . self::e($title) . '"' : '') . '>' . self::e($label) . '</button></form>';
    }

    private static function planText(array $s): string
    {
        return $s['planMonths']
            ? $s['planMonths'] . ' months · ' . (int) $s['discountPercent'] . '% off'
            : '<span class="muted">Single product</span>';
    }

    private static function basketSummary(array $lines, array $s): string
    {
        if (!$lines) {
            return 'Plan ' . $s['planId'];
        }
        $parts = array_map(static fn (array $l): string => $l['title'] . ' ×' . $l['quantity'], $lines);
        $text = implode(', ', $parts);
        return mb_strlen($text) > 90 ? mb_substr($text, 0, 87) . '…' : $text;
    }

    private static function badge(string $status): string
    {
        [$label, $class] = self::STATUSES[$status] ?? [$status, 'muted'];
        return '<span class="badge ' . $class . '">' . self::e($label) . '</span>';
    }

    private static function card(string $label, int $count, string $class): string
    {
        return '<div class="card"><div class="card-n ' . $class . '">' . $count . '</div><div class="muted">' . self::e($label) . '</div></div>';
    }

    private static function flash(): string
    {
        $html = '';
        if (is_string($_GET['msg'] ?? null) && $_GET['msg'] !== '') {
            $html .= '<div class="flash ok">' . self::linkify(self::e(mb_substr($_GET['msg'], 0, 500))) . '</div>';
        }
        if (is_string($_GET['err'] ?? null) && $_GET['err'] !== '') {
            $html .= '<div class="flash err">' . self::e(mb_substr($_GET['err'], 0, 500)) . '</div>';
        }
        return $html;
    }

    /** Makes an (already escaped) Razorpay payment link clickable. */
    private static function linkify(string $escaped): string
    {
        return (string) preg_replace('#https://rzp\.io/[A-Za-z0-9/_-]+#', '<a href="$0" target="_blank" rel="noopener">$0</a>', $escaped);
    }

    private static function money(int $paise): string
    {
        return '₹' . number_format($paise / 100, 2);
    }

    private static function e(mixed $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** "15 Dec 2026, 9:00 am" in India time, or a dash. */
    private static function formatDate(?string $iso): string
    {
        if ($iso === null) {
            return '—';
        }
        return (new \DateTimeImmutable($iso))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('j M Y, g:i a');
    }

    private static function page(string $title, string $body, string $nav): string
    {
        $link = static fn (string $key, string $href, string $label): string =>
            '<a href="' . $href . '"' . ($key === $nav ? ' class="on"' : '') . '>' . $label . '</a>';
        return '<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>' . self::e($title) . ' · Subscriptions admin</title>
<style>
  :root { --ink:#1a1a1a; --muted:#667085; --line:#e4e7ec; --bg:#f8f9fb; --good:#067647; --bad:#b42318; --warn:#b54708; --info:#175cd3; }
  * { box-sizing: border-box; }
  body { font: 14px/1.5 system-ui, -apple-system, Segoe UI, sans-serif; margin: 0; color: var(--ink); background: var(--bg); }
  header { background: #fff; border-bottom: 1px solid var(--line); padding: .75rem 1.5rem; display: flex; flex-wrap: wrap; gap: 1rem; align-items: center; }
  header strong { margin-right: 1rem; }
  header form.shop { display: flex; gap: .4rem; align-items: center; margin: 0; }
  header form.shop select { padding: .3rem .4rem; border: 1px solid var(--line); border-radius: 6px; font: inherit; background: #fff; }
  header nav { display: flex; gap: .25rem; flex-wrap: wrap; flex: 1; }
  header nav a { padding: .35rem .75rem; border-radius: 6px; color: var(--ink); text-decoration: none; }
  header nav a.on, header nav a:hover { background: var(--bg); }
  main { padding: 1.5rem; max-width: 1280px; margin: 0 auto; }
  h1 { font-size: 1.5rem; margin: .25rem 0 .5rem; display: flex; gap: .75rem; align-items: center; flex-wrap: wrap; }
  h2 { font-size: 1.05rem; margin: 0 0 .75rem; }
  section { background: #fff; border: 1px solid var(--line); border-radius: 10px; padding: 1rem 1.25rem; margin-bottom: 1rem; }
  a { color: var(--info); }
  table { border-collapse: collapse; width: 100%; background: #fff; }
  th, td { text-align: left; padding: .55rem .6rem; border-bottom: 1px solid var(--line); vertical-align: top; }
  th { font-weight: 600; background: #fafafa; font-size: 13px; }
  td.num, th.num { text-align: right; } tr.total td { font-weight: 700; }
  .table-wrap { overflow-x: auto; border: 1px solid var(--line); border-radius: 10px; background: #fff; }
  .table-wrap table { border: 0; }
  .muted { color: var(--muted); } .good { color: var(--good); } .bad { color: var(--bad); } .warn { color: var(--warn); } .info { color: var(--info); }
  .badge { display: inline-block; font-size: 12px; font-weight: 600; padding: .1rem .55rem; border-radius: 999px; border: 1px solid currentColor; white-space: nowrap; }
  .cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: .75rem; margin-bottom: 1rem; }
  .card { background: #fff; border: 1px solid var(--line); border-radius: 10px; padding: .85rem 1rem; }
  .card-n { font-size: 1.6rem; font-weight: 700; }
  .tabs { display: flex; gap: .25rem; flex-wrap: wrap; margin-bottom: .75rem; }
  .tab { padding: .4rem .8rem; border-radius: 999px; text-decoration: none; color: var(--ink); background: #fff; border: 1px solid var(--line); }
  tr.attn td { background: #fef3f2; }
  .tab.on { background: var(--ink); color: #fff; border-color: var(--ink); }
  .tab .count { opacity: .7; font-size: 12px; }
  .search { display: flex; gap: .5rem; align-items: center; margin-bottom: .75rem; flex-wrap: wrap; }
  .search input { flex: 1; min-width: 220px; max-width: 420px; }
  input, select { font: inherit; padding: .45rem .6rem; border: 1px solid #d0d5dd; border-radius: 8px; background: #fff; width: 100%; }
  input.qty { width: 5rem; }
  button, .btn { font: inherit; cursor: pointer; padding: .45rem .9rem; border-radius: 8px; border: 1px solid #d0d5dd; background: #fff; color: var(--ink); text-decoration: none; display: inline-block; }
  button:hover, .btn:hover { background: var(--bg); }
  button.primary, a.btn.primary { background: var(--ink); color: #fff; border-color: var(--ink); }
  button.danger { color: var(--bad); border-color: #fda29b; }
  .small { padding: .2rem .6rem; font-size: 13px; }
  form { display: inline; }
  form.form, form.search { display: block; }
  .actions { display: flex; flex-wrap: wrap; gap: .5rem; margin: .75rem 0 1rem; }
  .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(360px, 1fr)); gap: 1rem; }
  .grid section { margin-bottom: 0; } .grid { margin-bottom: 1rem; }
  dl { display: grid; grid-template-columns: max-content 1fr; gap: .4rem 1rem; margin: 0; }
  dt { color: var(--muted); } dd { margin: 0; overflow-wrap: anywhere; }
  .fields { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .75rem 1rem; margin-bottom: 1rem; }
  .fields label { display: flex; flex-direction: column; gap: .25rem; font-weight: 600; font-size: 13px; }
  .fields .wide { grid-column: 1 / -1; }
  .flash { padding: .75rem 1rem; border-radius: 8px; margin-bottom: 1rem; overflow-wrap: anywhere; }
  .flash.ok { background: #ecfdf3; color: var(--good); border: 1px solid #abefc6; }
  .flash.err { background: #fef3f2; color: var(--bad); border: 1px solid #fecdca; }
  .notice { background: #fffaeb; padding: .75rem 1rem; border-radius: 8px; margin-bottom: 1rem; border: 1px solid #fedf89; }
  .summary { font-weight: 600; margin: .75rem 0 0; }
  code { font-size: 12.5px; background: var(--bg); padding: .05rem .3rem; border-radius: 4px; }
  @media (max-width: 640px) { main { padding: 1rem; } .fields { grid-template-columns: 1fr; } .grid { grid-template-columns: 1fr; } }
</style></head><body>
<header><strong>Subscriptions admin</strong>
  <nav>' . $link('subs', '/admin', 'Subscriptions') . $link('new', '/admin/new', 'New subscription') . $link('payments', '/admin/payments', 'Payments') . $link('plans', '/admin/plans', 'Plans') . $link('cancellations', '/admin/cancellations', 'Cancellations') . $link('shopify', '/admin/shopify', 'Shopify') . '</nav>
  ' . self::shopPicker() . '
  <form method="post" action="/admin/daily-check" data-confirm="Run the daily check now? It syncs every subscription with Razorpay and creates any missing Shopify orders."><button class="small">Run daily check</button></form>
  <form method="post" action="/admin/logout"><button class="small">Log out</button></form>
</header>
<main>' . $body . '</main>
<script src="/admin.js"></script>
</body></html>';
    }
}
