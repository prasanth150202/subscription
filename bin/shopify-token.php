<?php

declare(strict_types=1);

// Fetches a fresh Shopify access token now (with SHOPIFY_CLIENT_ID and SHOPIFY_CLIENT_SECRET set)
// and shows when it expires. The app renews tokens by itself; this is for checking the setup.
//   php bin/shopify-token.php           show the cached token's expiry, fetching one if needed
//   php bin/shopify-token.php --renew   fetch a new token even if the cached one is still valid

if (PHP_SAPI !== 'cli') {
    exit(1);
}

try {
    require __DIR__ . '/../src/bootstrap.php';
} catch (App\ConfigError $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

use App\Services\ShopifyToken;

if (!ShopifyToken::usesClientCredentials()) {
    echo "SHOPIFY_CLIENT_ID and SHOPIFY_CLIENT_SECRET are not set: the app uses the fixed SHOPIFY_ADMIN_TOKEN.\n";
    exit(0);
}

try {
    if (in_array('--renew', $argv, true)) {
        $info = ShopifyToken::refresh();
        echo "Fetched a new token.\n";
    } else {
        ShopifyToken::get();
        $info = ShopifyToken::status();
        echo "Token ready.\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Failed: ' . $e->getMessage() . "\n");
    exit(1);
}

$mode = App\Services\ShopifyToken::details()['mode'];
echo $mode === 'connected' ? "Method: connected (expiring token + refresh token, kept in the database)\n" : "Method: client credentials\n";
if ($info['expiresAt'] === null) {
    echo "The token does not expire.\n";
    exit(0);
}
$left = $info['expiresAt'] - time();
printf(
    "Expires: %s UTC (in %dh %02dm); renewed automatically about 5 minutes before.\nScopes: %s\n",
    gmdate('Y-m-d H:i', $info['expiresAt']),
    intdiv($left, 3600),
    intdiv($left % 3600, 60),
    $info['scope'] !== '' ? $info['scope'] : '(not reported)'
);
