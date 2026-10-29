<?php

declare(strict_types=1);

namespace TelegramStorage\Exception;

/**
 * getUrl() was called on a client that did not acknowledge token exposure.
 *
 * D-06: the credentialed-URL path is reachable only with an explicit constructor
 * acknowledgement, so an accidental use is distinguishable from a deliberate one.
 */
final class TokenExposureNotAcknowledgedException extends StorageException
{
}
