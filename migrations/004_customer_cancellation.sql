-- Customer self-service cancellation (the "Manage subscription" page).
-- A cancellation at cycle end leaves the subscription active in Razorpay until the paid month ends,
-- so these columns record that it was requested, by whom, and why.

ALTER TABLE "subscription" ADD COLUMN IF NOT EXISTS "cancelRequestedAt" timestamptz;
ALTER TABLE "subscription" ADD COLUMN IF NOT EXISTS "cancelEffectiveAt" timestamptz;
ALTER TABLE "subscription" ADD COLUMN IF NOT EXISTS "cancelledBy" varchar;
ALTER TABLE "subscription" ADD COLUMN IF NOT EXISTS "cancelReason" text;
