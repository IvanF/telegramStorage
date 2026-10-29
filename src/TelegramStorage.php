<?php

declare(strict_types=1);

namespace TelegramStorage;

use TelegramStorage\Metadata\MetadataStore;

/**
 * A Telegram channel used as a blob store, with a metadata pointer index.
 *
 * Phase 2 builds this incrementally: this task establishes the constructor and the
 * durability delegate. put()/get() arrive in 02-02 and the gateway seam in 02-03 — they are
 * absent here rather than stubbed, because a stub returning '' is the A-04 defect wearing a
 * hat.
 *
 * DUR-03: the store is injected and held in one readonly property. The client never
 * constructs a store and never re-resolves it per call, which is what makes "one connection
 * per client" an assertable property rather than an intention. Backend choice is
 * BackendSelector's job, not this class's.
 */
final class TelegramStorage
{
    private readonly MetadataStore $store;

    public function __construct(
        private readonly string $token,
        private readonly string $channel,
        MetadataStore $store,
        private readonly bool $allowTokenExposure = false,
    ) {
        $this->store = $store;
    }

    /**
     * The durability class of the injected store.
     *
     * A delegate, not a recomputation: calling it twice cannot open a second connection.
     */
    public function durability(): Durability
    {
        return $this->store->durability();
    }
}
