<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Model;

/**
 * The shop could not be connected. The reason is an error code, see ViewModel\Dashboard::getErrorText().
 */
class ConnectionError extends \RuntimeException
{
    /**
     * @param string $reason
     * @param \Throwable|null $previous
     */
    public function __construct(public readonly string $reason, ?\Throwable $previous = null)
    {
        parent::__construct('Pushimo connection: ' . $reason, 0, $previous);
    }
}
