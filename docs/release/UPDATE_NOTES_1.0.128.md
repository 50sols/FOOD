# FOODEX 1.0.128 Update Notes

**Supported direct Dashboard upgrade:** 1.0.127 → 1.0.128, subject to the signed Update manifest's verified compatibility range. This update is independent of the Arkan/ERP integration.

- **Catalog → Products → Selling units:** configure the price of one base bag, the number of bags in each carton, and the permitted mode: mixed carton + loose bags or full cartons only. Carton price derives from bag price multiplied by carton conversion.
- **Cart and checkout:** one product can have two distinct cart rows for its bag and carton units. For a 12-bag carton, one carton plus two loose bags consumes 14 base bags from the same inventory balance. Existing unitless cart rows are retained by the data-preserving migration.
- **Commercial controls:** check combined base-bag demand against product stock/quota, preserve selected units in order snapshots and invoice data, and prevent cross-tenant line leakage.
- **Customer application:** unit-aware cart quantities, unit labels and distinct rows. **Driver application:** preserve delivered selling-unit quantities and packing details; delivery evidence flow remains unchanged. **Van:** inclusion in synchronized release acceptance.
- **Security:** keep .env, customer/order records, uploads and storage. Update packages require a trusted signature and SHA-256 verification, access control, backups, health checks and safe recovery workflow.
- **Release gate:** 1.0.128 Setup ZIP fresh install and actual 1.0.127→1.0.128 Update ZIP upgrade must pass on a clean/reused MySQL environment, with Customer, Driver and Van 1.0.128+128 APKs from one tested final SHA.
- **Production:** do not apply the Update ZIP until all release gates are green and the package's source identity, version and signature are verified. CI cannot prove a live cPanel deployment succeeded.
