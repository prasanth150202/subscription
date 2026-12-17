<?php

declare(strict_types=1);

namespace App\Services;

/** A basket can't be subscribed (sold out, price changed, ...). The message is safe to show customers. */
final class BasketError extends \RuntimeException
{
    /** @param array<string, mixed> $extra extra fields for the JSON error response */
    public function __construct(string $message, public readonly int $status = 400, public readonly array $extra = [])
    {
        parent::__construct($message);
    }
}
