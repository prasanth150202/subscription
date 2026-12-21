-- Where a refund is: Razorpay's refund status (pending / processed / failed), the bank reference
-- (ARN or RRN) the customer's bank can trace it with, and when we last asked Razorpay.

ALTER TABLE "payment" ADD COLUMN IF NOT EXISTS "refundStatus" varchar;
ALTER TABLE "payment" ADD COLUMN IF NOT EXISTS "refundBankRef" varchar;
ALTER TABLE "payment" ADD COLUMN IF NOT EXISTS "refundCheckedAt" timestamptz;
