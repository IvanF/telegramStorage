<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\Metadata\Record;
use TelegramStorage\TelegramStorage;
use TelegramStorage\Tests\Fakes\InMemoryStore;

/**
 * DUR-01, proven across a real process boundary.
 *
 * An in-process second instance only proves that a file was written; it cannot prove the
 * pointer survives the process that wrote it. This test reads the record back with a
 * separate `php -r` child, which is the only form of the proof that survives PHP's own
 * memory going away.
 */
final class StoreTracerTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ts-store-tracer-' . bin2hex(random_bytes(6));

        if (!mkdir($this->directory, 0o777, true) && !is_dir($this->directory)) {
            self::fail('could not create the temporary store directory');
        }
    }

    protected function tearDown(): void
    {
        if ($this->directory === '' || !is_dir($this->directory)) {
            return;
        }

        foreach (glob($this->directory . '/*') ?: [] as $file) {
            @unlink($file);
        }

        foreach (glob($this->directory . '/.*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        @rmdir($this->directory);
    }

    #[Test]
    public function testRecordSurvivesAProcessBoundary(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is not available, so no process boundary can be crossed');
        }

        $record = Record::fromUpload('FILE_ID_CHILD', 4096, 1700000000, '@my_activity');

        $store = new JsonFileStore($this->directory);
        $store->put('k1', $record);

        $script = 'require "vendor/autoload.php";'
            . ' $s = new TelegramStorage\Metadata\JsonFileStore($argv[1]);'
            . ' echo json_encode($s->get("k1")->toArray());';

        $child = $this->runChildProcess([PHP_BINARY, '-r', $script, $this->directory]);

        self::assertSame(0, $child['exit'], 'the child process failed: ' . $child['stderr']);

        $decoded = json_decode($child['stdout'], true);

        self::assertIsArray($decoded, 'the child process did not emit a JSON object: ' . $child['stdout']);
        self::assertSame($record->toArray(), $decoded, 'a second process must read back the same record');
    }

    /**
     * DUR-03: the store is resolved once, at construct, and never re-resolved per call.
     *
     * The counter is the fake's own — the client cannot influence it except by calling the
     * store more than once, which is exactly what this asserts does not happen.
     */
    #[Test]
    public function testClientHoldsOneStoreForItsLifetime(): void
    {
        $store = new InMemoryStore();
        $client = new TelegramStorage('123456789:secret', '@my_activity', $store);

        $client->durability();
        $client->durability();
        $store->has('a');
        $store->has('b');
        $store->has('c');

        self::assertSame(1, $store->connects, 'one client must open exactly one store connection');
    }

    /**
     * @param list<string> $command
     *
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runChildProcess(array $command): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptors, $pipes, (string) getcwd());

        if (!is_resource($process)) {
            self::fail('could not start the child process');
        }

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exit = proc_close($process);

        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
