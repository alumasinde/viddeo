<?php

declare(strict_types=1);

namespace App\Services\Ai;

/** A provider call failed; the service falls back to the next provider. Messages never contain credentials. */
final class AiProviderException extends \RuntimeException
{
}
