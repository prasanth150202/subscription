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
        return Repo::cachePlanId($keyId, $amountPaise, $months, (string) $plan['id']);
    }
}
