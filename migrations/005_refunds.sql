-- Cancelling a subscription before its current order ships cancels that Shopify order and refunds the
-- payment in Razorpay. These columns record that on the payment.

ALTER TABLE "payment" ADD COLUMN IF NOT EXISTS "razorpayRefundId" varchar;
ALTER TABLE "payment" ADD COLUMN IF NOT EXISTS "refundedAt" timestamptz;
ALTER TABLE "payment" ADD COLUMN IF NOT EXISTS "orderCancelledAt" timestamptz;
