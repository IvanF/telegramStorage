<?php

declare(strict_types=1);

namespace TelegramStorage\Telegram;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\MultipartStream;
use Psr\Http\Message\ResponseInterface;
use TelegramStorage\Exception\InvalidResponseException;
use TelegramStorage\Exception\NotFoundException;
use TelegramStorage\Exception\StorageException;

/**
 * TelegramGateway backed by a maintained Guzzle 7.x client (PSR-7 / PSR-18).
 *
 * This replaces SdkTelegramGateway and the vendored irazasyed/telegram-bot-sdk.
 * No Telegram\Bot\* types cross this seam; only Guzzle/PSR types and library DTOs.
 * That is what makes Phase 3's SDK swap safe — the contract survives, the implementation
 * does not (D-13).
 *
 * Every public method catches \Throwable and rethrows a library type with a hand-written
 * message. The original is chained as $previous for diagnosis; neither the SDK class name
 * nor the token reaches a caller-visible message.
 */
final class GuzzleTelegramGateway implements TelegramGateway
{
    private const API_BASE = 'https://api.telegram.org/bot';

    public function __construct(
        private readonly string $token,
        private ?Client $httpClient = null,
    ) {
    }

    /**
     * @throws InvalidResponseException when the response is missing a field the library requires
     * @throws StorageException         on any transport or provider failure
     */
    public function upload(string $channel, string $contents, string $label): UploadedFile
    {
        try {
            $multipart = new MultipartStream([
                [
                    'name' => 'chat_id',
                    'contents' => $channel,
                ],
                [
                    'name' => 'document',
                    'contents' => $contents,
                    'filename' => $label,
                ],
            ]);

            $response = $this->http()->post(self::API_BASE . $this->token . '/sendDocument', [
                'body' => $multipart,
            ]);

            $data = $this->decodeJson($response);

            if (!isset($data['result']['document']['file_id'])) {
                // A-04: report '' here. Turning it into an exception is the client's policy,
                // deliberately not duplicated at the gateway seam.
                return new UploadedFile('', strlen($contents));
            }

            $fileId = (string) $data['result']['document']['file_id'];
            $byteSize = isset($data['result']['document']['file_size'])
                ? (int) $data['result']['document']['file_size']
                : strlen($contents);

            return new UploadedFile($fileId, $byteSize);
        } catch (InvalidResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new StorageException('the upload failed', 0, $e);
        }
    }

    /**
     * @throws NotFoundException when the provider reports the file is gone
     * @throws StorageException  on any transport or provider failure
     */
    public function locate(string $fileId): LocatedFile
    {
        try {
            $response = $this->http()->get(self::API_BASE . $this->token . '/getFile', [
                'query' => ['file_id' => $fileId],
            ]);

            $data = $this->decodeJson($response);

            if (!isset($data['result']['file_path']) || (string) $data['result']['file_path'] === '') {
                // A-03: the provider reports the file is gone. That is an absence, not a
                // malformed response.
                throw new NotFoundException('the provider reports no file path for this file');
            }

            $byteSize = isset($data['result']['file_size'])
                ? (int) $data['result']['file_size']
                : 0;

            return new LocatedFile($fileId, (string) $data['result']['file_path'], $byteSize);
        } catch (NotFoundException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new StorageException('could not locate the file', 0, $e);
        }
    }

    public function download(string $filePath): string
    {
        throw new StorageException('the gateway does not fetch bytes; use HttpByteFetcher');
    }

    private function http(): Client
    {
        if ($this->httpClient === null) {
            $this->httpClient = new Client(['timeout' => 30.0]);
        }

        return $this->httpClient;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidResponseException when the body is not valid JSON or the provider rejects
     */
    private function decodeJson(ResponseInterface $response): array
    {
        $body = $response->getBody()->getContents();

        $data = json_decode($body, true);

        if ($data === null || !is_array($data)) {
            throw new InvalidResponseException('the provider response was not valid JSON');
        }

        if (!isset($data['ok']) || $data['ok'] !== true) {
            $description = isset($data['description']) ? (string) $data['description'] : 'unknown error';
            throw new InvalidResponseException(
                sprintf('the provider rejected the request: %s', $description),
            );
        }

        return $data;
    }
}
