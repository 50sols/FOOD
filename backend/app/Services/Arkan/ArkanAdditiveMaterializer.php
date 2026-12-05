<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class ArkanAdditiveMaterializer
{
    public const SOURCE_SYSTEM = 'foodex_sqlserver';

    /**
     * Import only missing authoritative identities. Never update a pre-existing business record.
     *
     * @param  list<array<string,mixed>>  $rows
     * @return array{created:int,linked:int,skipped:int,conflicts:int,observations:int}
     */
    public function apply(string $domain, array $rows, int $storeId, ?int $catalogId = null, ?int $unitId = null): array
    {
        if (! in_array($domain, ['customers', 'products', 'representatives', 'assignments'], true)) {
            throw new RuntimeException('Unknown Arkan import domain.');
        }

        $counts = ['created' => 0, 'linked' => 0, 'skipped' => 0, 'conflicts' => 0, 'observations' => 0];

        foreach ($rows as $row) {
            $status = DB::transaction(function () use ($domain, $row, $storeId, $catalogId, $unitId): string {
                return match ($domain) {
                    'customers' => $this->customer($row, $storeId),
                    'products' => $this->product($row, $storeId, $catalogId, $unitId),
                    'representatives' => $this->representative($row),
                    'assignments' => $this->assignment($row),
                };
            }, 3);

            $counts[$status]++;
        }

        return $counts;
    }

    /** @param array<string,mixed> $row */
    private function customer(array $row, int $storeId): string
    {
        $sourceKey = $this->sourceKey($row);
        if ($sourceKey === null) {
            return 'skipped';
        }

        $customerId = $this->existingTarget('wh_Customers', $sourceKey, 'customers');
        foreach (['customers', 'b2b_customers', 'b2b_accounts', 'platform_customers'] as $targetTable) {
            $targetId = $this->existingTarget('wh_Customers', $sourceKey, $targetTable);
            if ($targetId !== null && app(ArkanSourceIdentityGuard::class)
                ->conflicts('wh_Customers', $sourceKey, $targetTable, $targetId)) {
                $this->conflict('wh_Customers', $sourceKey, 'inconsistent_historical_source_mapping');

                return 'conflicts';
            }
        }
        $addressTarget = $this->existingTarget('wh_Customers.Address', $sourceKey.':primary', 'addresses');
        if ($addressTarget !== null && app(ArkanSourceIdentityGuard::class)
            ->conflicts('wh_Customers.Address', $sourceKey.':primary', 'addresses', $addressTarget)) {
            $this->conflict('wh_Customers', $sourceKey, 'inconsistent_historical_source_mapping');

            return 'conflicts';
        }
        if ($customerId !== null && $this->claimedByDifferentSource('wh_Customers', $sourceKey, 'customers', $customerId)) {
            $this->conflict('wh_Customers', $sourceKey, 'duplicate_customer_target_identity');

            return 'conflicts';
        }
        // Mapped identities are authoritative only when their linked entities
        // still belong to the same B2B customer. Never splice a B2C identity or
        // another source customer's account into the import.
        if ($customerId !== null && DB::table('customers')
            ->where('id', $customerId)->where('type', '!=', 'b2b')->exists()) {
            $this->conflict('wh_Customers', $sourceKey, 'non_b2b_customer_link');

            return 'conflicts';
        }
        $mappedB2bId = $this->existingTarget('wh_Customers', $sourceKey, 'b2b_customers');
        if ($mappedB2bId !== null) {
            $mappedLegacyId = DB::table('b2b_customers')
                ->where('id', $mappedB2bId)->value('legacy_customer_id');
            if ($customerId === null || $mappedLegacyId === null || (int) $mappedLegacyId !== $customerId) {
                $this->conflict('wh_Customers', $sourceKey, 'inconsistent_b2b_customer_link');

                return 'conflicts';
            }
        }
        $mappedAccountId = $this->existingTarget('wh_Customers', $sourceKey, 'b2b_accounts');
        if ($mappedAccountId !== null) {
            $mappedAccount = DB::table('b2b_accounts')->where('id', $mappedAccountId)
                ->first(['customer_id', 'b2b_customer_id']);
            if ($customerId === null || $mappedAccount === null
                || (int) $mappedAccount->customer_id !== $customerId
                || ($mappedB2bId !== null && (int) $mappedAccount->b2b_customer_id !== $mappedB2bId)) {
                $this->conflict('wh_Customers', $sourceKey, 'inconsistent_b2b_account_link');

                return 'conflicts';
            }
        }
        $platformId = $this->existingTarget('wh_Customers', $sourceKey, 'platform_customers');
        if ($platformId !== null) {
            $mappedLegacy = DB::table('platform_customers')->where('id', $platformId)
                ->value('legacy_customer_id');
            if ($customerId === null || $mappedLegacy === null || (int) $mappedLegacy !== $customerId) {
                $this->conflict('wh_Customers', $sourceKey, 'inconsistent_platform_customer_link');

                return 'conflicts';
            }
        }
        $addressId = $this->existingTarget('wh_Customers.Address', $sourceKey.':primary', 'addresses');
        if ($addressId !== null) {
            $addressOwner = DB::table('addresses')->where('id', $addressId)->value('customer_id');
            if ($customerId === null || $addressOwner === null || (int) $addressOwner !== $customerId) {
                $this->conflict('wh_Customers', $sourceKey, 'inconsistent_customer_address_link');

                return 'conflicts';
            }
        }
        if ($customerId !== null) {
            $existingAccount = DB::table('b2b_accounts')->where('customer_id', $customerId)
                ->first(['id', 'b2b_customer_id']);
            $candidateB2bId = $mappedB2bId ?? DB::table('b2b_customers')
                ->where('legacy_customer_id', $customerId)->value('id');
            if ($existingAccount !== null && $candidateB2bId !== null
                && (int) $existingAccount->b2b_customer_id !== (int) $candidateB2bId) {
                $this->conflict('wh_Customers', $sourceKey, 'inconsistent_native_b2b_account_owner');

                return 'conflicts';
            }
        }
        if ($customerId !== null && ! DB::table('customers')->where('id', $customerId)->exists()) {
            $this->conflict('wh_Customers', $sourceKey, 'deleted_legacy_customer');

            return 'conflicts';
        }

        if ($customerId === null) {
            $name = $this->name($row);
            if ($name === '') {
                $this->conflict('wh_Customers', $sourceKey, 'missing_customer_name');

                return 'conflicts';
            }

            $phone = $this->clean($row['Mobile'] ?? $row['Phone1'] ?? null);
            $email = $this->clean($row['email'] ?? null);

            // Never silently merge by phone or email; existing unmapped identities require review.
            if (($phone !== '' && DB::table('customers')->where('phone', $phone)->exists())
                || ($email !== '' && DB::table('customers')->where('email', $email)->exists())) {
                $this->conflict('wh_Customers', $sourceKey, 'ambiguous_existing_customer');

                return 'conflicts';
            }

            $customerId = (int) DB::table('customers')->insertGetId([
                'user_id' => null,
                'type' => 'b2b',
                'name' => $name,
                'phone' => $phone === '' ? null : $phone,
                'email' => $email === '' ? null : $email,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->link('wh_Customers', $sourceKey, 'customers', $customerId);
            $created = true;
        } else {
            $this->link('wh_Customers', $sourceKey, 'customers', $customerId);
            $created = false;
        }

        $this->ensureB2bCustomer($row, $sourceKey, $customerId);
        $this->ensureAddress($row, $sourceKey, $customerId);

        return $created ? 'created' : 'linked';
    }

    /** @param array<string,mixed> $row */
    private function ensureB2bCustomer(array $row, string $sourceKey, int $customerId): void
    {
        $exists = $this->existingTarget('wh_Customers', $sourceKey, 'b2b_customers');
        if ($exists === null) {
            $exists = DB::table('b2b_customers')->where('legacy_customer_id', $customerId)->value('id');
        }

        if ($exists !== null && DB::table('b2b_customers')->where('id', $exists)->exists()) {
            $this->link('wh_Customers', $sourceKey, 'b2b_customers', (int) $exists);
        } else {
            $base = DB::table('customers')->where('id', $customerId)->first();
            if ($base === null) {
                throw new RuntimeException('Arkan customer link was lost.');
            }

            $id = (int) DB::table('b2b_customers')->insertGetId([
                'legacy_customer_id' => $customerId,
                'user_id' => null,
                'name' => $base->name,
                'phone' => $base->phone,
                'email' => $base->email,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->link('wh_Customers', $sourceKey, 'b2b_customers', $id);
        }

        // Account records that exist already are intentionally immutable for this import.
        $accountId = DB::table('b2b_accounts')->where('customer_id', $customerId)->value('id');
        if ($accountId === null) {
            $accountId = DB::table('b2b_accounts')->insertGetId([
                'customer_id' => $customerId,
                'b2b_customer_id' => (int) $this->existingTarget('wh_Customers', $sourceKey, 'b2b_customers'),
                'company_name' => (string) DB::table('customers')->where('id', $customerId)->value('name'),
                'status' => 'active',
                'credit_limit' => is_numeric($row['CreditLimit'] ?? null)
                    ? max(0, (float) $row['CreditLimit'])
                    : 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->link('wh_Customers', $sourceKey, 'b2b_accounts', (int) $accountId);

        // Customer 360 and platform directories must see imported B2B profiles,
        // without creating a login or replacing an existing platform profile.
        if (Schema::hasTable('platform_customers')) {
            $platformId = $this->existingTarget('wh_Customers', $sourceKey, 'platform_customers');
            if ($platformId === null) {
                $platformId = DB::table('platform_customers')
                    ->where('legacy_customer_id', $customerId)->value('id');
            }
            if ($platformId === null) {
                $base = DB::table('customers')->where('id', $customerId)->first();
                $platformId = DB::table('platform_customers')->insertGetId([
                    'user_id' => null,
                    'legacy_customer_id' => $customerId,
                    'name' => $base->name,
                    'phone' => $base->phone,
                    'email' => $base->email,
                    'is_active' => true,
                    'origin_channel' => 'b2b',
                    'registration_source' => 'import',
                    'registered_at' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            $this->link('wh_Customers', $sourceKey, 'platform_customers', (int) $platformId);
        }
    }

    /** @param array<string,mixed> $row */
    private function ensureAddress(array $row, string $sourceKey, int $customerId): void
    {
        $line = $this->clean($row['Address'] ?? null);
        if ($line === '') {
            return;
        }

        $addressKey = $sourceKey.':primary';
        $mapped = $this->existingTarget('wh_Customers.Address', $addressKey, 'addresses');
        if ($mapped !== null) {
            return;
        }

        // Reuse identical pre-existing address without editing or duplicating it.
        $id = DB::table('addresses')->where('customer_id', $customerId)->where('line1', $line)->value('id');
        if ($id === null) {
            $id = DB::table('addresses')->insertGetId([
                'customer_id' => $customerId,
                'b2b_customer_id' => $this->existingTarget('wh_Customers', $sourceKey, 'b2b_customers'),
                'label' => 'Arkan',
                'line1' => $line,
                'line2' => $this->clean($row['Address2'] ?? null) ?: null,
                'city' => 'Unspecified',
                'area' => null,
                'country_code' => 'EG',
                'is_default' => ! DB::table('addresses')->where('customer_id', $customerId)->exists(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->link('wh_Customers.Address', $addressKey, 'addresses', (int) $id);
    }

    /** @param array<string,mixed> $row */
    private function product(array $row, int $storeId, ?int $catalogId, ?int $unitId): string
    {
        $sourceKey = $this->sourceKey($row);
        if ($sourceKey === null) {
            return 'skipped';
        }

        $id = $this->existingTarget('wh_Items', $sourceKey, 'products');
        if ($id !== null && app(ArkanSourceIdentityGuard::class)
            ->conflicts('wh_Items', $sourceKey, 'products', $id)) {
            $this->conflict('wh_Items', $sourceKey, 'inconsistent_historical_source_mapping');

            return 'conflicts';
        }
        if ($id !== null && $this->claimedByDifferentSource('wh_Items', $sourceKey, 'products', $id)) {
            $this->conflict('wh_Items', $sourceKey, 'duplicate_product_target_identity');

            return 'conflicts';
        }
        if ($id !== null && ! DB::table('products')->where('id', $id)->exists()) {
            $this->conflict('wh_Items', $sourceKey, 'deleted_legacy_product');

            return 'conflicts';
        }

        if ($id === null) {
            if ($catalogId === null || $unitId === null) {
                throw new RuntimeException('B2B catalog and base unit are required.');
            }

            $name = $this->name($row);
            if ($name === '') {
                $this->conflict('wh_Items', $sourceKey, 'missing_product_name');

                return 'conflicts';
            }

            $sku = 'FDX-'.$sourceKey;
            // A matching SKU is not sufficient proof of identity without provenance.
            if (DB::table('products')->where('sku', $sku)->where('catalog_id', $catalogId)->exists()) {
                $this->conflict('wh_Items', $sourceKey, 'ambiguous_existing_product');

                return 'conflicts';
            }

            $id = (int) DB::table('products')->insertGetId([
                'catalog_id' => $catalogId,
                'unit_id' => $unitId,
                'category_id' => null,
                'brand_id' => null,
                'sku' => $sku,
                'name' => $name,
                'description' => null,
                'is_active' => ! (bool) ($row['Inactive'] ?? false),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->link('wh_Items', $sourceKey, 'products', $id);
            $created = true;
        } else {
            $owningCatalog = DB::table('products')->where('id', $id)->value('catalog_id');
            if ($owningCatalog !== null && ! DB::table('catalogs')
                ->where('id', $owningCatalog)->where('store_id', $storeId)
                ->where('channel', 'b2b')->where('is_migration_quarantine', false)->exists()) {
                $this->conflict('wh_Items', $sourceKey, 'cross_store_product_link');

                return 'conflicts';
            }
            $this->link('wh_Items', $sourceKey, 'products', $id);
            $created = false;
        }

        $already = DB::table('store_products')->where('store_id', $storeId)
            ->where('product_id', $id)->exists();
        if (! $already) {
            DB::table('store_products')->insert([
                'store_id' => $storeId,
                'product_id' => $id,
                // Only the very first missing store-product price may be inserted.
                // Existing prices are never overwritten; future Arkan prices are observed separately.
                'price' => isset($row['Pkg1Price5']) && is_numeric($row['Pkg1Price5'])
                    ? max(0, (float) $row['Pkg1Price5'])
                    : null,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->ensureSellingUnits($row, $id, $unitId);
        $this->observePrices($row, $sourceKey, $id);

        return $created ? 'created' : 'linked';
    }

    /**
     * Add missing package definitions only; existing FOODEX package configuration wins.
     *
     * @param  array<string,mixed>  $row
     */
    private function ensureSellingUnits(array $row, int $productId, ?int $unitId): void
    {
        for ($package = 1; $package <= 5; $package++) {
            $code = 'PKG'.$package;
            if (DB::table('product_selling_units')->where('product_id', $productId)
                ->where('code', $code)->exists()) {
                continue;
            }

            $name = $this->clean($row['Pkg'.$package.'Name'] ?? null);
            $quantity = $row['Pkg'.$package.'Qty'] ?? null;
            $conversion = is_numeric($quantity) && (float) $quantity > 0
                ? (float) $quantity
                : 1.0;

            $prices = [];
            for ($tier = 1; $tier <= 5; $tier++) {
                $price = $row['Pkg'.$package.'Price'.$tier] ?? null;
                if (is_numeric($price) && (float) $price > 0) {
                    $prices[] = (float) $price;
                }
            }

            if ($package > 1 && $name === '' && $conversion <= 1 && $prices === []) {
                continue;
            }

            DB::table('product_selling_units')->insert([
                'product_id' => $productId,
                'unit_id' => $package === 1 ? $unitId : null,
                'code' => $code,
                'name' => $name !== '' ? $name : ($package === 1 ? 'Base' : 'Package '.$package),
                'conversion_factor' => number_format($conversion, 3, '.', ''),
                // Imported package prices are source observations, never native
                // fixed-price overrides (including when the master switch is OFF).
                'price' => null,
                // Preserve the native base unit when a mapped product already has one.
                'is_base' => $package === 1 && ! DB::table('product_selling_units')
                    ->where('product_id', $productId)->where('is_base', true)->exists(),
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /** @param array<string,mixed> $row */
    private function observePrices(array $row, string $sourceKey, int $productId): void
    {
        for ($package = 1; $package <= 5; $package++) {
            for ($tier = 1; $tier <= 5; $tier++) {
                $field = 'Pkg'.$package.'Price'.$tier;
                if (! isset($row[$field]) || ! is_numeric($row[$field]) || (float) $row[$field] < 0) {
                    continue;
                }

                $price = number_format((float) $row[$field], 3, '.', '');
                $last = DB::table('arkan_price_observations')
                    ->where('source_item_key', $sourceKey)
                    ->where('package_number', $package)
                    ->where('tier_number', $tier)
                    ->orderByDesc('id')->first(['sequence', 'source_price']);

                if ($last !== null && number_format((float) $last->source_price, 3, '.', '') === $price) {
                    continue;
                }

                DB::table('arkan_price_observations')->insert([
                    'product_id' => $productId,
                    'source_item_key' => $sourceKey,
                    'package_number' => $package,
                    'tier_number' => $tier,
                    'source_price' => $price,
                    'sequence' => $last === null ? 1 : (int) $last->sequence + 1,
                    'observed_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /** @param array<string,mixed> $row */
    private function representative(array $row): string
    {
        $key = $this->sourceKey($row);
        if ($key === null) {
            return 'skipped';
        }

        $existing = DB::table('arkan_sales_representatives')
            ->where('source_system', self::SOURCE_SYSTEM)
            ->where('source_key', $key)->first(['id']);

        if ($existing !== null) {
            return 'linked';
        }

        $name = $this->name($row);
        if ($name === '') {
            $this->conflict('wh_SalesReps', $key, 'missing_representative_name');

            return 'conflicts';
        }

        DB::table('arkan_sales_representatives')->insert([
            'source_system' => self::SOURCE_SYSTEM,
            'source_key' => $key,
            'name' => $name,
            'code' => $this->clean($row['Code'] ?? null) ?: null,
            'is_active_at_import' => ! (bool) ($row['Inactive'] ?? false),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return 'created';
    }

    /** @param array<string,mixed> $row */
    private function assignment(array $row): string
    {
        $sourceKey = $this->sourceKey($row);
        if ($sourceKey === null) {
            return 'skipped';
        }

        foreach (['customers', 'b2b_customers'] as $targetTable) {
            $targetId = $this->existingTarget('wh_Customers', $sourceKey, $targetTable);
            if ($targetId !== null && app(ArkanSourceIdentityGuard::class)
                ->conflicts('wh_Customers', $sourceKey, $targetTable, $targetId)) {
                $this->conflict('wh_Customers', $sourceKey, 'inconsistent_assignment_source_mapping');

                return 'conflicts';
            }
        }
        $b2bId = $this->existingTarget('wh_Customers', $sourceKey, 'b2b_customers');
        if ($b2bId === null || ! DB::table('b2b_customers')->where('id', $b2bId)->exists()) {
            $this->conflict('wh_Customers', $sourceKey, 'unresolved_assignment_customer');

            return 'conflicts';
        }

        // Assignment sync can run independently of customer import: validate
        // lineage here too, or a corrupted mapping could assign another buyer.
        $sourceCustomerId = $this->existingTarget('wh_Customers', $sourceKey, 'customers');
        $mappedLegacyId = DB::table('b2b_customers')
            ->where('id', $b2bId)->value('legacy_customer_id');
        if ($sourceCustomerId === null || $mappedLegacyId === null
            || (int) $mappedLegacyId !== $sourceCustomerId) {
            $this->conflict('wh_Customers', $sourceKey, 'inconsistent_assignment_customer_link');

            return 'conflicts';
        }

        // An absent source column is not an instruction to unassign a customer.
        // Only an explicitly present blank/zero value can represent an unassignment.
        if (! array_key_exists('SalesRepId', $row)) {
            $this->conflict('wh_Customers', $sourceKey, 'missing_assignment_column');

            return 'conflicts';
        }

        $sourceRep = trim((string) ($row['SalesRepId'] ?? ''));
        $repId = null;
        if ($sourceRep !== '' && $sourceRep !== '0') {
            $repId = DB::table('arkan_sales_representatives')
                ->where('source_system', self::SOURCE_SYSTEM)
                ->where('source_key', $sourceRep)
                ->value('id');
            if ($repId === null) {
                $this->conflict('wh_Customers', $sourceKey, 'unresolved_assignment_representative');

                return 'conflicts';
            }
        }

        $last = DB::table('arkan_rep_assignment_events')
            ->where('source_customer_key', $sourceKey)->orderByDesc('id')
            ->first(['sequence', 'representative_id']);

        if ($last !== null && (int) ($last->representative_id ?? 0) === (int) ($repId ?? 0)) {
            return 'linked';
        }

        DB::table('arkan_rep_assignment_events')->insert([
            'b2b_customer_id' => $b2bId,
            'representative_id' => $repId,
            'source_customer_key' => $sourceKey,
            'sequence' => $last === null ? 1 : (int) $last->sequence + 1,
            'reason' => 'source_observed',
            'observed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return 'created';
    }

    private function claimedByDifferentSource(string $table, string $key, string $target, int $id): bool
    {
        $alreadyMapped = DB::table('arkan_import_links')
            ->where('source_system', self::SOURCE_SYSTEM)
            ->where('source_table', $table)
            ->where('target_table', $target)
            ->where('target_id', $id)
            ->where('source_key', '!=', $key)->exists();
        if ($alreadyMapped) {
            return true;
        }

        return Schema::hasTable('legacy_import_mappings')
            && DB::table('legacy_import_mappings')
                ->where('source_system', self::SOURCE_SYSTEM)
                ->where('source_table', $table)
                ->where('target_table', $target)
                ->where('target_id', $id)
                ->where('source_key', '!=', $key)->exists();
    }

    private function existingTarget(string $table, string $key, string $target): ?int
    {
        $own = DB::table('arkan_import_links')
            ->where('source_system', self::SOURCE_SYSTEM)
            ->where('source_table', $table)
            ->where('source_key', $key)
            ->where('target_table', $target)
            ->where('scope_key', 'global')->value('target_id');

        if ($own !== null) {
            return (int) $own;
        }

        if (! Schema::hasTable('legacy_import_mappings')) {
            return null;
        }

        $legacy = DB::table('legacy_import_mappings')
            ->where('source_system', self::SOURCE_SYSTEM)
            ->where('source_table', $table)
            ->where('source_key', $key)
            ->where('target_table', $target)
            ->value('target_id');

        return $legacy === null ? null : (int) $legacy;
    }

    private function link(string $table, string $key, string $target, int $id): void
    {
        DB::table('arkan_import_links')->insertOrIgnore([
            'source_system' => self::SOURCE_SYSTEM,
            'source_table' => $table,
            'source_key' => $key,
            'target_table' => $target,
            'target_id' => $id,
            'scope_key' => 'global',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function conflict(string $table, string $key, string $reason): void
    {
        DB::table('arkan_import_conflicts')->insertOrIgnore([
            'source_table' => $table,
            'source_key' => $key,
            'reason' => $reason,
            'scope_key' => 'global',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @param array<string,mixed> $row */
    private function sourceKey(array $row): ?string
    {
        $value = $row['ID'] ?? null;
        // Decimal/scientific/overflow identifiers must never alias a real Arkan ID.
        if ((! is_int($value) && ! is_string($value))
            || ! preg_match('/^[1-9][0-9]*$/D', (string) $value)
            || filter_var($value, FILTER_VALIDATE_INT) === false) {
            return null;
        }

        return (string) (int) $value;
    }

    /** @param array<string,mixed> $row */
    private function name(array $row): string
    {
        foreach (['Name_Ar', 'Name_En', 'Name'] as $field) {
            $value = $this->clean($row[$field] ?? null);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function clean(mixed $value): string
    {
        return mb_substr(trim((string) ($value ?? '')), 0, 255);
    }
}
