<?php

declare(strict_types=1);

// Front controller: every request that is not a file in public/ comes here.
// Local development: php -S localhost:3000 -t public public/index.php

if (PHP_SAPI === 'cli-server') {
    $file = __DIR__ . rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
    if (is_file($file) && realpath($file) !== __FILE__) {
        return false; // Let the built-in server send the static file.
    }
}

ini_set('display_errors', '0');

use App\Db;
use App\Http\HttpError;
use App\Http\Request;
use App\Http\Response;
use App\Http\Security;
use App\Logger;
use App\Routes\Admin;
use App\Routes\Callback;
use App\Routes\Checkout;
use App\Routes\ManageSubscription;
use App\Routes\CreateSubscription;
use App\Routes\Payments;
use App\Routes\SubscriptionStatus;
use App\Routes\Webhooks;

try {
    require dirname(__DIR__) . '/src/bootstrap.php';
} catch (App\ConfigError $error) {
    error_log($error->getMessage());
    http_response_code(500);
    header('Content-Type: application/json');
    echo '{"error":"Server misconfigured: see the PHP error log"}';
    return;
}

Security::sendHeaders();
$request = Request::fromGlobals();
$method = $request->method === 'HEAD' ? 'GET' : $request->method;
$path = $request->path;

/** @var list<array{0: string, 1: string, 2: callable}> method, path regex, handler */
$routes = [
    ['GET', '#^/health$#', static function (): void {
        try {
            Db::pdo()->query('SELECT 1');
            $database = true;
        } catch (Throwable) {
            $database = false;
        }
        Response::json(['status' => 'ok', 'database' => $database]);
    }],
    ['GET', '#^/pay$#', [Checkout::class, 'pay']],
    ['POST', '#^/webhooks/razorpay$#', [Webhooks::class, 'razorpay']],
    ['POST', '#^/api/subscriptions$#', [CreateSubscription::class, 'handle']],
    ['POST', '#^/api/subscriptions/callback$#', [Callback::class, 'handle']],
    ['GET', '#^/api/subscriptions/status$#', [SubscriptionStatus::class, 'handle']],
    ['GET', '#^/api/subscriptions/manage$#', [ManageSubscription::class, 'show']],
    ['POST', '#^/api/subscriptions/cancel$#', [ManageSubscription::class, 'cancel']],
    ['POST', '#^/api/subscriptions/lookup$#', [ManageSubscription::class, 'lookup']],
    ['POST', '#^/api/customers/lookup$#', [Checkout::class, 'customerLookup']],
    ['POST', '#^/api/create-order$#', [Payments::class, 'createOrder']],
    ['POST', '#^/api/verify-payment$#', [Payments::class, 'verify']],
    ['GET', '#^/admin/login$#', [Admin::class, 'login']],
    ['POST', '#^/admin/login$#', [Admin::class, 'login']],
    ['POST', '#^/admin/logout$#', [Admin::class, 'logout']],
    ['GET', '#^/admin$#', [Admin::class, 'index']],
    ['GET', '#^/admin/api/subscriptions$#', [Admin::class, 'apiSubscriptions']],
    ['GET', '#^/admin/new$#', [Admin::class, 'newForm']],
    ['GET', '#^/admin/payments$#', [Admin::class, 'payments']],
    ['GET', '#^/admin/store$#', [Admin::class, 'store']],
    ['GET', '#^/admin/shopify$#', [Admin::class, 'shopify']],
    ['GET', '#^/admin/shopify/connect$#', [Admin::class, 'shopifyConnect']],
    ['GET', '#^/admin/shopify/callback$#', [Admin::class, 'shopifyCallback']],
    ['GET', '#^/admin/plans$#', [Admin::class, 'plans']],
    ['POST', '#^/admin/plans$#', [Admin::class, 'createPlan']],
    ['POST', '#^/admin/plans/(\d+)/retire$#', [Admin::class, 'retirePlan']],
    ['POST', '#^/admin/plans/(\d+)/restore$#', [Admin::class, 'restorePlan']],
    ['GET', '#^/admin/cancellations$#', [Admin::class, 'cancellations']],
    ['POST', '#^/admin/subscriptions$#', [Admin::class, 'create']],
    ['GET', '#^/admin/subscriptions/(\d+)$#', [Admin::class, 'show']],
    ['POST', '#^/admin/subscriptions/(\d+)/edit$#', [Admin::class, 'edit']],
    ['POST', '#^/admin/subscriptions/(\d+)/cancel$#', [Admin::class, 'cancel']],
    ['POST', '#^/admin/subscriptions/(\d+)/pause$#', [Admin::class, 'pause']],
    ['POST', '#^/admin/subscriptions/(\d+)/resume$#', [Admin::class, 'resume']],
    ['POST', '#^/admin/subscriptions/(\d+)/sync$#', [Admin::class, 'sync']],
    ['POST', '#^/admin/subscriptions/(\d+)/refund$#', [Admin::class, 'refund']],
    ['POST', '#^/admin/subscriptions/(\d+)/delete$#', [Admin::class, 'delete']],
    ['POST', '#^/admin/daily-check$#', [Admin::class, 'dailyCheck']],
];

try {
    // Middleware by path prefix, in the order the Express app ran it.
    if ($path === '/api' || str_starts_with($path, '/api/')) {
        if (Security::cors($request)) {
            return;
        }
        if ($method === 'POST' && $path === '/api/subscriptions' && !Security::rateLimit($request, 'create', 20, 900)) {
            return;
        }
        if ($method === 'POST' && $path === '/api/create-order' && !Security::rateLimit($request, 'create-order', 30, 900)) {
            return;
        }
        // The result page polls this every few seconds until the order exists.
        if ($method === 'GET' && $path === '/api/subscriptions/status' && !Security::rateLimit($request, 'status', 300, 900)) {
            return;
        }
        if ($method === 'GET' && $path === '/api/subscriptions/manage' && !Security::rateLimit($request, 'manage', 120, 900)) {
            return;
        }
        // Order number + email/phone can be guessed at, so lookups are kept few.
        if ($method === 'POST' && $path === '/api/subscriptions/lookup' && !Security::rateLimit($request, 'lookup', 10, 900)) {
            return;
        }
        // Email + phone fill in a saved address, so guesses are kept few.
        if ($method === 'POST' && $path === '/api/customers/lookup' && !Security::rateLimit($request, 'customer-lookup', 10, 900)) {
            return;
        }
        if ($method === 'POST' && $path === '/api/subscriptions/cancel' && !Security::rateLimit($request, 'cancel', 10, 900)) {
            return;
        }
    }
    if ($path === '/pay' && !Security::rateLimit($request, 'pay', 60, 900)) {
        return;
    }
    if ($path === '/admin' || str_starts_with($path, '/admin/')) {
        if (!Security::rateLimit($request, 'admin', 200, 900) || !Admin::requireAdmin($request) || !Admin::sameOriginPosts($request)) {
            return;
        }
    }

    foreach ($routes as [$routeMethod, $pattern, $handler]) {
        if ($routeMethod === $method && preg_match($pattern, $path, $matches)) {
            $handler($request, ...array_slice($matches, 1));
            return;
        }
    }
    Response::json(['error' => 'Not found'], 404);
} catch (HttpError $error) {
    if (!headers_sent()) {
        Response::json(['error' => $error->getMessage()], $error->status);
    }
} catch (Throwable $error) {
    Logger::error('Unhandled error', ['err' => $error, 'method' => $request->method, 'path' => $path]);
    if (!headers_sent()) {
        Response::json(['error' => 'Internal server error'], 500);
    }
}
