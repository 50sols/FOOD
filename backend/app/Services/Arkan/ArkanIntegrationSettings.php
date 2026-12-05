<?php

namespace App\Services\Arkan;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class ArkanIntegrationSettings
{
    public const KEY = 'arkan_integration_p0';

    private function defaults(): array
    {
        return [
            'enabled' => false,
            'environment' => 'local',
            'customers_enabled' => false,
            'products_enabled' => false,
            'representatives_enabled' => false,
            'assignments_enabled' => false,
            'stock_allocation_percent' => 75,
            'price_authority_enabled' => false,
            'stock_authority_enabled' => false,
            'revision' => 0,
            'connections' => [
                'local' => $this->defaultConnection(),
                'production' => $this->defaultConnection(),
            ],
        ];
    }

    private function defaultConnection(): array
    {
        return [
            'mode' => 'direct_sql',
            'host' => '',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => '',
            'password' => '',
            'endpoint' => '',
            'token' => '',
        ];
    }

    /**
     * Only non-secret settings are ever returned to the Dashboard.
     *
     * @return array<string, mixed>
     */
    public function snapshot(?string $requestedEnvironment = null): array
    {
        $state = $this->load();
        $environment = in_array($requestedEnvironment, ['local', 'production'], true)
            ? $requestedEnvironment
            : (string) $state['environment'];
        $connection = $state['connections'][$environment];

        return [
            'enabled' => (bool) $state['enabled'],
            'environment' => $environment,
            'customers_enabled' => (bool) $state['customers_enabled'],
            'products_enabled' => (bool) $state['products_enabled'],
            'representatives_enabled' => (bool) $state['representatives_enabled'],
            'assignments_enabled' => (bool) $state['assignments_enabled'],
            'stock_allocation_percent' => (int) $state['stock_allocation_percent'],
            'price_authority_enabled' => (bool) $state['price_authority_enabled'],
            'stock_authority_enabled' => (bool) $state['stock_authority_enabled'],
            'revision' => (int) $state['revision'],
            'connection' => [
                'mode' => $connection['mode'],
                'host' => $connection['host'],
                'port' => $connection['port'],
                'database' => $connection['database'],
                'username' => $connection['username'],
                'endpoint' => $connection['endpoint'],
                'password_configured' => $connection['password'] !== '',
                'token_configured' => $connection['token'] !== '',
            ],
        ];
    }

    /** @return array<string,mixed> */
    public function connection(string $environment): array
    {
        if (! in_array($environment, ['local', 'production'], true)) {
            throw new RuntimeException('Unsupported Arkan environment.');
        }

        return $this->load()['connections'][$environment];
    }

    /**
     * This stage stores only the configuration; no customer, product, order or inventory mutation.
     *
     * @param  array<string,mixed>  $input
     */
    public function save(array $input): void
    {
        // Serialize settings changes, including their first-ever insert.
        // An OFF transition must not be overwritten by a concurrent stale ON save.
        Cache::lock('arkan.integration.settings.write', 30)->block(10, function () use ($input): void {
            DB::transaction(function () use ($input): void {
                $setting = Setting::query()
                    ->whereNull('store_id')
                    ->where('key', self::KEY)
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();
                $state = $this->load();
                $environment = (string) $input['environment'];
                $current = $state['connections'][$environment];

                foreach (['mode', 'host', 'database', 'username', 'endpoint'] as $field) {
                    $current[$field] = trim((string) ($input[$field] ?? ''));
                }
                $current['port'] = (int) ($input['port'] ?? 1433);

                // A blank secret means "retain existing"; never echo secrets back to the client.
                foreach (['password', 'token'] as $secret) {
                    if (trim((string) ($input[$secret] ?? '')) !== '') {
                        $current[$secret] = (string) $input[$secret];
                    }
                }

                $state['connections'][$environment] = $current;
                $state['environment'] = $environment;
                $state['enabled'] = (bool) ($input['enabled'] ?? false);
                $state['customers_enabled'] = (bool) ($input['customers_enabled'] ?? false);
                $state['products_enabled'] = (bool) ($input['products_enabled'] ?? false);
                $state['representatives_enabled'] = (bool) ($input['representatives_enabled'] ?? false);
                $state['assignments_enabled'] = (bool) ($input['assignments_enabled'] ?? false);
                $state['stock_allocation_percent'] = min(100, max(0, (int) ($input['stock_allocation_percent'] ?? 75)));
                $state['price_authority_enabled'] = (bool) ($input['price_authority_enabled'] ?? false);
                $state['stock_authority_enabled'] = (bool) ($input['stock_authority_enabled'] ?? false);
                if ($state['enabled']
                    && ($state['price_authority_enabled'] || $state['stock_authority_enabled'])
                    && ! config('arkan.allow_runtime_authority', false)) {
                    throw ValidationException::withMessages([
                        'price_authority_enabled' => [__('arkan_integration.authority_warning')],
                    ]);
                }
                $state['revision']++;

                if (! $setting instanceof Setting) {
                    $setting = new Setting(['store_id' => null, 'key' => self::KEY]);
                }

                // settings.value is a native MySQL JSON column. The ciphertext
                // must be encoded as a JSON string, never stored as raw base64.
                $ciphertext = Crypt::encryptString(json_encode($state, JSON_THROW_ON_ERROR));
                $setting->forceFill([
                    'value' => json_encode($ciphertext, JSON_THROW_ON_ERROR),
                    'is_secret' => true,
                ])->save();
            }, 3);
        });
    }

    /** @return array<string,mixed> */
    private function load(): array
    {
        $defaults = $this->defaults();
        $row = Setting::query()->whereNull('store_id')->where('key', self::KEY)->orderByDesc('id')->first();

        if (! $row instanceof Setting) {
            return $defaults;
        }

        if (! is_string($row->value) || $row->value === '') {
            throw new RuntimeException('Arkan settings cannot be decrypted.');
        }

        $ciphertext = json_decode($row->value, true);
        if (! is_string($ciphertext)) {
            // Backward-compatible with legacy raw ciphertext written on SQLite.
            $ciphertext = $row->value;
        }
        $decoded = json_decode(Crypt::decryptString($ciphertext), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new RuntimeException('Arkan settings are invalid.');
        }

        foreach (['local', 'production'] as $environment) {
            $decoded['connections'][$environment] = array_merge(
                $this->defaultConnection(),
                (array) ($decoded['connections'][$environment] ?? []),
            );
        }

        return array_merge($defaults, $decoded);
    }
}
