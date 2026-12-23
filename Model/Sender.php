<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Model;

use Psr\Log\LoggerInterface;
use Pushimo\Exception\PushimoException;
use Pushimo\Exception\ValidationException;

/**
 * Sends waiting notifications with the Pushimo PHP SDK and decides what to do with errors.
 */
class Sender
{
    /** Seconds to wait after each failed attempt: 1 min, 5 min, 30 min, 2 h, 6 h. */
    private const BACKOFF = [60, 300, 1800, 7200, 21600];

    /** An alert older than this is not useful any more. */
    private const MAX_AGE = 86400;

    /** Pushimo is busy or cannot be reached: the rest of the queue waits until this time. */
    private int $holdUntil = 0;

    /**
     * @param Queue $queue
     * @param Connection $connection
     * @param Stock $stock
     * @param Text $text
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Queue $queue,
        private readonly Connection $connection,
        private readonly Stock $stock,
        private readonly Text $text,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Send what is due.
     *
     * @param int $seconds Stop after this time, the rest is sent by the next run
     * @return void
     */
    public function run(int $seconds): void
    {
        $this->holdUntil = 0;
        $stopAt = microtime(true) + $seconds;
        do {
            $rows = $this->queue->claim(10);
            foreach ($rows as $row) {
                if ($this->holdUntil > 0 || microtime(true) >= $stopAt) {
                    $this->queue->retry(
                        (int) $row['notification_id'],
                        (int) $row['attempts'],
                        max(time(), $this->holdUntil),
                        (string) $row['error']
                    );
                    continue;
                }
                $row['event'] === Queue::STOCK_CHECK ? $this->checkStock($row) : $this->send($row);
            }
        } while ($rows && $this->holdUntil === 0 && microtime(true) < $stopAt);
    }

    /**
     * Look at the stock of the products in an order. New alerts are sent in the same run.
     *
     * @param array<string, mixed> $row
     * @return void
     */
    private function checkStock(array $row): void
    {
        try {
            $this->stock->check((int) $row['website_id'], (array) json_decode((string) $row['payload'], true));
        } catch (\Throwable $e) {
            $this->logger->error('Pushimo stock check: ' . $e->getMessage(), ['exception' => $e]);
        }
        $this->queue->delete((int) $row['notification_id']);
    }

    /**
     * Send one notification.
     *
     * @param array<string, mixed> $row
     * @return void
     */
    private function send(array $row): void
    {
        $id = (int) $row['notification_id'];
        $websiteId = (int) $row['website_id'];
        $payload = json_decode((string) $row['payload'], true);
        if (!is_array($payload) || !$this->connection->isConnected($websiteId)) {
            $this->queue->finish($id, Queue::FAILED, 'not_connected');
            return;
        }
        if (time() - (int) $row['created_at'] > self::MAX_AGE) {
            $this->queue->finish($id, Queue::FAILED, (string) $row['error'] ?: 'too_old');
            return;
        }
        $key = $this->connection->getKey($websiteId);
        if ($key === null) {
            // The key cannot be read: keep the alert until the owner has connected again.
            $this->queue->retry($id, (int) $row['attempts'], time() + 3600, 'unreadable');
            return;
        }
        if ($this->connection->getPause($websiteId) === 'quota') {
            $this->queue->finish($id, Queue::BLOCKED, 'quota_exceeded');
            return;
        }
        if ((int) $row['merged'] > 1) {
            $payload['message'] = $this->text->t($websiteId, 'Latest: %1', $payload['title']);
            $payload['title'] = $this->text->t($websiteId, '%1 more alerts of the same kind', (int) $row['merged']);
        }

        try {
            $sent = $this->connection->getClient($key)->send($payload);
        } catch (PushimoException $e) {
            $this->handleError($row, $key, $e);
            return;
        }
        $this->queue->sent($id, (string) ((int) $row['merged'] > 1 ? $payload['title'] : $row['title']), $sent->devices);
        $this->connection->noteSuccess($key, $sent->quota?->limit, $sent->quota?->remaining);
    }

    /**
     * Try again later, or give up.
     *
     * @param array<string, mixed> $row
     * @param string $key
     * @param PushimoException $e
     * @return void
     */
    private function handleError(array $row, string $key, PushimoException $e): void
    {
        $id = (int) $row['notification_id'];
        $attempts = (int) $row['attempts'];
        $reason = $this->connection->noteError($key, $e);
        if ($reason === 'quota') {
            $this->queue->finish($id, Queue::BLOCKED, $e->errorCode);
            return;
        }
        if ($reason !== null) {
            // The key does not work: keep the alert until the owner has connected again.
            $this->queue->retry($id, $attempts, time() + 3600, $e->errorCode);
            return;
        }
        if ($e->httpStatus === 429) {
            // Not a problem of this notification: wait as long as asked, without using up its attempts.
            $this->holdUntil = time() + max(5, min(3600, $e->retryAfter ?? 60));
            $this->queue->retry($id, $attempts, $this->holdUntil, $e->errorCode);
            return;
        }
        $temporary = $e->httpStatus === null
            ? !$e instanceof ValidationException
            : $e->httpStatus === 409 || $e->httpStatus >= 500;
        if (!$temporary || !isset(self::BACKOFF[$attempts])) {
            $this->queue->finish($id, Queue::FAILED, $e->errorCode);
            return;
        }
        if ($e->httpStatus === null) {
            $this->holdUntil = time() + 60;
        }
        $wait = max(self::BACKOFF[$attempts], min(3600, (int) $e->retryAfter));
        $this->queue->retry($id, $attempts + 1, time() + $wait, $e->errorCode);
    }
}
