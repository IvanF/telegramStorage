<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use TelegramStorage\Exception\StorageException;
use TelegramStorage\Metadata\JsonFileStore;
use TelegramStorage\TelegramStorage;

$token = getenv('TELEGRAM_STORAGE_TOKEN');
$channel = getenv('TELEGRAM_STORAGE_CHANNEL');

if ($token === false || $token === '' || $channel === false || $channel === '') {
    fwrite(STDERR, "usage: TELEGRAM_STORAGE_TOKEN=<bot token> TELEGRAM_STORAGE_CHANNEL=<chat id> php engine.php\n");
    exit(1);
}

try {
    $client = new TelegramStorage($token, $channel, new JsonFileStore(sys_get_temp_dir() . '/ts-demo'));
    fwrite(STDERR, "TelegramStorage client constructed (token validated at construct, no network yet).\n");
} catch (StorageException $e) {
    fwrite(STDERR, "construction failed: " . $e->getMessage() . "\n");
    exit(1);
}
