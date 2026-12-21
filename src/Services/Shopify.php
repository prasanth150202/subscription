<?php

declare(strict_types=1);

// All Shopify Admin API calls live in this file, so moving into a Shopify app later only touches here.

namespace App\Services;

use App\Config;
use App\Logger;

final class Shopify
{
    /** Accepts a numeric variant id or a full gid://shopify/ProductVariant/... id. */
    public static function toVariantGid(string $variantId): string
    {
        return str_starts_with($variantId, 'gid://') ? $variantId : "gid://shopify/ProductVariant/$variantId";
    }

    /**
     * @return array{id: string, title: string, productTitle: string, price: string, availableForSale: bool}|null
     *         price is in the shop currency, as a decimal string such as "499.00".
     */
    public static function getVariant(string $variantId): ?array
    {
        $data = self::graphql(
            'query Variant($id: ID!) {
              productVariant(id: $id) { id title price availableForSale product { title } }
            }',
            ['id' => self::toVariantGid($variantId)]
        );

        $v = $data['productVariant'] ?? null;
        if (!$v) {
            return null;
        }
        return [
            'id' => $v['id'],
            'title' => $v['title'],
            'productTitle' => $v['product']['title'],
            'price' => (string) $v['price'],
            'availableForSale' => (bool) $v['availableForSale'],
        ];
    }

    /**
     * Fetches several variants in one call. Unknown ids are left out of the result.
     *
     * @param list<string> $variantIds numeric ids or gids
     * @return array<string, array{id: string, title: string, productTitle: string, price: string, availableForSale: bool, stock: ?int}>
     *         keyed by variant gid; stock is null when it doesn't limit sales
     */
    public static function getVariants(array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }
        $data = self::graphql(
            'query Variants($ids: [ID!]!) {
              nodes(ids: $ids) { ... on ProductVariant {
                id title price availableForSale inventoryQuantity inventoryPolicy inventoryItem { tracked } product { title }
              } }
            }',
            ['ids' => array_values(array_unique(array_map(self::toVariantGid(...), $variantIds)))]
        );

        $variants = [];
        foreach ($data['nodes'] ?? [] as $v) {
            if (!is_array($v) || !isset($v['id'], $v['product'])) {
                continue;
            }
            // Only a limit when Shopify tracks stock and stops selling at zero.
            $limited = ($v['inventoryItem']['tracked'] ?? false) && ($v['inventoryPolicy'] ?? '') === 'DENY';
            $variants[$v['id']] = [
                'id' => $v['id'],
                'title' => $v['title'],
                'productTitle' => $v['product']['title'],
                'price' => (string) $v['price'],
                'availableForSale' => (bool) $v['availableForSale'],
                'stock' => $limited ? max(0, (int) ($v['inventoryQuantity'] ?? 0)) : null,
            ];
        }
        return $variants;
    }

    /**
     * Active products and their variants, for the admin "new subscription" form.
     *
     * @return list<array{title: string, variants: list<array{id: string, title: string, price: string, availableForSale: bool}>}>
     */
    public static function listActiveProducts(int $limit = 100): array
    {
        $data = self::graphql(
            'query Products($n: Int!) {
              products(first: $n, query: "status:active", sortKey: TITLE) {
                nodes { title variants(first: 30) { nodes { id title price availableForSale } } }
              }
            }',
            ['n' => $limit]
        );
        $products = [];
        foreach ($data['products']['nodes'] ?? [] as $p) {
            $variants = [];
            foreach ($p['variants']['nodes'] ?? [] as $v) {
                $variants[] = [
                    'id' => $v['id'],
                    'title' => $v['title'],
                    'price' => (string) $v['price'],
                    'availableForSale' => (bool) $v['availableForSale'],
                ];
            }
            $products[] = ['title' => $p['title'], 'variants' => $variants];
        }
        return $products;
    }

    public static function findOrCreateCustomer(string $email, string $name, string $phone): string
    {
        // Exact lookup, not search: search lags a few minutes behind, so a customer who subscribes
        // twice in a row would not be found and creating them again fails with "Email has already been taken".
        $existing = self::customerIdByEmail($email);
        if ($existing) {
            return $existing;
        }

        $mutation = 'mutation CreateCustomer($input: CustomerInput!) {
              customerCreate(input: $input) { customer { id } userErrors { field message } }
            }';
        $created = self::graphql($mutation, ['input' => ['email' => $email, 'phone' => $phone] + self::splitName($name)]);
        $errors = $created['customerCreate']['userErrors'] ?? [];

        // Shopify allows a phone number on only one customer. Customers can share a phone (family,
        // a new email), so create this one without it: the phone stays on every order and shipping
        // address, and in the customer note.
        $phoneTaken = $errors && array_filter($errors, static fn (array $e) => in_array('phone', (array) ($e['field'] ?? []), true));
        if ($phoneTaken) {
            Logger::info('Phone already used by another Shopify customer; creating the customer without it');
            $created = self::graphql($mutation, ['input' => [
                'email' => $email,
                'note' => "Phone: $phone (also on another customer)",
            ] + self::splitName($name)]);
            $errors = $created['customerCreate']['userErrors'] ?? [];
        }
        // Created by a parallel request (webhook and callback at the same moment): use that one.
        $emailTaken = $errors && array_filter($errors, static fn (array $e) => in_array('email', (array) ($e['field'] ?? []), true));
        if ($emailTaken && ($existing = self::customerIdByEmail($email))) {
            return $existing;
        }
        self::assertNoUserErrors('customerCreate', $errors);
        $customer = $created['customerCreate']['customer'] ?? null;
        if (!$customer) {
            throw new ShopifyError('customerCreate returned no customer');
        }
        return $customer['id'];
    }

    /**
     * Creates an already-paid order for one subscription charge.
     *
     * Either `variantId` (one unit at the current price) or `lineItems` (each with its own quantity and,
     * optionally, a locked unit price in paise). `discountPaise` is taken off the order total as a
     * discount code named `discountCode`, so the order total can match the amount charged exactly.
     *
     * @param array{customerId: string, email: string, name: string, phone: string, variantId?: string,
     *              lineItems?: list<array{variantId: string, quantity: int, unitPricePaise?: int|null}>,
     *              discountPaise?: int, discountCode?: string, noteExtra?: string, inventoryBehaviour?: string,
     *              shippingAddress: array, amountPaise: int, razorpayPaymentId: string, razorpaySubscriptionId: string} $input
     * @return array{id: string, name: string}
     */
    public static function createPaidOrder(array $input): array
    {
        $person = self::splitName($input['name']);
        $address = array_merge($input['shippingAddress'], $person, ['phone' => $input['phone']]);

        $lineItems = [];
        foreach ($input['lineItems'] ?? [['variantId' => $input['variantId'], 'quantity' => 1]] as $item) {
            $line = ['variantId' => self::toVariantGid($item['variantId']), 'quantity' => $item['quantity']];
            if (isset($item['unitPricePaise'])) {
                $line['priceSet'] = ['shopMoney' => ['amount' => self::rupees($item['unitPricePaise']), 'currencyCode' => 'INR']];
            }
            $lineItems[] = $line;
        }

        $note = "Razorpay subscription {$input['razorpaySubscriptionId']}, payment {$input['razorpayPaymentId']}";
        if (($input['noteExtra'] ?? '') !== '') {
            $note .= "\n" . $input['noteExtra'];
        }

        $order = [
            'customer' => ['toAssociate' => ['id' => $input['customerId']]],
            'email' => $input['email'],
            'phone' => $input['phone'],
            'lineItems' => $lineItems,
            'shippingAddress' => $address,
            'billingAddress' => $address,
            'financialStatus' => 'PAID',
            'transactions' => [[
                'kind' => 'SALE',
                'status' => 'SUCCESS',
                'gateway' => 'Razorpay',
                'amountSet' => ['shopMoney' => ['amount' => self::rupees($input['amountPaise']), 'currencyCode' => 'INR']],
            ]],
            'tags' => ['subscription', 'razorpay'],
            'note' => $note,
        ];
        if (($input['discountPaise'] ?? 0) > 0) {
            $order['discountCode'] = ['itemFixedDiscountCode' => [
                'code' => $input['discountCode'] ?? 'SUBSCRIPTION',
                'amountSet' => ['shopMoney' => ['amount' => self::rupees($input['discountPaise']), 'currencyCode' => 'INR']],
            ]];
        }

        $data = self::graphql(
            'mutation CreateOrder($order: OrderCreateOrderInput!, $options: OrderCreateOptionsInput) {
              orderCreate(order: $order, options: $options) {
                order { id name }
                userErrors { field message }
              }
            }',
            ['order' => $order, 'options' => [
                'inventoryBehaviour' => $input['inventoryBehaviour'] ?? 'DECREMENT_OBEYING_POLICY',
                'sendReceipt' => false,
            ]]
        );

        self::assertNoUserErrors('orderCreate', $data['orderCreate']['userErrors'] ?? []);
        $created = $data['orderCreate']['order'] ?? null;
        if (!$created) {
            throw new ShopifyError('orderCreate returned no order');
        }
        return ['id' => $created['id'], 'name' => $created['name']];
    }

    /**
     * A store customer's details for filling the basket form, found by email, phone (+91…) or
     * customer id: name, email, an Indian mobile, and the shipping address of their last order (else
     * their default address). Null when there's no such customer.
     *
     * @param 'email'|'phone'|'id' $by
     * @return array{ref: string, name: string, email: ?string, phone: ?string, address: ?array}|null
     */
    public static function customerDetails(string $by, string $value): ?array
    {
        $addr = 'firstName lastName address1 address2 city provinceCode zip countryCodeV2 phone';
        $fields = 'id firstName lastName email phone
                defaultAddress { ' . $addr . ' }
                lastOrder { phone shippingAddress { ' . $addr . ' } }';
        $data = match ($by) {
            'email' => self::graphql('query($v: String!) { c: customerByIdentifier(identifier: { emailAddress: $v }) { ' . $fields . ' } }', ['v' => $value]),
            'phone' => self::graphql('query($v: String!) { c: customerByIdentifier(identifier: { phoneNumber: $v }) { ' . $fields . ' } }', ['v' => $value]),
            'id' => self::graphql('query($v: ID!) { c: customer(id: $v) { ' . $fields . ' } }', ['v' => $value]),
        };
        $c = $data['c'] ?? null;
        if (!$c) {
            return null;
        }
        $mobile = null;
        foreach ([$c['phone'] ?? null, $c['lastOrder']['shippingAddress']['phone'] ?? null, $c['lastOrder']['phone'] ?? null, $c['defaultAddress']['phone'] ?? null] as $p) {
            $d = substr((string) preg_replace('/\D/', '', (string) $p), -10);
            if (preg_match('/^[6-9]\d{9}$/', $d)) {
                $mobile = '+91' . $d;
                break;
            }
        }
        $address = null;
        $name = trim(($c['firstName'] ?? '') . ' ' . ($c['lastName'] ?? ''));
        foreach ([$c['lastOrder']['shippingAddress'] ?? null, $c['defaultAddress'] ?? null] as $a) {
            if (is_array($a) && ($a['countryCodeV2'] ?? '') === 'IN' && trim((string) ($a['address1'] ?? '')) !== '') {
                $address = $a;
                $name = trim(($a['firstName'] ?? '') . ' ' . ($a['lastName'] ?? '')) ?: $name;
                break;
            }
        }
        return ['ref' => (string) $c['id'], 'name' => $name, 'email' => $c['email'] ?? null, 'phone' => $mobile, 'address' => $address];
    }

    /** 98999 paise => "989.99" */
    private static function customerIdByEmail(string $email): ?string
    {
        $data = self::graphql(
            'query($email: String!) { customerByIdentifier(identifier: { emailAddress: $email }) { id } }',
            ['email' => $email]
        );
        return $data['customerByIdentifier']['id'] ?? null;
    }

    /** @return array{id: string, name: string, fulfillmentStatus: string, cancelledAt: ?string}|null */
    public static function getOrder(string $orderId): ?array
    {
        $data = self::graphql(
            'query($id: ID!) { order(id: $id) { id name displayFulfillmentStatus cancelledAt } }',
            ['id' => $orderId]
        );
        $o = $data['order'] ?? null;
        return $o ? ['id' => $o['id'], 'name' => $o['name'], 'fulfillmentStatus' => (string) $o['displayFulfillmentStatus'], 'cancelledAt' => $o['cancelledAt']] : null;
    }

    /**
     * Cancels an order and puts its items back in stock. The money is refunded in Razorpay (the order
     * was paid there); the order's own payment record is refunded too so it shows as refunded, not paid.
     */
    public static function cancelOrder(string $orderId, string $staffNote): void
    {
        $mutation = 'mutation($id: ID!, $note: String, $refund: OrderCancelRefundMethodInput) {
            orderCancel(orderId: $id, reason: CUSTOMER, restock: true, notifyCustomer: false, staffNote: $note, refundMethod: $refund) {
                orderCancelUserErrors { field message code }
            }
        }';
        try {
            $data = self::graphql($mutation, ['id' => $orderId, 'note' => $staffNote, 'refund' => ['originalPaymentMethodsRefund' => true]]);
            self::assertNoUserErrors('orderCancel', $data['orderCancel']['orderCancelUserErrors'] ?? []);
        } catch (ShopifyError $error) {
            // Some orders can't record a refund; cancel without it rather than not at all.
            Logger::warn('orderCancel with refund failed, retrying without it', ['orderId' => $orderId, 'err' => $error->getMessage()]);
            $data = self::graphql($mutation, ['id' => $orderId, 'note' => $staffNote, 'refund' => null]);
            self::assertNoUserErrors('orderCancel', $data['orderCancel']['orderCancelUserErrors'] ?? []);
        }
    }

    private static function rupees(int $paise): string
    {
        return number_format($paise / 100, 2, '.', '');
    }

    /** Store name and the scopes this token really has: a quick check that the connection works. */
    public static function checkConnection(): array
    {
        $data = self::graphql('query Check { shop { name myshopifyDomain } currentAppInstallation { accessScopes { handle } } }', []);
        return [
            'name' => (string) ($data['shop']['name'] ?? ''),
            'domain' => (string) ($data['shop']['myshopifyDomain'] ?? ''),
            'scopes' => array_map(static fn (array $s): string => (string) $s['handle'], $data['currentAppInstallation']['accessScopes'] ?? []),
        ];
    }

    private static function graphql(string $query, array $variables): array
    {
        $token = ShopifyToken::get();
        [$status, $response, $curlError] = self::post($query, $variables, $token);

        // A renewed token can be rejected early (revoked, or the app was reinstalled): fetch a new one, retry once.
        if ($status === 401 && ShopifyToken::usesClientCredentials()) {
            Logger::warn('Shopify rejected the access token; fetching a new one');
            [$status, $response, $curlError] = self::post($query, $variables, ShopifyToken::get($token));
        }

        if ($response === false) {
            throw new ShopifyError("Shopify request failed: $curlError");
        }
        if ($status < 200 || $status >= 300) {
            throw new ShopifyError("Shopify API returned HTTP $status: $response");
        }
        $body = json_decode((string) $response, true);
        if (!empty($body['errors'])) {
            $messages = array_map(static fn ($e) => is_array($e) ? ($e['message'] ?? '') : (string) $e, (array) $body['errors']);
            throw new ShopifyError('Shopify API error: ' . implode('; ', $messages));
        }
        if (!is_array($body['data'] ?? null)) {
            throw new ShopifyError('Shopify API returned no data');
        }
        return $body['data'];
    }

    /** @return array{0: int, 1: string|false, 2: string} HTTP status, body, curl error */
    private static function post(string $query, array $variables, string $token): array
    {
        $endpoint = sprintf(
            'https://%s/admin/api/%s/graphql.json',
            Config::str('SHOPIFY_STORE_DOMAIN'),
            Config::str('SHOPIFY_API_VERSION')
        );
        $curl = curl_init($endpoint);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-Shopify-Access-Token: ' . $token,
            ],
            CURLOPT_POSTFIELDS => json_encode(['query' => $query, 'variables' => $variables ?: new \stdClass()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 15,
        ]);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);
        return [$status, $response, $curlError];
    }

    private static function assertNoUserErrors(string $action, array $errors): void
    {
        if ($errors) {
            $details = array_map(
                static fn (array $e) => !empty($e['field']) ? implode('.', $e['field']) . ': ' . $e['message'] : $e['message'],
                $errors
            );
            throw new ShopifyError("$action failed: " . implode('; ', $details));
        }
    }

    /** @return array{firstName: string, lastName: string} */
    private static function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [''];
        return ['firstName' => $parts[0], 'lastName' => implode(' ', array_slice($parts, 1))];
    }
}
