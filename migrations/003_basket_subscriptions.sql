-- Basket subscriptions: several products in one subscription, a plan length (3/6/12 months) with a
-- discount, and Razorpay plans the server creates for each monthly amount.
-- Everything is additive: subscriptions created before this keep working as single-product ones.

ALTER TABLE "subscription" ADD COLUMN IF NOT EXISTS "planMonths" integer;
ALTER TABLE "subscription" ADD COLUMN IF NOT EXISTS "discountPercent" integer;
ALTER TABLE "subscription" ADD COLUMN IF NOT EXISTS "basketTotalPaise" integer;
ALTER TABLE "subscription" ADD COLUMN IF NOT EXISTS "monthlyAmountPaise" integer;

-- The products in a basket subscription, with the price locked in when the customer subscribed.
CREATE TABLE IF NOT EXISTS "subscription_item" (
  "id" SERIAL PRIMARY KEY,
  "subscriptionId" integer NOT NULL REFERENCES "subscription" ("id") ON DELETE CASCADE,
  "shopifyVariantId" varchar NOT NULL,
  "title" varchar NOT NULL,
  "quantity" integer NOT NULL CHECK ("quantity" > 0),
  "unitPricePaise" integer NOT NULL CHECK ("unitPricePaise" >= 0),
  "createdAt" timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS "IDX_subscription_item_subscription" ON "subscription_item" ("subscriptionId");

-- Razorpay plans created by the server, reused for the same monthly amount and length.
-- Keyed by the Razorpay key too: test-mode plans don't exist in live mode.
CREATE TABLE IF NOT EXISTS "razorpay_plan" (
  "id" SERIAL PRIMARY KEY,
  "razorpayKeyId" varchar NOT NULL,
  "amountPaise" integer NOT NULL,
  "months" integer NOT NULL,
  "planId" varchar NOT NULL,
  "createdAt" timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX IF NOT EXISTS "UQ_razorpay_plan_amount" ON "razorpay_plan" ("razorpayKeyId", "amountPaise", "months");

-- Same protection as 002: block Supabase's Data API from these tables.
ALTER TABLE "subscription_item" ENABLE ROW LEVEL SECURITY;
ALTER TABLE "razorpay_plan" ENABLE ROW LEVEL SECURITY;
