# FOODEX — Google Play submission for three Flutter applications

Issue #4423. Existing store compliance center #990. Permanent demo-store branch #2461 is independent. The new workflow builds real signed Android App Bundles (AAB); it does not replace the canonical FOODEX three-APK / Laravel release factory.

## Identifiers to register in Google Play Console

| Store app name | Suggested Arabic name | Android package / Apple Bundle ID | Category | Source version |
| --- | --- | --- | --- | --- |
| FOODEX | فوديكس | com.fiftysolution.foodex.customer | Shopping | 1.0.128+128 |
| FOODEX Driver | فوديكس للسائق | com.fiftysolution.foodex.driver | Business | 1.0.128+128 |
| FOODEX Van | فوديكس للمندوب | com.foodex.van | Business | 1.0.128+128 |

These IDs are enforced in scripts/configure-mobile-native.py. Existing Android and iOS identities must not change when publishing an update. Confirm package availability in the exact Google Play developer account first; the permanent demonstration store project deliberately preserves the same IDs. The backend origin is https://foodex.50sols.com .

## Store descriptions — suggested bilingual copy

### FOODEX (Customer)

- English short description: Shop retail and wholesale products, place orders and track deliveries.
- Arabic short description: تسوق منتجات الجملة والتجزئة، واطلب بسهولة وتابع التوصيل.
- English full description: FOODEX lets eligible customers explore wholesale and retail storefronts, manage their carts and orders, track fulfillment and access account and support services.
- Arabic full description: يتيح لك فوديكس استعراض منتجات الجملة والتجزئة حسب صلاحيات حسابك، وإضافة المنتجات إلى السلة، وإدارة الطلبات ومتابعة التوصيل والوصول إلى خدمات الحساب والدعم.

### FOODEX Driver

- English short description: Manage assigned deliveries and report order status in the field.
- Arabic short description: أدر مهام التوصيل المسندة إليك وحدّث حالة الطلبات.
- English full description: FOODEX Driver helps authorized company drivers view assigned deliveries, update progress and record delivery outcomes with location reporting during active delivery operations.
- Arabic full description: يساعد تطبيق فوديكس للسائق مستخدمي الشركة المصرح لهم على عرض مهام التوصيل المسندة، وتحديث حالة التنفيذ وتسجيل نتائج التسليم، مع استخدام خدمات الموقع أثناء المهام الفعلية.

### FOODEX Van

- English short description: Manage van routes, visits and authorized mobile sales activities.
- Arabic short description: أدر مسارات التوزيع والزيارات وعمليات البيع الميداني.
- English full description: FOODEX Van supports authorized van sales and distribution teams with assigned routes, customer visits, operational orders and mobile field-sales workflows.
- Arabic full description: يساعد تطبيق فوديكس للمندوب فرق التوزيع والبيع الميداني المصرح لها على إدارة المسارات وزيارات العملاء والطلبات وعمليات البيع الميداني.

These descriptions are suggestions, not proof of store acceptance. Review shipped features and actual app behavior before submitting.

## Public legal/support URLs

| Play Console field | URL |
| --- | --- |
| Privacy Policy | https://foodex.50sols.com/privacy |
| Support | https://foodex.50sols.com/support |
| Terms | https://foodex.50sols.com/terms |
| Customer account deletion | https://foodex.50sols.com/account-deletion |
| Website | https://foodex.50sols.com |

Check live HTTP availability before the first submission. Fill in real owner/legal name, support email, phone (if required), country availability, content rating, target audiences, paid/free selection, test/reviewer accounts and the Google Play Data safety declarations. Review location, push, order, account and diagnostic data per individual app, not through one shared form. Driver and Van are role-restricted staff apps; represent their access accurately in the listing.

## Recommended screenshots and graphics

- Customer: Login, Home/Catalog, Product and Cart, Orders/Tracking, Account.
- Driver: Login, Assigned Jobs, Job Details, Delivery Status, Account.
- Van: Login, Assigned Routes, Customer Visits, Van Order/Sales, Account.
- Prepare genuine screenshots from working apps, a 512x512 PNG icon and a 1024x500 feature graphic for Google Play. Confirm all artwork sizes and content in the current console.

