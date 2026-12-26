<?php

declare(strict_types=1);

namespace UniRate\Flight;

/**
 * Thrown for every UniRate failure. The HTTP status is the exception code
 * (0 for network errors). Messages never contain the request URL, because
 * the URL carries the API key.
 */
class UniRateException extends \RuntimeException
{
}
