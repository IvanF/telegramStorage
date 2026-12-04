<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

// Phase 3 replaced the vendored Telegram SDK (vendor/api/) with a maintained Guzzle client.
// There is no second autoloader tree to load; the root autoloader is sufficient.

// Phase 1 runs WITHOUT ext-memcached (verified absent on the reference host). If it is
// present, say so: the suite is meant to prove the store is fully faked, and a real
// extension loading would mean the harness is not in control of the code path.
if (class_exists('Memcached', false)) {
    fwrite(STDERR, "WARNING: ext-memcached is loaded; Phase 1 tests expect it absent.\n");
}
