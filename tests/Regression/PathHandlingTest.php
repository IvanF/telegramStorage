<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Regression;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TelegramStorage\Exception\StorageException;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\TelegramStorage;
use TelegramStorage\Tests\Fakes\FakeByteFetcher;
use TelegramStorage\Tests\Fakes\FakeTelegramGateway;

/**
 * C-02, flipped: every path shape v1 silently mangled is now rejected loudly.
 *
 * v1 split only on '/', so '~' was never expanded (and collided with the plain name), a trailing
 * slash collapsed to md5(''), and a Windows separator became one long filename. All three are
 * rejections now — refusing to interpret an ambiguous input is the only option that cannot
 * silently pick the wrong file.
 *
 * All three are "expects an exception", which is why losing the old lastKeyUsed() accessor with
 * the harness costs nothing here.
 */
final class PathHandlingTest extends TestCase
{
    private const TOKEN = '123456789:secret';

    private string $directory = '';

    private FakeTelegramGateway $gateway;

    private FakeByteFetcher $byteFetcher;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ts-path-handling-' . bin2hex(random_bytes(6));

        if (!mkdir($this->directory, 0o777, true) && !is_dir($this->directory)) {
            self::fail('could not create the temporary store directory');
        }

        $this->gateway = new FakeTelegramGateway();
        $this->byteFetcher = new FakeByteFetcher();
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

    private function client(): TelegramStorage
    {
        return new TelegramStorage(
            self::TOKEN,
            '@my_activity',
            new JsonFileStore($this->directory),
            $this->gateway,
            $this->byteFetcher,
        );
    }

    #[Test]
    public function testTildePathIsRejectedNotExpanded(): void
    {
        $this->expectException(StorageException::class);
        $this->expectExceptionMessageMatches('/~/');

        $this->client()->put('k', '~/img.png');
    }

    /**
     * A fact about PHP, not about the library: it documents why the shipped engine.php example
   * could never have worked. Kept because it is still true and still explains the bug class.
     */
    #[Test]
    public function testPhpTildeIsNotAFilePath(): void
    {
        self::assertFalse(is_file('~/img.png'), 'PHP does not expand "~", so "~/img.png" is not a file');
    }

    #[Test]
    public function testTrailingSeparatorIsRejected(): void
    {
        $this->expectException(StorageException::class);

        $this->client()->put('k', '/var/www/a/b/');
    }

    #[Test]
    public function testWindowsSeparatorIsRejected(): void
    {
        // basename() does not split '\\' — re-probed, it returns the whole string — so rejecting
        // is the only option that cannot silently pick the wrong name.
        $this->expectException(StorageException::class);

        $this->client()->put('k', 'C:' . '\\img\\photo.jpg');
    }
}
