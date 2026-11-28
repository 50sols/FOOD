#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Build-host only, not a web endpoint. Sign a staged update ZIP using a
 * protected Ed25519 secret held in environment, never in Git or in the ZIP.
 */
require __DIR__.'/../backend/vendor/autoload.php';

use App\Domain\Updater\ComposerRuntimeContract;
use App\Domain\Updater\SignedUpdatePublisher;
use App\Domain\Updater\TrustedUpdateSignatureVerifier;
use App\Domain\Updater\UpdatePackageManifest;
use App\Domain\Updater\UpdatePackageValidator;
use App\Domain\Updater\SignedUpdateEnvelope;
use Symfony\Component\Process\Process;

try {
    $options = getopt('', [
        'package:', 'target-version:', 'minimum-current-version:',
        'release-notes-file:', 'contains-migrations:', 'output:',
    ]);
    foreach (['package', 'target-version', 'minimum-current-version', 'release-notes-file', 'contains-migrations', 'output'] as $key) {
        if (! isset($options[$key]) || ! is_string($options[$key]) || $options[$key] === '') {
            throw new RuntimeException('Required update publisher argument is missing.');
        }
    }
    if (! in_array($options['contains-migrations'], ['0', '1'], true)) {
        throw new RuntimeException('Migration declaration must be 0 or 1.');
    }
    $keyId = getenv('FOODEX_UPDATE_SIGNING_KEY_ID');
    $secret = getenv('FOODEX_UPDATE_SIGNING_SECRET_KEY_B64');
    if (! is_string($keyId) || $keyId === '' || ! is_string($secret) || $secret === '') {
        throw new RuntimeException('Protected publisher credentials are unavailable.');
    }

    $zipPath = $options['package'];
    $notesPath = $options['release-notes-file'];
    $outputPath = $options['output'];
    $expectedSourceSha = getenv('FOODEX_UPDATE_EXPECTED_SOURCE_SHA');
    $provenancePath = dirname($zipPath).'/FOODEX-Update.json';
    if (basename($zipPath) !== 'FOODEX-Update.zip'
        || ! is_string($expectedSourceSha)
        || preg_match('/\A[a-f0-9]{40}\z/D', $expectedSourceSha) !== 1) {
        throw new RuntimeException('Publisher source SHA is not pinned.');
    }
    if (! is_file($zipPath) || ! is_readable($zipPath)
        || ! is_file($notesPath) || ! is_readable($notesPath)) {
        throw new RuntimeException('Package or release notes are unavailable.');
    }
    foreach ([$zipPath, $notesPath, $provenancePath, $outputPath] as $path) {
        for ($candidate = $path; ; $candidate = dirname($candidate)) {
            if (is_link($candidate)) {
                throw new RuntimeException('Publisher paths may not use symlinks.');
            }
            if (dirname($candidate) === $candidate) {
                break;
            }
        }
    }
    // A PHP stream wrapper (e.g. php://temp) can accept exclusive writes
    // without producing a real on-disk release artifact.
    if (str_contains($outputPath, '://')) {
        throw new RuntimeException('Publisher output must be a filesystem path.');
    }
    if (file_exists($outputPath) || is_link($outputPath)) {
        throw new RuntimeException('Publisher refuses to replace an existing sidecar.');
    }

    $sha = hash_file('sha256', $zipPath);
    $notes = file_get_contents($notesPath);
    if (! is_string($sha) || ! is_string($notes) || strlen($notes) > 5000) {
        throw new RuntimeException('Release inputs cannot be read or exceed limits.');
    }

    // Ed25519 authenticates bytes, not an unverified Composer/vendor baseline.
    // A diagnostic ZIP built against legacy v1.0.125 (no tracked composer.lock)
    // must never become a trusted production Upgrade package by signing alone.
    if (! is_file($provenancePath) || ! is_readable($provenancePath)) {
        throw new RuntimeException('Publisher source provenance is missing.');
    }
    try {
        $source = json_decode((string) file_get_contents($provenancePath), true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException('Publisher source provenance is invalid.');
    }
    if (! is_array($source)
        || ($source['available'] ?? null) !== true
        || ($source['requires_full_redeploy'] ?? null) !== false
        || ($source['composer_production_lock_verified'] ?? null) !== true
        || ($source['package'] ?? null) !== basename($zipPath)
        || ($source['target_version'] ?? null) !== $options['target-version']
        || ($source['minimum_current_version'] ?? null) !== $options['minimum-current-version']
        || ($source['contains_migrations'] ?? null) !== ($options['contains-migrations'] === '1')
        || ($source['release_notes'] ?? null) !== $notes
        || ! is_string($source['sha256'] ?? null)
        || ! hash_equals($sha, $source['sha256'])
        || ($source['source_commit'] ?? null) !== $expectedSourceSha
        || ! is_string($source['source_base'] ?? null)
        || preg_match('/\A[a-f0-9]{40}\z/D', $source['source_base']) !== 1) {
        throw new RuntimeException('Publisher lacks verified production source compatibility.');
    }

    // A producer-controlled JSON boolean is not cryptographic evidence of
    // Composer compatibility. Recompute against the actual reviewed Git
    // checkout before allowing the protected release key to sign anything.
    // This intentionally refuses historical bases without tracked lockfiles.
    $repository = realpath(__DIR__.'/..');
    if (! is_string($repository)) {
        throw new RuntimeException('Signing source checkout is unavailable.');
    }
    $gitEnvironment = ['FOODEX_UPDATE_SIGNING_SECRET_KEY_B64' => false];
    $head = new Process(['git', 'rev-parse', 'HEAD'], $repository, $gitEnvironment);
    $head->run();
    if (! $head->isSuccessful() || trim($head->getOutput()) !== $expectedSourceSha) {
        throw new RuntimeException('Publisher source checkout does not match pinned commit.');
    }

    // A pinned HEAD and byte-identical Composer files are insufficient if
    // other tracked runtime files are staged or edited in the signing checkout.
    // Reject both index and working-tree drift before issuing an Ed25519 sidecar.
    // Untracked release staging artifacts are deliberately not part of this check.
    $trackedStatus = new Process(
        ['git', 'status', '--porcelain=v1', '--untracked-files=no'],
        $repository, $gitEnvironment,
    );
    $trackedStatus->run();
    if (! $trackedStatus->isSuccessful()) {
        throw new RuntimeException('Publisher cannot verify tracked source checkout.');
    }
    ComposerRuntimeContract::assertCleanTrackedCheckout($trackedStatus->getOutput());

    // HEAD alone does not attest to the bytes actually read from this checkout.
    // A staged or unstaged Composer edit must not be signed under an unrelated
    // source_commit, even if its production dependency declarations happen to
    // compare equal to the supported release. Compare exact Git object bytes
    // before checking supported-base compatibility or accessing the signer.
    foreach (['backend/composer.json', 'backend/composer.lock'] as $composerFile) {
        $pinnedComposerFile = new Process([
            'git', 'show', $expectedSourceSha.':'.$composerFile,
        ], $repository, $gitEnvironment);
        $pinnedComposerFile->run();
        if (! $pinnedComposerFile->isSuccessful()) {
            throw new RuntimeException('Pinned Composer source cannot be verified.');
        }
        $checkoutComposerFile = file_get_contents($repository.'/'.$composerFile);
        if (! is_string($checkoutComposerFile)) {
            throw new RuntimeException('Composer checkout source is unavailable.');
        }
        ComposerRuntimeContract::assertPinnedSourceBytes(
            $pinnedComposerFile->getOutput(), $checkoutComposerFile, $composerFile,
        );
    }

    // The release builder checks Composer's runtime metadata, but its
    // provenance boolean is not independent evidence for a protected signer.
    // Recheck the same source-base contract before touching the signing key:
    // an unchanged composer.lock does NOT prove an unchanged autoloader,
    // Composer plugin policy, package discovery or vendor layout.
    $baselineComposer = new Process([
        'git', 'show', $source['source_base'].':backend/composer.json',
    ], $repository, $gitEnvironment);
    $baselineComposer->run();
    if (! $baselineComposer->isSuccessful()) {
        throw new RuntimeException('Supported release has no verifiable Composer runtime contract.');
    }
    $currentComposerPath = $repository.'/backend/composer.json';
    if (! is_file($currentComposerPath) || ! is_readable($currentComposerPath)) {
        throw new RuntimeException('Production Composer runtime contract is unavailable.');
    }
    try {
        $previousComposer = json_decode($baselineComposer->getOutput(), true, 64, JSON_THROW_ON_ERROR);
        $currentComposer = json_decode(
            (string) file_get_contents($currentComposerPath), true, 64, JSON_THROW_ON_ERROR,
        );
    } catch (JsonException) {
        throw new RuntimeException('Production Composer runtime contract is invalid.');
    }
    ComposerRuntimeContract::assertCompatible($previousComposer, $currentComposer);

    $baseline = new Process([
        'git', 'show', $source['source_base'].':backend/composer.lock',
    ], $repository, $gitEnvironment);
    $baseline->run();
    if (! $baseline->isSuccessful()) {
        throw new RuntimeException('Supported release has no verifiable production Composer lock.');
    }
    try {
        $previousLock = json_decode($baseline->getOutput(), true, 64, JSON_THROW_ON_ERROR);
        $currentLock = json_decode(
            (string) file_get_contents($repository.'/backend/composer.lock'),
            true, 64, JSON_THROW_ON_ERROR,
        );
    } catch (JsonException) {
        throw new RuntimeException('Production Composer lock provenance is invalid.');
    }
    if (! is_array($previousLock) || ! is_array($currentLock)
        || ! is_array($previousLock['packages'] ?? null)
        || ! is_array($currentLock['packages'] ?? null)) {
        throw new RuntimeException('Production Composer lock provenance is invalid.');
    }
    foreach ([
        'packages', 'platform', 'platform-overrides', 'plugin-api-version',
        'aliases', 'stability-flags', 'minimum-stability', 'prefer-stable',
    ] as $field) {
        if (($previousLock[$field] ?? null) !== ($currentLock[$field] ?? null)) {
            throw new RuntimeException('Production Composer dependencies differ from supported release.');
        }
    }

    $manifest = new UpdatePackageManifest(
        $options['target-version'], $options['minimum-current-version'],
        $sha, $notes, $options['contains-migrations'] === '1',
    );
    // Never issue a trusted-looking signature for corrupt/non-ZIP bytes or a
    // false migration declaration. This is the same domain validator used
    // during installation, and must pass before any sidecar is created.
    (new UpdatePackageValidator)->validate(
        $manifest, $manifest->minimumCurrentVersion, $zipPath,
    );
    // Reject extraction aliases before Ed25519 signing: a valid checksum and
    // readable ZIP do not make an archive safe for cPanel/Windows extractors.
    $archive = new ZipArchive;
    if ($archive->open($zipPath) !== true) {
        throw new RuntimeException('Unsafe update archive.');
    }
    try {
        $portableNames = [];
        $portableFiles = [];
        for ($index = 0; $index < $archive->numFiles; $index++) {
            $name = $archive->getNameIndex($index);
            if (! is_string($name) || $name === ''
                || str_contains($name, "\\")
                || preg_match('~\\A(?:/|[A-Za-z]:)|(?:\\A|/)\\.{1,2}(?:/|\\z)|//|[\\x00-\\x1F\\x7F]~D', $name) === 1) {
                throw new RuntimeException('Unsafe update archive member path.');
            }
            $parts = explode('/', rtrim($name, '/'));
            foreach ($parts as $part) {
                if ($part !== rtrim($part, ' .')
                    || preg_match('/[<>:"|?*]/', $part) === 1
                    || preg_match('/\\A(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\\..*)?\\z/iD', $part) === 1) {
                    throw new RuntimeException('Unsafe cross-platform update member name.');
                }
            }
            $portableName = strtolower(rtrim($name, '/'));
            if (isset($portableNames[$portableName])) {
                throw new RuntimeException('Ambiguous duplicate update archive member.');
            }
            $portableNames[$portableName] = true;
            if (! str_ends_with($name, '/')) {
                $portableFiles[$portableName] = true;
            }
            if ($archive->getExternalAttributesIndex($index, $os, $attributes)
                && $os === ZipArchive::OPSYS_UNIX
                && (($attributes >> 16) & 0170000) === 0120000) {
                throw new RuntimeException('Update archive must not contain symlinks.');
            }
        }
        // A file cannot also act as a parent directory on extraction.
        foreach ($portableNames as $name => $_) {
            $parts = explode('/', $name);
            array_pop($parts);
            while ($parts !== []) {
                if (isset($portableFiles[implode('/', $parts)])) {
                    throw new RuntimeException('Update archive file/directory path collision.');
                }
                array_pop($parts);
            }
        }
    } finally {
        $archive->close();
    }
    $verifier = new TrustedUpdateSignatureVerifier;
    $json = (new SignedUpdatePublisher($verifier))->issue($manifest, $keyId, $secret);
    // Validate the final signed envelope format before publication.
    SignedUpdateEnvelope::parse($json);
    $output = fopen($outputPath, 'x');
    if ($output === false) {
        throw new RuntimeException('Publisher cannot create an exclusive sidecar output.');
    }
    $openedStat = fstat($output);
    $written = false;
    $closed = false;
    $matchingPath = false;
    try {
        if (! is_array($openedStat) || ($openedStat['mode'] & 0170000) !== 0100000) {
            throw new RuntimeException('Publisher output is not a regular file.');
        }
        if (fwrite($output, $json) !== strlen($json) || ! fflush($output)) {
            throw new RuntimeException('Publisher could not write signed sidecar.');
        }
        $written = true;
    } finally {
        $closed = fclose($output);
        // Only clean up the same inode created with exclusive mode. Never
        // unlink an attacker-swapped path, symlink or pre-existing artifact.
        $currentStat = @lstat($outputPath);
        $matchingPath = is_array($openedStat) && is_array($currentStat)
            && ($currentStat['mode'] & 0170000) === 0100000
            && $currentStat['dev'] === $openedStat['dev']
            && $currentStat['ino'] === $openedStat['ino'];
        if ((! $written || ! $closed) && $matchingPath) {
            @unlink($outputPath);
        }
    }
    if (! $closed || ! $matchingPath) {
        throw new RuntimeException('Publisher sidecar could not be safely finalized.');
    }
    fwrite(STDOUT, "Signed sidecar issued; distribute only after release acceptance.\n");
} catch (Throwable $exception) {
    // Never print arguments, secret values, or internal exception detail.
    fwrite(STDERR, "Signed update publisher refused the release inputs.\n");
    exit(1);
}
