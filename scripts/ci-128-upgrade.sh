#!/usr/bin/env bash
# Accept the exact generated 1.0.128 Dashboard Update ZIP on an actual
# v1.0.127 MySQL installation. Preserve legacy carts, orders, env and uploads;
# assert new same-product bag/carton uniqueness without relying on source migrations.
set -Eeuo pipefail

repo_root="$(git rev-parse --show-toplevel)"
test "$(tr -d '[:space:]' < "$repo_root/VERSION")" = "1.0.128"
package="$repo_root/dist/update/FOODEX-Update.zip"
manifest="$repo_root/dist/update/FOODEX-Update.json"
test -s "$package"
python3 - "$package" "$manifest" <<'PY'
import hashlib, json, pathlib, sys
archive = pathlib.Path(sys.argv[1])
metadata = json.loads(pathlib.Path(sys.argv[2]).read_text(encoding="utf-8"))
assert metadata["target_version"] == "1.0.128"
assert metadata["minimum_current_version"] == "1.0.127"
assert metadata["sha256"] == hashlib.sha256(archive.read_bytes()).hexdigest()
PY
unzip -Z1 "$package" | grep -Fx "backend/database/migrations/2026_11_30_121000_allow_mixed_units_in_cart.php" >/dev/null
workspace="$(mktemp -d)"
cleanup() {
  git -C "$repo_root" worktree remove --force "$workspace/foodex-127" >/dev/null 2>&1 || true
  rm -rf "$workspace"
}
trap cleanup EXIT
git -C "$repo_root" worktree add --detach "$workspace/foodex-127" v1.0.127
backend="$workspace/foodex-127/backend"
cd "$backend"
composer install --no-dev --no-interaction --prefer-dist --no-progress --optimize-autoloader
cat > .env <<'ENV'
APP_NAME=FOODEX
APP_ENV=testing
APP_DEBUG=false
APP_KEY=
APP_URL=http://localhost
LOG_CHANNEL=stderr
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=foodex_upgrade_127
DB_USERNAME=root
DB_PASSWORD=foodex_ci_only
CACHE_STORE=array
SESSION_DRIVER=array
QUEUE_CONNECTION=sync
ENV
php artisan key:generate --force
php artisan migrate --force --no-interaction
php artisan db:seed --class='Database\Seeders\CoreReferenceSeeder' --force --no-interaction
php <<'PHP'
<?php
use Illuminate\Support\Facades\DB;
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$now = date('Y-m-d H:i:s');
$typeId = DB::table('store_types')->where('code', 'B2C')->value('id');
if (! $typeId) throw new RuntimeException('Missing B2C type in v127 seed');
$storeId = DB::table('stores')->insertGetId([
    'store_type_id'=>$typeId, 'code'=>'upgrade-128-store', 'name'=>'Upgrade 128 Store',
    'created_at'=>$now, 'updated_at'=>$now,
]);
$catalogId = app(\App\Services\CatalogOwnership::class)->defaultCatalogForStore($storeId, 'b2c')->id;
$unitId = DB::table('units')->insertGetId([
    'code'=>'UPGRADE-128-BAG','name'=>'Bag','decimal_places'=>0,
    'created_at'=>$now,'updated_at'=>$now,
]);
$productId = DB::table('products')->insertGetId([
    'catalog_id'=>$catalogId, 'unit_id'=>$unitId, 'sku'=>'UPGRADE-128-PRODUCT',
    'name'=>'Upgrade 128 Product', 'is_active'=>true,
    'created_at'=>$now, 'updated_at'=>$now,
]);
$cartId = DB::table('carts')->insertGetId([
    'store_id'=>$storeId,'customer_id'=>null, 'guest_token'=>'ci-upgrade-128',
    'channel'=>'b2c', 'created_at'=>$now, 'updated_at'=>$now,
]);
DB::table('cart_items')->insert([
    'cart_id'=>$cartId,'product_id'=>$productId,'quantity'=>2,
    'unit_price_snapshot'=>1.25,'selling_unit_code'=>null,
    'created_at'=>$now,'updated_at'=>$now,
]);
$customerId=DB::table('customers')->insertGetId([
    'name'=>'Keep this customer','type'=>'b2c','created_at'=>$now,'updated_at'=>$now,
]);
DB::table('orders')->insert([
    'store_id'=>$storeId,'customer_id'=>$customerId,
    'order_number'=>'KEEP-127-128','channel'=>'b2c','status'=>'pending',
    'created_at'=>$now,'updated_at'=>$now,
]);
file_put_contents(storage_path('app/upgrade-127-128-upload-marker.txt'), 'KEEP_UPLOAD_BYTES');
PHP
before_env="$(sha256sum .env | cut -d' ' -f1)"
before_upload="$(sha256sum storage/app/upgrade-127-128-upload-marker.txt | cut -d' ' -f1)"
unzip -q -o "$package" -d "$workspace/foodex-127"
test "$(tr -d '[:space:]' < "$workspace/foodex-127/VERSION")" = "1.0.128"
test "$before_env" = "$(sha256sum .env | cut -d' ' -f1)"
test "$before_upload" = "$(sha256sum storage/app/upgrade-127-128-upload-marker.txt | cut -d' ' -f1)"
php artisan optimize:clear
php artisan migrate --force --no-interaction
php artisan db:seed --class='Database\Seeders\BuiltInJobRoleSeeder' --force --no-interaction
php artisan migrate --force --no-interaction
php <<'PHP'
<?php
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$cartId=DB::table('carts')->where('guest_token','ci-upgrade-128')->value('id');
$productId=DB::table('products')->where('sku','UPGRADE-128-PRODUCT')->value('id');
$legacy=DB::table('cart_items')->where('cart_id',$cartId)->where('product_id',$productId)->first();
if (! $legacy || (string)$legacy->selling_unit_key !== '' || (float)$legacy->quantity !== 2.0) {
    throw new RuntimeException('Legacy loose-bag cart row was not preserved');
}
$now=date('Y-m-d H:i:s');
$carton=[
    'cart_id'=>$cartId,'product_id'=>$productId,
    'selling_unit_key'=>'CARTON','selling_unit_code'=>'CARTON',
    'selling_unit_quantity'=>1,'selling_unit_conversion_factor'=>12,
    'quantity'=>12,'unit_price_snapshot'=>1.25,
    'created_at'=>$now,'updated_at'=>$now,
];
DB::table('cart_items')->insert($carton);
$items=DB::table('cart_items')->where('cart_id',$cartId)->where('product_id',$productId)->get();
if ($items->count() !== 2 || abs((float)$items->sum('quantity') - 14.0) > 0.001) {
    throw new RuntimeException('One carton plus two loose bags must consume 14 bags in two lines');
}
try {
    DB::table('cart_items')->insert($carton);
    throw new RuntimeException('Duplicate same-unit cart row was accepted');
} catch (QueryException $exception) {
    // Expected: same product, cart and selling-unit key must be unique.
}
if (! DB::table('orders')->where('order_number','KEEP-127-128')->exists()) {
    throw new RuntimeException('Existing order was lost during upgrade');
}
if (! DB::table('migrations')->where('migration','2026_11_30_121000_allow_mixed_units_in_cart')->exists()) {
    throw new RuntimeException('Native mixed-unit migration was not applied');
}
PHP
test "$before_env" = "$(sha256sum .env | cut -d' ' -f1)"
test "$before_upload" = "$(sha256sum storage/app/upgrade-127-128-upload-marker.txt | cut -d' ' -f1)"
echo "PASS: actual v127 to v128 Update ZIP preserved legacy cart, order, .env, upload and enforced 14 bag / two-row uniqueness"
