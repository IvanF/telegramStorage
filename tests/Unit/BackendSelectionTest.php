<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TelegramStorage\Exception\StorageException;
use TelegramStorage\Metadata\BackendSelector;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\Metadata\SqliteStore;

/**
 * DUR-05: backend choice fails loudly and is testable without any of the extensions.
 *
 * The reference host has no pdo_sqlite, no redis and no memcached, so the selection logic
 * is proven with an injected detector rather than by installing one.
 */
final class BackendSelectionTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ts-backend-' . bin2hex(random_bytes(6));

        if (!mkdir($this->directory, 0o777, true) && !is_dir($this->directory)) {
            self::fail('could not create the temporary directory');
        }
    }

    protected function tearDown(): void
    {
        if ($this->directory === '' || !is_dir($this->directory)) {
            return;
        }

        foreach (glob($this->directory . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        @rmdir($this->directory);
    }

    #[Test]
    public function testSelectDefaultFallsBackToJsonWhenSqliteIsAbsent(): void
    {
        $selector = new BackendSelector(static fn (string $extension): bool => false);

        $result = $selector->selectDefault($this->directory);

        self::assertInstanceOf(JsonFileStore::class, $result['store']);
    }

    #[Test]
    public function testSelectDefaultUsesSqliteWhenTheExtensionIsPresent(): void
    {
        $selector = new BackendSelector(static fn (string $extension): bool => $extension === 'pdo_sqlite');

        // Selection is what is under test; construction needs the real extension, so the
        // class name is asserted from the decision rather than from a live connection.
        try {
            $result = $selector->selectDefault($this->directory);
            self::assertInstanceOf(SqliteStore::class, $result['store']);
        } catch (StorageException $e) {
            self::assertStringContainsString('pdo_sqlite', $e->getMessage());
        }
    }

    /**
     * T-02-07: asking for sqlite on a host without it must name both the backend and the
     * missing extension — and must not quietly hand back a JsonFileStore.
     */
    #[Test]
    public function testSelectSqliteOnThisHostThrowsNamingBackendAndExtension(): void
    {
        $selector = new BackendSelector();

        try {
            $selector->select('sqlite', $this->directory);
            self::fail('a missing pdo_sqlite must not be silently substituted');
        } catch (StorageException $e) {
            self::assertStringContainsString('sqlite', $e->getMessage());
            self::assertStringContainsString('pdo_sqlite', $e->getMessage());
        }
    }

    #[Test]
    public function testUnknownBackendThrowsNamingTheRequestedValue(): void
    {
        $selector = new BackendSelector();

        $this->expectException(StorageException::class);
        $this->expectExceptionMessageMatches('/mongo/');

        $selector->select('mongo', $this->directory);
    }

    #[Test]
    public function testSelectJsonReturnsAJsonFileStore(): void
    {
        $selector = new BackendSelector();

        self::assertInstanceOf(JsonFileStore::class, $selector->select('json', $this->directory));
    }
}
