<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Model;

use Psr\Log\LoggerInterface;

/**
 * Sends the queue right after the page was delivered to the visitor.
 *
 * PHP-FPM and LiteSpeed can close the connection first and keep working. On any other
 * server, and in the command line, Magento's cron sends the queue within a minute.
 */
class Deferred
{
    private bool $scheduled = false;

    /**
     * @param Sender $sender
     * @param LoggerInterface $logger
     */
    public function __construct(private readonly Sender $sender, private readonly LoggerInterface $logger)
    {
    }

    /**
     * Send the queue at the end of this request.
     *
     * @return void
     */
    public function schedule(): void
    {
        if (!$this->scheduled && $this->getFinishFunction() !== null) {
            $this->scheduled = true;
            register_shutdown_function([$this, 'run']);
        }
    }

    /**
     * Can this server send right after a page?
     *
     * @return bool
     */
    public function isInstant(): bool
    {
        return $this->getFinishFunction() !== null;
    }

    /**
     * Close the connection to the visitor, then send.
     *
     * @return void
     */
    public function run(): void
    {
        try {
            ignore_user_abort(true);
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- the visitor's next page must not wait for the session
            session_write_close();
            $finish = $this->getFinishFunction();
            if ($finish !== null) {
                $finish();
                $this->sender->run(20);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Pushimo: ' . $e->getMessage(), ['exception' => $e]);
        }
    }

    /**
     * Function that closes the connection, when this server has one.
     *
     * @return string|null
     */
    private function getFinishFunction(): ?string
    {
        foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $function) {
            if (function_exists($function)) {
                return $function;
            }
        }

        return null;
    }
}
