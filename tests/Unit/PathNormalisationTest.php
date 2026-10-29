<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TelegramStorage\Exception\StorageException;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\TelegramStorage;
use TelegramStorage\Tests\Fakes\FakeByteFetcher;
use TelegramStorage\Tests\Fakes\FakeTelegramGateway;

/**
 * API-03: the rejection matrix for put()'s body argument.
 *
 * The message assertions are split by what an exception message can actually carry. A
 * path-shaped input is named verbatim, so a caller learns exactly what was refused. An empty
 * string, a whitespace-only string, or a NUL-bearing value cannot usefully appear in a message —
 * '' is trivially contained in any string and a NUL truncates or garbles anything printed — so
 * those assert a message CLASS instead. Asserting verbatim content for them would be
 * uncheckable and would either fail a correct implementation or be quietly weakened.
 */
final class PathNormalisationTest extends TestCase
{
    private const TOKEN = '123456789:secret';

    private string $directory = '';

    private FakeTelegramGateway $gateway;

    private FakeByteFetcher $byteFetcher;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ts-path-norm-' . bin2hex(random_bytes(6));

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

    /**
     * Inputs an exception message can name verbatim.
     *
     * @return array<string, array{string}>
     */
    public static function pathShapedInputs(): array
    {
        return [
            'tilde' => ['~/img.png'],
            'trailing separator' => ['/var/www/a/b/'],
            'windows separator' => ['C:' . '\\img\\photo.jpg'],
            'http url' => ['http://host/a.png'],
            'https url' => ['https://host/a.png'],
            'ftp url' => ['ftp://host/a.png'],
            'a directory' => [__DIR__],
            'absent absolute path' => ['/definitely/not/here.png'],
            'absent relative path' => [__DIR__ . '/no-such-file.png'],
        ];
    }

    /**
     * preg_quote is required: '~', '\\', '/' and '://' each make a bare /…/ pattern either
     * invalid or wrong.
     */
    #[Test]
    #[DataProvider('pathShapedInputs')]
    public function testRejectsPathShapedInputsNamingThemInTheMessage(string $input): void
    {
        $this->expectException(StorageException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($input, '/') . '/');

        $this->client()->put('k', $input);
    }

    /**
     * An empty or blank body is CONTENT, not a rejected path.
     *
     * A zero-byte file is real content — an empty sitemap, an empty cache file — and rejecting it
     * would make the Core Value ("that exact file back out") fail for zero-byte files. This is
     * also why getOrNull(): ?string cannot be the default: '' is a valid successful result, so a
     * miss has to be distinguishable by throwing.
     *
     * Note this deliberately narrows 02-04's original matrix, which listed '' and '   ' as
     * rejections — a direct contradiction with 02-02's ratified `testEmptyBodyRoundTrips`, which
     * was resolved in favour of content.
     *
     * @return array<string, array{string}>
     */
    public static function emptyBodies(): array
    {
        return [
            'empty' => [''],
            'whitespace' => ['   '],
        ];
    }

    #[Test]
    #[DataProvider('emptyBodies')]
    public function testEmptyBodiesAreAcceptedAsContent(string $body): void
    {
        $this->client()->put('k-empty', $body);

        self::assertSame($body, $this->gateway->capturedSendParams[0]['contents']);
    }

    /**
     * A NUL-bearing body is content too. It cannot reach a filename: the label for a literal body
     * is the constant 'body', so a NUL has nowhere to truncate a path. Asserted rather than
     * assumed, because "undefined behaviour" is the defect this matrix exists to prevent.
     */
    #[Test]
    public function testNulBearingBodyIsContentAndNeverAFileName(): void
    {
        $this->client()->put('k-nul', "a\0b");

        $recorded = $this->gateway->capturedSendParams[0];

        self::assertSame("a\0b", $recorded['contents']);
        self::assertSame('body', $recorded['document'], 'a NUL must never become a filename component');
    }

    /**
     * A '..' path is ACCEPTED when it resolves to a real file. Undefined behaviour would be the
     * defect here: either outcome is defensible, but silently neither is not.
     */
    #[Test]
    public function testTraversalPathIsAcceptedWhenItResolvesToARealFile(): void
    {
        $this->byteFetcher->bytes = 'bytes';

        $resolving = __DIR__ . '/../Fixtures/../Fixtures/payload.txt';

        self::assertFileExists($resolving);

        $this->client()->put('k', $resolving);

        self::assertCount(1, $this->gateway->capturedSendParams);
    }

    /**
     * The single most direct statement of the C-02 class: md5('') is never a key.
     *
     * JsonFileStore has no bulk accessor, so has() is the assertion.
     */
    #[Test]
    public function testMd5OfEmptyStringIsNeverAKey(): void
    {
        $this->byteFetcher->bytes = 'bytes';
        $this->client()->put('k', __DIR__ . '/../Fixtures/payload.txt');

        $store = new JsonFileStore($this->directory);

        self::assertFalse($store->has('d41d8cd98f00b204e9800998ecf8427e'));
        self::assertTrue($store->has('k'));
    }
}
