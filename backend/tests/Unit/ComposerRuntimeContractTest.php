<?php

namespace Tests\Unit;

use App\Domain\Updater\ComposerRuntimeContract;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ComposerRuntimeContractTest extends TestCase
{
    /** @return array<string, mixed> */
    private function composer(): array
    {
        return [
            'require' => ['php' => '^8.2', 'laravel/framework' => '^12.0'],
            'autoload' => ['psr-4' => ['App\\' => 'app/']],
            'repositories' => [['type' => 'composer', 'url' => 'https://repo.example.invalid']],
            'extra' => ['laravel' => ['dont-discover' => []]],
            'scripts' => ['post-autoload-dump' => ['@php artisan package:discover']],
            'config' => [
                'allow-plugins' => ['trusted/composer-plugin' => true],
                'optimize-autoloader' => true,
                'preferred-install' => 'dist',
            ],
        ];
    }

    public function test_unchanged_runtime_allows_dev_only_and_nonruntime_config_changes(): void
    {
        $previous = $this->composer();
        $current = $previous;
        $current['require'] = [
            'laravel/framework' => '^12.0',
            'php' => '^8.2',
        ];
        $current['require-dev'] = ['phpunit/phpunit' => '^11.0'];
        $current['autoload-dev'] = ['psr-4' => ['Tests\\' => 'tests/']];
        $current['config']['sort-packages'] = true;
        $current['config']['preferred-install'] = 'source';

        ComposerRuntimeContract::assertCompatible($previous, $current);
        $this->addToAssertionCount(1);
    }

    public function test_signer_rejects_changes_to_every_production_composer_runtime_section(): void
    {
        $changes = [
            'require' => ['php' => '^8.4'],
            'autoload' => ['psr-4' => ['App\\' => 'new-app/']],
            'repositories' => [['type' => 'path', 'url' => './vendor-source']],
            'replace' => ['illuminate/contracts' => '*'],
            'provide' => ['virtual/queue' => '*'],
            'conflict' => ['laravel/framework' => '<12.0'],
            'extra' => ['laravel' => ['dont-discover' => ['unsafe/provider']]],
            'bin' => ['bin/new-tool'],
            'scripts' => ['post-autoload-dump' => ['@php artisan unsafe:discover']],
        ];

        foreach ($changes as $section => $replacement) {
            $current = $this->composer();
            $current[$section] = $replacement;
            try {
                ComposerRuntimeContract::assertCompatible($this->composer(), $current);
                $this->fail('Composer section changed without rejection: '.$section);
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('runtime '.$section.' differs', $exception->getMessage());
            }
        }
    }

    public function test_signer_rejects_plugin_policy_and_autoloader_layout_drift(): void
    {
        $changes = [
            'allow-plugins' => ['trusted/composer-plugin' => false],
            'vendor-dir' => 'custom-vendor',
            'bin-dir' => 'custom-bin',
            'platform-check' => false,
            'autoloader-suffix' => 'NewSuffix',
            'classmap-authoritative' => true,
            'optimize-autoloader' => false,
            'apcu-autoloader' => true,
            'prepend-autoloader' => false,
            'use-include-path' => true,
        ];

        foreach ($changes as $setting => $replacement) {
            $current = $this->composer();
            $current['config'][$setting] = $replacement;
            try {
                ComposerRuntimeContract::assertCompatible($this->composer(), $current);
                $this->fail('Composer runtime config changed without rejection: '.$setting);
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('config.'.$setting.' differs', $exception->getMessage());
            }
        }
    }

    public function test_signer_rejects_malformed_composer_structures_before_signing(): void
    {
        foreach ([null, [], ['require' => 'not-an-object'], ['config' => []]] as $bad) {
            try {
                ComposerRuntimeContract::assertCompatible($bad, $this->composer());
                $this->fail('Malformed Composer baseline should fail closed.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('require declarations', $exception->getMessage());
            }
        }

        $current = $this->composer();
        $current['config'] = 'unsafe';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('runtime config must be an object');
        ComposerRuntimeContract::assertCompatible($this->composer(), $current);
    }
}
