<?php

namespace App\Domain\Updater;

use RuntimeException;

/**
 * Composer compatibility boundary for signed, vendor-excluding Update ZIPs.
 *
 * This duplicates the build-host producer's decision independently at the
 * protected signer. A checksum-valid package does not certify an existing
 * host's installed Composer autoloader and production plugin graph.
 */
final class ComposerRuntimeContract
{
    public static function assertCompatible(mixed $previous, mixed $current): void
    {
        if (! is_array($previous) || ! is_array($current)
            || ! is_array($previous['require'] ?? null)
            || ! is_array($current['require'] ?? null)) {
            throw new RuntimeException('Production Composer runtime contract must contain require declarations.');
        }

        // Match scripts/build-update-bundle.py's production-only sections.
        // require-dev and autoload-dev intentionally do not affect vendor
        // compatibility, while package discovery, plugins and script hooks do.
        foreach ([
            'require', 'autoload', 'repositories', 'replace', 'provide',
            'conflict', 'extra', 'bin', 'scripts',
        ] as $section) {
            if (self::canonical($previous[$section] ?? []) !== self::canonical($current[$section] ?? [])) {
                throw new RuntimeException('Production Composer runtime '.$section.' differs from supported base.');
            }
        }

        $previousConfig = $previous['config'] ?? [];
        $currentConfig = $current['config'] ?? [];
        if (! is_array($previousConfig) || ! is_array($currentConfig)) {
            throw new RuntimeException('Production Composer runtime config must be an object.');
        }

        foreach ([
            'allow-plugins', 'vendor-dir', 'bin-dir', 'platform-check',
            'autoloader-suffix', 'classmap-authoritative', 'optimize-autoloader',
            'apcu-autoloader', 'prepend-autoloader', 'use-include-path',
        ] as $setting) {
            if (self::canonical($previousConfig[$setting] ?? null)
                !== self::canonical($currentConfig[$setting] ?? null)) {
                throw new RuntimeException('Production Composer runtime config.'.$setting.' differs from supported base.');
            }
        }
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        // JSON object key order is irrelevant, but list order and scalar
        // types are meaningful. Compare canonical structures strictly.
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $member) {
            $value[$key] = self::canonical($member);
        }

        return $value;
    }
}
