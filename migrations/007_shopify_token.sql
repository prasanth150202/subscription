-- Shopify access token + refresh token from the one-time "Connect Shopify" approval (expiring offline tokens).
-- Kept in the database so every server (live and local) uses the same token chain: each refresh replaces
-- the refresh token, so two copies would break each other.
CREATE TABLE IF NOT EXISTS "shopify_token" (
  "shop" varchar NOT NULL,
  "clientId" varchar NOT NULL,
  "accessToken" text NOT NULL,
  "accessExpiresAt" timestamptz,
  "refreshToken" text,
  "refreshExpiresAt" timestamptz,
  "scope" varchar NOT NULL DEFAULT '',
  "connectedAt" timestamptz NOT NULL DEFAULT now(),
  "updatedAt" timestamptz NOT NULL DEFAULT now(),
  PRIMARY KEY ("shop", "clientId")
);
ALTER TABLE "shopify_token" ENABLE ROW LEVEL SECURITY;
