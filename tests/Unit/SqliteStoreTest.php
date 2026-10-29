<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use TelegramStorage\Metadata\MetadataStore;
use TelegramStorage\Metadata\SqliteStore;

/**
 * The durable default's contract.
 *
 * The inherited suite is gated on the extension, which the reference host does not have —
 * so the first green CI run on a pdo_sqlite host executes the whole contract unchanged.
 *
 * The gate is applied per-method rather than on the class, because DUR-02's proof must run
 * HERE: a class-level attribute would skip it along with everything else, and a proof that
 * is always skipped proves nothing.
 *
 * Use the attribute, not TestCase::requiresExtension() — that method does not exist in
 * PHPUnit 10 and raises "Call to undefined method".
 */
final class SqliteStoreTest extends MetadataStoreContractTestCase
{
    private string $path = '';

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/ts-sqlite-' . bin2hex(random_bytes(6)) . '.sqlite';
    }

    protected function tearDown(): void
    {
        foreach ([$this->path, $this->path . '-journal'] as $file) {
            if ($file !== '' && is_file($file)) {
                @unlink($file);
            }
        }
    }

    protected function makeStore(): MetadataStore
    {
        return new SqliteStore($this->path);
    }

    /**
     * DUR-02's proof on a host with no pdo_sqlite: structural, no instantiation, always runs.
     */
    #[Test]
    public function testImplementsMetadataStoreWithoutTheExtension(): void
    {
        self::assertContains(MetadataStore::class, class_implements(SqliteStore::class));
    }

    #[Test]
    #[RequiresPhpExtension('pdo_sqlite')]
    public function testRoundTripsARecord(): void
    {
        parent::testRoundTripsARecord();
    }

    #[Test]
    #[RequiresPhpExtension('pdo_sqlite')]
    public function testOverwritingAKeyReturnsTheNewerRecord(): void
    {
        parent::testOverwritingAKeyReturnsTheNewerRecord();
    }

    #[Test]
    #[RequiresPhpExtension('pdo_sqlite')]
    public function testGetOnAbsentKeyThrowsNotFound(): void
    {
        parent::testGetOnAbsentKeyThrowsNotFound();
    }

    #[Test]
    #[RequiresPhpExtension('pdo_sqlite')]
    public function testHasReflectsWrites(): void
    {
        parent::testHasReflectsWrites();
    }

    #[Test]
    #[RequiresPhpExtension('pdo_sqlite')]
    public function testDurabilityReturnsADurabilityCase(): void
    {
        parent::testDurabilityReturnsADurabilityCase();
    }

    #[Test]
    #[RequiresPhpExtension('pdo_sqlite')]
    public function testPutRejectsTheReservedOrphanPrefix(): void
    {
        parent::testPutRejectsTheReservedOrphanPrefix();
    }
}
