<?php

declare(strict_types=1);

namespace App\Routes;

use App\Db;
use App\Http\Request;
use App\Http\Response;
use App\Logger;
use App\Repo;
use App\Services\CheckoutPayments;
use App\Services\Email;
use App\Services\ManageLink;
use App\Services\Orders;
use App\Services\Razorpay;

/** POST /webhooks/razorpay */
final class Webhooks
{
    public static function razorpay(Request $request): void
    {
        // The signature is computed over the exact bytes Razorpay sent.
        $signature = $request->header('x-razorpay-signature');
        $rawBody = $request->isContentType('application/json') ? $request->rawBody() : '';

        if ($rawBody === '' || !$signature || !Razorpay::verifyWebhookSignature($rawBody, $signature)) {
            Logger::warn('Rejected Razorpay webhook with a missing or invalid signature');
            Response::json(['error' => 'Invalid signature'], 400);
            return;
        }

        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            Response::json(['error' => 'Invalid JSON'], 400);
            return;
        }
        $eventName = (string) ($event['event'] ?? '');
        $eventId = $request->header('x-razorpay-event-id') ?? hash('sha256', $rawBody);

        $inserted = Db::one(
            'INSERT INTO "webhook_event" ("eventId", "event") VALUES (?, ?) ON CONFLICT ("eventId") DO NOTHING RETURNING "id"',
            [$eventId, $eventName]
        );
        if (!$inserted) {
            Response::json(['status' => 'duplicate']);
            return;
        }

        try {
            self::handleEvent($eventName, $event['payload'] ?? []);
        } catch (\Throwable $error) {
            // Forget the event so Razorpay's retry gets processed instead of skipped as a duplicate.
            Db::run('DELETE FROM "webhook_event" WHERE "eventId" = ?', [$eventId]);
            Logger::error('Failed to process Razorpay webhook', ['err' => $error, 'event' => $eventName, 'eventId' => $eventId]);
            Response::json(['error' => 'Processing failed'], 500);
            return;
        }

        Response::json(['status' => 'ok']);
    }

    private static function handleEvent(string $eventName, array $payload): void
    {
        // payment.captured has no subscription in it. It often arrives before subscription.charged,
        // so the order can be created from it; whichever comes first creates it, the other skips.
        if ($eventName === 'payment.captured' && is_array($payload['payment']['entity'] ?? null)) {
            self::paymentCaptured($payload['payment']['entity']);
            return;
        }

        $rzSub = $payload['subscription']['entity'] ?? null;
        if (!is_array($rzSub)) {
            Logger::debug('Ignoring webhook without a subscription', ['event' => $eventName]);
            return;
        }

        $sub = Repo::subscriptionByRazorpayId((string) $rzSub['id']);
        if (!$sub) {
            Logger::warn('Webhook for an unknown subscription', ['event' => $eventName, 'razorpaySubscriptionId' => $rzSub['id']]);
            return;
        }

        $previousStatus = $sub['status'];
        // Razorpay can deliver events late or retry old ones. Cancelled / completed / expired is final:
        // an old "active" event must not bring a cancelled subscription back to life.
        if (in_array($previousStatus, Repo::FINAL_STATUSES, true) && !in_array($rzSub['status'], Repo::FINAL_STATUSES, true)) {
            Logger::info('Ignored a stale webhook status for an ended subscription', [
                'event' => $eventName, 'razorpaySubscriptionId' => $rzSub['id'], 'stored' => $previousStatus, 'event_status' => $rzSub['status'],
            ]);
            $rzSub['status'] = $previousStatus;
        }
        Repo::updateSubscription($sub['id'], [
            'status' => $rzSub['status'],
            'nextChargeAt' => Db::fromUnix($rzSub['charge_at'] ?? null),
            'razorpayCustomerId' => $rzSub['customer_id'] ?? $sub['razorpayCustomerId'] ?? null,
        ]);
        $statusChanged = $previousStatus !== $rzSub['status'];

        switch ($eventName) {
            case 'subscription.activated':
                if ($statusChanged) {
                    Email::sendSubscriptionStarted($sub['email'], $sub['name'], ManageLink::url($sub['razorpaySubscriptionId']));
                }
                break;

            case 'subscription.charged':
                $rzPayment = $payload['payment']['entity'] ?? null;
                if (!is_array($rzPayment)) {
                    throw new \RuntimeException('subscription.charged webhook has no payment');
                }
                Repo::insertPaymentIfNew(
                    $sub['id'],
                    (string) $rzPayment['id'],
                    (int) $rzPayment['amount'],
                    (string) $rzPayment['status'],
                    Db::fromUnix($rzPayment['created_at'] ?? null)
                );
                $payment = Repo::paymentByRazorpayId((string) $rzPayment['id']);
                if (!$payment) {
                    throw new \RuntimeException("Payment {$rzPayment['id']} was not saved");
                }
                Orders::fulfilPayment($payment['id']);
                break;

            case 'subscription.pending':
            case 'subscription.halted':
                if ($statusChanged) {
                    Email::sendPaymentProblem($sub['email'], $sub['name']);
                    Email::sendAdminAlert(
                        "Subscription {$rzSub['status']}",
                        "Subscription {$sub['razorpaySubscriptionId']} ({$sub['email']}) is now {$rzSub['status']}."
                    );
                }
                break;

            case 'subscription.cancelled':
                if ($statusChanged) {
                    Email::sendSubscriptionCancelled($sub['email'], $sub['name']);
                }
                break;
        }
    }

    /** A captured subscription payment: save it (or move it from authorized) and create its order. */
    private static function paymentCaptured(array $rzPayment): void
    {
        $id = (string) ($rzPayment['id'] ?? '');
        $payment = Repo::paymentByRazorpayId($id);
        $sub = $payment ? Repo::subscriptionById($payment['subscriptionId']) : null;
        if (!$sub) {
            // Not saved yet: find its subscription through the invoice (one-time payments have none).
            $subscriptionId = Razorpay::subscriptionIdOfPayment($rzPayment);
            $sub = $subscriptionId ? Repo::subscriptionByRazorpayId($subscriptionId) : null;
            if (!$sub) {
                Logger::debug('payment.captured for a payment that is not a known subscription charge', ['paymentId' => $id]);
                return;
            }
        }
        $payment = CheckoutPayments::record($sub, $rzPayment + ['status' => 'captured']);
        if ($payment) {
            Orders::fulfilPayment($payment['id']);
        }
    }
}
