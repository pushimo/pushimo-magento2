<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Model;

/**
 * Puts a notification in the queue. It never calls the API, so a customer placing an order never waits for Pushimo.
 */
class Notifier
{
    /** Alerts of one kind sent one by one in a minute. The rest of that minute becomes one summary. */
    private const PER_MINUTE = 5;

    /** Alerts of one kind sent one by one in an hour. After that there is one summary per hour. */
    private const PER_HOUR = 60;

    /**
     * @param Settings $settings
     * @param Connection $connection
     * @param Queue $queue
     * @param Deferred $deferred
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Connection $connection,
        private readonly Queue $queue,
        private readonly Deferred $deferred
    ) {
    }

    /**
     * Does anybody want this alert? Ask before doing any work for it.
     *
     * @param string $event
     * @param int $websiteId
     * @return bool
     */
    public function wants(string $event, int $websiteId): bool
    {
        return $this->connection->isConnected($websiteId) && $this->settings->isOn($event, $websiteId);
    }

    /**
     * Queue a notification.
     *
     * @param Message $message
     * @return void
     */
    public function push(Message $message): void
    {
        if (!$this->wants($message->event, $message->websiteId)) {
            return;
        }
        $websiteId = $message->websiteId;
        $row = [
            'website_id' => $websiteId,
            'event' => $message->event,
            'title' => Message::line(Message::join([$message->title, $message->reference]), 250),
            'unique_key' => $this->getUniqueKey($message->event, $websiteId, $message->unique),
        ];

        // The monthly limit is reached: keep a trace in the history, do not call the API.
        if ($this->connection->getPause($websiteId) === 'quota') {
            $this->queue->add(['status' => Queue::BLOCKED, 'error' => 'quota_exceeded'] + $row);
            return;
        }

        $row['payload'] = $this->getPayload($message);
        $wait = $this->settings->getQuietUntil(Alerts::ALL[$message->event]['priority'], $websiteId);
        $row['next_attempt'] = $wait ?? time();

        if (Alerts::ALL[$message->event]['group']) {
            $recent = $this->queue->countRecent($message->event, $websiteId);
            $window = match (true) {
                $recent['hour'] >= self::PER_HOUR => 3600,
                $recent['minute'] >= self::PER_MINUTE => 60,
                default => 0,
            };
            if ($window > 0) {
                $slot = intdiv(time(), $window);
                $row['unique_key'] = $this->getUniqueKey($message->event, $websiteId, "summary:$window:$slot");
                $row['payload']['dedupe_key'] = $row['unique_key'];
                $row['next_attempt'] = max($row['next_attempt'], ($slot + 1) * $window + 5);
                $this->queue->merge($row);
                return;
            }
        }

        if ($this->queue->add($row) && $wait === null) {
            $this->deferred->schedule();
        }
    }

    /**
     * Ask the background run to look at the stock of products that were just ordered.
     *
     * @param int $websiteId
     * @param int $orderId
     * @param array<int, float> $quantities Ordered quantity per product id
     * @return void
     */
    public function checkStock(int $websiteId, int $orderId, array $quantities): void
    {
        $added = $this->queue->add([
            'website_id' => $websiteId,
            'event' => Queue::STOCK_CHECK,
            'title' => '',
            'payload' => $quantities,
            'unique_key' => $this->getUniqueKey(Queue::STOCK_CHECK, $websiteId, (string) $orderId),
        ]);
        if ($added) {
            $this->deferred->schedule();
        }
    }

    /**
     * What is sent to the API.
     *
     * @param Message $message
     * @return array<string, mixed>
     */
    private function getPayload(Message $message): array
    {
        return array_filter([
            'source' => $this->settings->getSource($message->websiteId),
            'title' => Message::line($message->title, 250),
            'message' => Message::line($message->text, 1000),
            'priority' => Alerts::ALL[$message->event]['priority'],
            'metadata' => ['event' => $message->event, 'platform' => 'magento'],
            'devices' => $this->settings->get('devices', $message->websiteId),
            'dedupe_key' => $this->getUniqueKey($message->event, $message->websiteId, $message->unique),
        ]);
    }

    /**
     * The same event always gets the same key, here and on Pushimo.
     *
     * @param string $event
     * @param int $websiteId
     * @param string $unique
     * @return string
     */
    private function getUniqueKey(string $event, int $websiteId, string $unique): string
    {
        return substr(hash('sha256', implode('|', [$this->connection->getUuid(), $websiteId, $event, $unique])), 0, 40);
    }
}
