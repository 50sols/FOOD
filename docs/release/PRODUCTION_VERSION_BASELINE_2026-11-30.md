# FOODEX — Production Version Baseline (30 November 2026)

> **Owner-attested deployment snapshot.** This is the release-number handoff for the *existing* production site, not a new release, deployment verification, or green-light to publish.
>
> **تأكيد المالك بتاريخ 30/11/2026:** النسخة الأخيرة المرفوعة على `foodex.50sols.com` هي **1.0.127**؛ الإصدار القادم عند بدء التحديث التالي هو **1.0.128**.

| Field | Recorded value |
|---|---|
| Owner statement date (Asia/Kuwait) | **2026-11-30** |
| Production URL | **https://foodex.50sols.com** |
| Production site / Dashboard latest uploaded version | **1.0.127** — reported directly by project owner |
| **Next intended release version** | **1.0.128** — target only, **not published or deployed** |
| Source branch for future work | Protected `main` |
| Baseline repository HEAD observed when recorded | `ce5a208a4cc2be7b0102410c2440a1e5ec8646fa` |
| Evidence class | Owner-attested live-upload version; repository version metadata cross-checked |
| Live server build SHA / installed package digest / health check | **Not independently supplied or verified** |

## Cross-check against repository metadata at the recording date

- Root [`VERSION`](../../VERSION) is **`1.0.127`**.
- [`docs/release/RELEASE_REGISTRY.json`](RELEASE_REGISTRY.json) has **`current_version: 1.0.127`**, with 1.0.127 already registered; registry publication is not itself evidence of installation on the live server.
- [`CHANGELOG.md`](../../CHANGELOG.md) and [`UPDATE_NOTES_1.0.127.md`](UPDATE_NOTES_1.0.127.md) document the 1.0.127 release.
- This dated snapshot records the owner's confirmation that 1.0.127 was actually uploaded to the stated production site as of 2026-11-30. It does **not** assert which Customer, Driver or Van APK builds are installed on user devices.

## Rules for the next 1.0.128 delivery

1. Treat **1.0.127** as the latest *owner-reported* live version when planning the next dashboard/backend update to **1.0.128**, unless the owner supplies a newer verified live deployment record.
2. **Do not** modify root `VERSION`, release registry `current_version`, mobile version fields, immutable release notes/tags or ZIP manifests to 1.0.128 **just because of this record**. Such changes belong to a scoped, tested 1.0.128 release.
3. For the actual release, produce **`FOODEX-Setup-v1.0.128.zip`** and **`FOODEX-Update-v1.0.128.zip`** (or the repository's contract-compliant, clearly mapped canonical artifact names), signed manifests/provenance/checksums and build information from the exact validated final commit. Ensure the Update ZIP supports the live **1.0.127 → 1.0.128** upgrade without losing `.env`, database records, uploads, storage, backups, credentials or live configuration; run actual-package fresh-install, upgrade and recovery acceptance. Preserve the previously published 1.0.127 assets.
4. Require complete exact-head CI, authorization and cross-tenant regressions, backup/restore evidence, and a post-deploy health check **before claiming 1.0.128 production-ready or deployed**. Deployment itself remains an explicit owner operation.
5. Work only from the current protected `main`. `Foodex_V2` is retained separately as an archived branch; **do not merge, cherry-pick or port V2 implementation into main**.

## Reference and provenance

- GitHub tracking: [Issue #4417](https://github.com/50sols/FOOD/issues/4417).
- Recorded on **2026-11-30** from the owner's direct statement. Version-source metadata was checked on protected `main`; the live production application endpoint, installed build SHA and package hashes were **not** independently inspected during this bookkeeping change.
- If a future owner statement reports a new real deployment, add a **new dated snapshot**, retaining this one as historical evidence rather than silently rewriting it.
