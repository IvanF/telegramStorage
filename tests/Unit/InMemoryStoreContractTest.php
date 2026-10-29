<?php

declare(strict_types=1);

namespace TelegramStorage\Tests\Unit;

use TelegramStorage\Metadata\MetadataStore;
use TelegramStorage\Tests\Fakes\InMemoryStore;

/**
 * The fake must satisfy the same contract as the real backends.
 *
 * Without this, every test that uses InMemoryStore proves less than it appears to: a fake
 * that quietly disagrees with the interface turns a passing suite into an
 * implementation-specific one.
 */
final class InMemoryStoreContractTest extends MetadataStoreContractTestCase
{
    protected function makeStore(): MetadataStore
    {
        return new InMemoryStore();
    }
}
