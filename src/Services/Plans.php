<?php

declare(strict_types=1);

namespace App\Services;

use App\Config;
use App\Logger;
use App\Repo;

/** Razorpay plans for basket subscriptions: one per monthly amount and length, created on first use. */
final class Plans
{
    public static function monthlyPlanId(int $amountPaise, int $months): string
    {
        $keyId = Config::str('RAZORPAY_KEY_ID');
        $cached = Repo::cachedPlanId($keyId, $amountPaise, $months);
        if ($cached !== null) {
            return $cached;
        }

        $rupees = number_format($amountPaise / 100, 2, '.', ',');
        $plan = Razorpay::createMonthlyPlan(
            $amountPaise,
            "$months-month subscription",
            "₹$rupees every month for $months months",
            ['months' => (string) $months, 'created_by' => 'subscription-app']
        );
        Logger::info('Created Razorpay plan', ['planId' => $plan['id'], 'amountPaise' => $amountPaise, 'months' => $months]);
        return Repo::cachePlanId($keyId, $amountPaise, $months, (string) $plan['id'], "$months-month subscription");
    }

    /**
     * A plan created from the admin. Baskets whose monthly price and length match then use it.
     * @throws BasketError when a plan is already in use for that price and length
     * @throws RazorpayError
     */
    public static function createFromAdmin(int $amountPaise, int $months, string $name, string $description): array
    {
        $keyId = Config::str('RAZORPAY_KEY_ID');
        $existing = Repo::cachedPlanId($keyId, $amountPaise, $months);
        if ($existing !== null) {
            throw new BasketError("Plan $existing is already in use for this price and length. Retire it first to replace it.", 409);
        }
        $rupees = number_format($amountPaise / 100, 2, '.', ',');
        $plan = Razorpay::createMonthlyPlan(
            $amountPaise,
            $name,
            $description !== '' ? $description : "₹$rupees every month for $months months",
            ['months' => (string) $months, 'created_by' => 'admin']
        );
        Logger::info('Admin created Razorpay plan', ['planId' => $plan['id'], 'amountPaise' => $amountPaise, 'months' => $months]);
        $used = Repo::cachePlanId($keyId, $amountPaise, $months, (string) $plan['id'], $name, 'admin');
        return ['planId' => (string) $plan['id'], 'inUse' => $used === (string) $plan['id']];
    }
}
