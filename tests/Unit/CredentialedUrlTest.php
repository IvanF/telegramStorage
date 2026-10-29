<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TelegramStorage\CredentialedUrl;

/**
 * SND-04, one test per serialisation path so the scope is visible in the test list.
 *
 * Every no-leak assertion is paired with a positive control (reveal() carrying the token), so
 * none of them can pass against a URL that never had a credential in it.
 */
final class CredentialedUrlTest extends TestCase
{
    private const TOKEN = 'SECRET_BOT_TOKEN_abc123';

    private const REDACTED = '[redacted]';

    private function url(): CredentialedUrl
    {
        return new CredentialedUrl('https://api.telegram.org/file/bot' . self::TOKEN . '/documents/file_1');
    }

    /** Positive control for every no-leak assertion below. */
    #[Test]
    public function testRevealIsTheOnlyAccessorThatYieldsTheToken(): void
    {
        self::assertStringContainsString(self::TOKEN, $this->url()->reveal());
    }

    #[Test]
    public function testJsonEncodeYieldsAnEmptyObject(): void
    {
        $url = $this->url();

        self::assertSame('{}', json_encode($url));
        self::assertSame('{"url":{}}', json_encode(['url' => $url]));
    }

    #[Test]
    public function testVarDumpIsRedacted(): void
    {
        ob_start();
        var_dump($this->url());
        $dumped = (string) ob_get_clean();

        self::assertStringContainsString(self::REDACTED, $dumped);
        self::assertStringNotContainsString(self::TOKEN, $dumped);
    }

    #[Test]
    public function testPrintRToScreenIsRedacted(): void
    {
        ob_start();
        print_r($this->url());
        $printed = (string) ob_get_clean();

        self::assertStringContainsString(self::REDACTED, $printed);
        self::assertStringNotContainsString(self::TOKEN, $printed);
    }

    #[Test]
    public function testPrintRAsStringIsRedacted(): void
    {
        $printed = print_r($this->url(), true);

        self::assertStringContainsString(self::REDACTED, $printed);
        self::assertStringNotContainsString(self::TOKEN, $printed);
    }

    /**
     * No __toString(): a missing cast is a fatal Error, which is the safer failure. A
     * __toString() returning [redacted] would produce a plausible-looking string a caller
     * could log believing it was the URL.
     */
    #[Test]
    public function testStringCastRaisesError(): void
    {
        $this->expectException(\Error::class);

        /** @psalm-suppress InvalidCast */
        (string) $this->url();
    }

    #[Test]
    public function testGetObjectVarsIsEmpty(): void
    {
        self::assertSame([], get_object_vars($this->url()));
    }

    #[Test]
    public function testSerializeIsRedacted(): void
    {
        $url = $this->url();
        $serialised = serialize($url);

        self::assertStringNotContainsString(self::TOKEN, $serialised);
        self::assertSame(self::REDACTED, unserialize($serialised)->reveal());
    }

    /**
     * The honest half of SND-04's scope statement.
     *
     * var_export() cannot be intercepted: it walks the object graph directly and PHP 8 emits
     * a real value. This test asserts the token IS present, so no future reader "discovers"
     * the gap and concludes the guarantee was overstated. SND-04 is scoped to the six paths
     * above; this seventh is documented, not closed.
     */
    #[Test]
    public function testVarExportLeaksAndIsDocumentedAsOutOfScope(): void
    {
        $exported = var_export($this->url(), true);

        self::assertStringContainsString(
            self::TOKEN,
            $exported,
            'KNOWN, UNINTERCEPTABLE ESCAPE: var_export() publishes the URL verbatim. SND-04 is '
            . 'scoped to the six serialisation paths asserted in this file plus the two transport '
            . 'paths in GetReturnsBytesTest. This assertion is deliberate honesty, not a defect.',
        );
    }
}
