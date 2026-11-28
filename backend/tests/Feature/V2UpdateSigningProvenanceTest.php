<?php

namespace Tests\Feature;

use App\Domain\Updater\SignedUpdateEnvelope;
use App\Domain\Updater\TrustedUpdateSignatureVerifier;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use ZipArchive;

class V2UpdateSigningProvenanceTest extends TestCase
{
    private string $dir;

    private string $zip;

    private string $secret;

    private string $public;

    private string $currentHead;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTrue(class_exists(ZipArchive::class));
        $this->assertTrue(function_exists('sodium_crypto_sign_keypair'));
        $head = new Process(['git', 'rev-parse', 'HEAD'], dirname(__DIR__, 3));
        $head->mustRun();
        $this->currentHead = trim($head->getOutput());
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{40}\z/D', $this->currentHead);
        $this->dir = sys_get_temp_dir().'/p112-signer-'.bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($this->dir, 0700));
        $this->zip = $this->dir.'/FOODEX-Update.zip';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->zip, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $this->assertTrue($zip->addFromString('VERSION', "99.0.1\n"));
        $this->assertTrue($zip->addFromString('backend/app/Release.php', '<?php // release'));
        $this->assertTrue($zip->close());
        $this->assertNotFalse(file_put_contents($this->dir.'/notes.txt', 'P112 signed proof'));
        $pair = sodium_crypto_sign_keypair();
        $this->secret = base64_encode(sodium_crypto_sign_secretkey($pair));
        $this->public = base64_encode(sodium_crypto_sign_publickey($pair));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $path) {
            @unlink($path);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function test_signing_refuses_legacy_unverified_vendor_lock_and_tampered_provenance(): void
    {
        // v1.0.125 has no tracked composer.lock: a staged ZIP is not a
        // certified dependency-compatible production update.
        foreach ([
            ['composer_production_lock_verified' => false],
            ['composer_production_lock_verified' => null],
            ['requires_full_redeploy' => true],
            ['available' => false],
            ['sha256' => str_repeat('0', 64)],
            ['target_version' => '99.0.2'],
            ['release_notes' => 'modified'],
            ['source_commit' => str_repeat('c', 40)],
            ['source_base' => 'unknown'],
            ['source_base' => str_repeat('0', 40)],
            ['contains_migrations' => true],
        ] as $change) {
            $this->writeSource($change);
            $result = $this->sign();
            $this->assertSame(1, $result->getExitCode(), json_encode($change));
            $this->assertFileDoesNotExist($this->dir.'/signed.json');
        }
        $this->writeSource();
        $this->assertSame(1, $this->sign(['FOODEX_UPDATE_EXPECTED_SOURCE_SHA' => str_repeat('c', 40)])->getExitCode());
        unlink($this->dir.'/FOODEX-Update.json');
        $this->assertSame(1, $this->sign()->getExitCode());
        $this->assertFileDoesNotExist($this->dir.'/signed.json');
    }

    public function test_proven_same_source_and_vendor_lock_can_issue_verified_ed25519_envelope(): void
    {
        $this->writeSource();
        $result = $this->sign();
        $this->assertSame(0, $result->getExitCode(), $result->getErrorOutput());
        $envelope = SignedUpdateEnvelope::parse((string) file_get_contents($this->dir.'/signed.json'));
        $envelope->verify(new TrustedUpdateSignatureVerifier, ['p112-ci' => $this->public]);
        $this->assertSame(hash_file('sha256', $this->zip), $envelope->manifest->sha256);
        $this->assertSame('99.0.1', $envelope->manifest->targetVersion);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function writeSource(array $changes = []): void
    {
        $manifest = array_merge([
            'available' => true,
            'requires_full_redeploy' => false,
            'composer_production_lock_verified' => true,
            'package' => 'FOODEX-Update.zip',
            'target_version' => '99.0.1',
            'minimum_current_version' => '99.0.0',
            'sha256' => hash_file('sha256', $this->zip),
            'contains_migrations' => false,
            'release_notes' => 'P112 signed proof',
            'source_commit' => $this->currentHead,
            'source_base' => $this->currentHead,
        ], $changes);
        $this->assertNotFalse(file_put_contents(
            $this->dir.'/FOODEX-Update.json',
            json_encode($manifest, JSON_THROW_ON_ERROR),
        ));
    }

    /**
     * @param  array<string, string>  $overrides
     */
    private function sign(array $overrides = []): Process
    {
        $process = new Process([
            PHP_BINARY,
            dirname(__DIR__, 3).'/scripts/v2_sign_update_manifest.php',
            '--package='.$this->zip,
            '--target-version=99.0.1',
            '--minimum-current-version=99.0.0',
            '--release-notes-file='.$this->dir.'/notes.txt',
            '--contains-migrations=0',
            '--output='.$this->dir.'/signed.json',
        ], null, array_merge([
            'FOODEX_UPDATE_SIGNING_KEY_ID' => 'p112-ci',
            'FOODEX_UPDATE_SIGNING_SECRET_KEY_B64' => $this->secret,
            'FOODEX_UPDATE_EXPECTED_SOURCE_SHA' => $this->currentHead,
        ], $overrides));
        $process->run();

        return $process;
    }
}
