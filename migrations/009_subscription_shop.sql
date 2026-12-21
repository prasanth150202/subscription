-- Which Shopify store a subscription belongs to, so the admin can show one store at a time.
-- New subscriptions get SHOPIFY_STORE_DOMAIN when they are created.
-- Existing rows: the Hapli Earth store (80e9ef-8d) sells the muesli; everything before it came from
-- the first test store (tech-demo-new).

ALTER TABLE "subscription" ADD COLUMN IF NOT EXISTS "shopDomain" varchar;

UPDATE "subscription" s SET "shopDomain" = CASE
    WHEN EXISTS (SELECT 1 FROM "subscription_item" i WHERE i."subscriptionId" = s."id" AND i."title" ILIKE '%muesli%')
    THEN '80e9ef-8d.myshopify.com' ELSE 'tech-demo-new.myshopify.com' END
WHERE s."shopDomain" IS NULL;

CREATE INDEX IF NOT EXISTS "IDX_subscription_shop" ON "subscription" ("shopDomain");
