# Arkan Connector API — read-only bridge for FOODEX P0–P3

This is the source-side optional adapter of #4419. It is **not deployed** and has **not been tested against the owner's real Arkan backup**. The owner has deferred real-data trials until P3 code is complete.

## Purpose and deployment boundary

This PHP endpoint may be hosted by the Arkan IT operator **inside the trusted Arkan SQL Server network** (IIS/Windows or a trusted PHP host). It requires PHP with pdo_sqlsrv, a TLS-terminating HTTPS site and a least-privilege SQL Server **SELECT-only** principal. FOODEX can use the Connector API instead of requiring pdo_sqlsrv on its own cPanel shared host.

Required server environment variables: `ARKAN_CONNECTOR_TOKEN`, `ARKAN_DB_HOST`, `ARKAN_DB_DATABASE` (default `Foodex`), `ARKAN_DB_PORT` (default 1433), `ARKAN_DB_USERNAME`, `ARKAN_DB_PASSWORD`. Never commit real values.

- Point the site's document root to `arkan-connector/public` and rewrite requests to `index.php`.
- Require HTTPS on the public-facing reverse proxy **and** preserve server HTTPS evidence; localhost-only synthetic testing may set `ARKAN_CONNECTOR_LOCAL_TEST_ONLY=1` on a private disposable host (never on a publicly exposed endpoint).
- Send only `Authorization: Bearer <token>` from the FOODEX admin-configured Connector profile. Rotate the token outside version control.
- Exposes only GET `/v1/health`, GET `/v1/schema`, GET `/v1/rows?table=wh_Customers&after_id=0&limit=100`.
- Rejects unknown tables, oversized pages, non-GET requests and bad credentials. No credentials, customer data or stack traces are sent in errors.
- Schema and rows are explicitly allowlisted. No arbitrary SQL, DML, bulk inserts or outbound Arkan stock movement APIs exist in P0–P3.
- Protect the site with IP allowlisting/rate limits and a private network gateway at IIS/proxy layer. Do not expose the SQL Server service to the public internet.
- Before production: add token lifecycle/revocation, request replay/rate-control telemetry, validate SQL Server certificate chain, test both modes against the SAME restored Arkan backup and compare source identities, column sets, paging and failure behavior.

See `docs/integrations/ARKAN_CONNECTOR_P0.md` for the FOODEX-side contract and verification requirements.
