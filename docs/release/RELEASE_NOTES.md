# FOODEX 1.0.128 — Native Bag/Carton Sales — Release Notes

## Release identity
- Laravel Dashboard/backend: `1.0.128`.
- Customer, Driver and Van Android apps: `1.0.128+128`.
- Base release: `main@ce5a208a4cc2be7b0102410c2440a1e5ec8646fa`, `1.0.127`. Independent of any Arkan branch or ERP connector.

## Business behavior
- Each same-product selling unit gets its own cart/order row while stock and commercial quotas are checked against their total base bag quantity.
- Base bag price and carton conversion are managed in the existing catalog product dialog. Carton price derives from the base bag price.
- A 12-bag carton plus two loose bags counts as 14 bags, retaining invoice and delivery unit snapshots.
- The user can select mixed selling or full-carton-only policy. Customer cart and Driver delivery UI present selected unit counts correctly. The Van app remains part of the mandatory release set.

## Safety and required proof
- No main merge or publication before required exact-head checks and independent review.
- Validate actual Setup ZIP installation and actual Update ZIP migration from 1.0.127, preserving .env, uploads, orders and existing cart rows.
- Verify package digest and trusted OIDC signature; do not rely on SHA-256 alone. Test rollback/recovery and prevent concurrent updates.
- APKs, Setup ZIP, Update ZIP, manifest, checksums and provenance must share one verified source SHA.
- Do not assert that production is upgraded merely because an artifact was built or published.
