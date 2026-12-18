-- Plans managed from the admin: create a plan by hand, retire a plan so new subscriptions stop using
-- it (Razorpay itself can't delete or edit plans; subscriptions already on it keep running).

ALTER TABLE "razorpay_plan" ADD COLUMN IF NOT EXISTS "name" varchar;
ALTER TABLE "razorpay_plan" ADD COLUMN IF NOT EXISTS "createdBy" varchar NOT NULL DEFAULT 'auto';
ALTER TABLE "razorpay_plan" ADD COLUMN IF NOT EXISTS "retiredAt" timestamptz;

-- One plan IN USE per Razorpay key, monthly amount and length; retired ones don't count.
DROP INDEX IF EXISTS "UQ_razorpay_plan_amount";
CREATE UNIQUE INDEX IF NOT EXISTS "UQ_razorpay_plan_active" ON "razorpay_plan" ("razorpayKeyId", "amountPaise", "months") WHERE "retiredAt" IS NULL;
CREATE UNIQUE INDEX IF NOT EXISTS "UQ_razorpay_plan_id" ON "razorpay_plan" ("planId");
