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

    /**
     * Git's tracked porcelain status includes staged and unstaged changes,
     * including deletions, renames, and mode changes. Do not treat a pinned
     * HEAD as proof of a clean release checkout.
     */
    public static function assertCleanTrackedCheckout(string $porcelainStatus): void
    {
        if (trim($porcelainStatus) !== '') {
            throw new RuntimeException('Signer checkout has tracked source modifications.');
        }
    }

    /**
     * Refuse dirty Composer source files in a purported exact-source-SHA
     * signing checkout. This is distinct from dependency compatibility:
     * even a harmless whitespace-only modification breaks reproducibility.
     */
    public static function assertPinnedSourceBytes(
        string $committedBytes,
        string $checkoutBytes,
        string $path,
    ): void {
        if ($committedBytes === '' || $checkoutBytes === ''
            || ! hash_equals(hash('sha256', $committedBytes), hash('sha256', $checkoutBytes))) {
            throw new RuntimeException('Signer checkout differs from pinned source: '.$path);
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