## GitHub Actions: Android build and internal-test upload

Go to repository Settings > Secrets and variables > Actions. For each app add the four secret keys below. The keystore MUST be the original production upload key recognized by Google Play App Signing. Never store an upload key, key password, reviewer credentials or service-account JSON in Git.

| App | Keystore BASE64 | Store password | Alias | Alias password |
| --- | --- | --- | --- | --- |
| Customer | FOODEX_CUSTOMER_UPLOAD_KEYSTORE_BASE64 | FOODEX_CUSTOMER_KEYSTORE_PASSWORD | FOODEX_CUSTOMER_KEY_ALIAS | FOODEX_CUSTOMER_KEY_PASSWORD |
| Driver | FOODEX_DRIVER_UPLOAD_KEYSTORE_BASE64 | FOODEX_DRIVER_KEYSTORE_PASSWORD | FOODEX_DRIVER_KEY_ALIAS | FOODEX_DRIVER_KEY_PASSWORD |
| Van | FOODEX_VAN_UPLOAD_KEYSTORE_BASE64 | FOODEX_VAN_KEYSTORE_PASSWORD | FOODEX_VAN_KEY_ALIAS | FOODEX_VAN_KEY_PASSWORD |

On macOS, make the keystore BASE64 value with the command: base64 < upload.jks | tr -d '\\n'. Create new private upload keys locally only for apps that do not already have a registered Google Play upload key. Back up each key securely and use the same key for all future updates.

Create repository Environment **google-play-internal**, enable **Required reviewers** (environment approval) and store secret **FOODEX_GOOGLE_PLAY_SERVICE_ACCOUNT_JSON** inside that environment. Its value is the complete Google Cloud service-account JSON with Google Play Developer API enabled; invite the service-account email in Play Console > Users and permissions and grant access to all selected apps. Use the service account for the correct developer account. Demo and production accounts must not share a mismatched publishing credential.

After merging the PR, go to Actions > **FOODEX Three-App Google Play AAB** > Run workflow. Choose app=all/customer/driver/van and delivery=build_only for the first run. Each selected app produces a signed AAB file, a SHA-256 checksum and BUILD_INFO.json as downloadable GitHub Actions artifacts. The workflow checks synchronized VERSION, 3 pubspecs, 6 submission metadata lanes, the repository store audit, Flutter analysis/tests and AAB signing. Missing production signing data stops the job; it never silently falls back to debug signing.

To upload the next build to Google Play **Internal testing only**, choose delivery=internal_testing. This requires the Environment approval and configured service account. The upload action never targets the public production track.

**First-time requirement:** Register each app in Google Play Console, complete its setup and manually upload the first signed AAB / enroll in Play App Signing. The publishing API cannot create an unknown package. Later updates must use strictly higher unused versionCodes. The current source is version 1.0.128 with build 128, which may be already consumed on a store account; use the canonical FOODEX version promotion process to update VERSION and all three pubspecs in sync for later releases.

## iOS / App Store Connect — not yet implemented

Customer and Driver have only iOS README scaffolding; Van has no iOS Runner. Building three IPA files requires generating and verifying native iOS projects, registering the same Bundle IDs in Apple Developer and Firebase Apple apps, configuring APNs, obtaining production certificates and provisioning profiles, and validating macOS release archive/export and TestFlight uploads. No signed IPA or Apple Store upload is produced by this Android workflow. Report Apple publication as BLOCKED until that implementation and actual signing/build evidence exist.

## Submission acceptance

An Actions build success proves artifact creation, not Play approval. Final publication requires actual Play Console acceptance, manual review of privacy declarations and screenshots, reviewer account readiness, ownership of the three IDs, and explicit rollout approval. The existing release-factory three APK + Laravel update contract remains mandatory for platform releases.
