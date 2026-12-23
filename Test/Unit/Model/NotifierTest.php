<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Test\Unit\Model;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Pushimo\Notifications\Model\Alerts;
use Pushimo\Notifications\Model\Connection;
use Pushimo\Notifications\Model\Deferred;
use Pushimo\Notifications\Model\Message;
use Pushimo\Notifications\Model\Notifier;
use Pushimo\Notifications\Model\Queue;
use Pushimo\Notifications\Model\Settings;

/**
 * @covers \Pushimo\Notifications\Model\Notifier
 */
class NotifierTest extends TestCase
{
    private Settings&MockObject $settings;
    private Connection&MockObject $connection;
    private Queue&MockObject $queue;
    private Deferred&MockObject $deferred;

    protected function setUp(): void
    {
        $this->settings = $this->createMock(Settings::class);
        $this->connection = $this->createMock(Connection::class);
        $this->queue = $this->createMock(Queue::class);
        $this->deferred = $this->createMock(Deferred::class);
        $this->connection->method('isConnected')->willReturn(true);
        $this->connection->method('getUuid')->willReturn('shop');
        $this->settings->method('isOn')->willReturn(true);
        $this->settings->method('getSource')->willReturn('Olive & Oak');
        $this->settings->method('get')->willReturn([]);
    }

    private function push(string $event, string $unique = '1'): void
    {
        (new Notifier($this->settings, $this->connection, $this->queue, $this->deferred))
            ->push(new Message($event, 1, 'Title', '', $unique, '#42'));
    }

    public function testQueuesAndSendsAfterThePage(): void
    {
        $this->queue->method('countRecent')->willReturn(['minute' => 0, 'hour' => 0]);
        $this->queue->expects(self::once())->method('add')->with(self::callback(static function (array $row): bool {
            self::assertSame('Title · #42', $row['title']);
            self::assertSame('Title', $row['payload']['title']);
            self::assertSame($row['unique_key'], $row['payload']['dedupe_key']);
            self::assertArrayNotHasKey('message', $row['payload']);
            self::assertArrayNotHasKey('devices', $row['payload']);

            return true;
        }))->willReturn(true);
        $this->deferred->expects(self::once())->method('schedule');

        $this->push(Alerts::ORDER_NEW);
    }

    public function testDuplicateIsNotSent(): void
    {
        $this->queue->method('add')->willReturn(false);
        $this->deferred->expects(self::never())->method('schedule');

        $this->push(Alerts::ORDER_NEW);
    }

    public function testManyAtOnceBecomeOneSummary(): void
    {
        $this->queue->method('countRecent')->willReturn(['minute' => 5, 'hour' => 5]);
        $this->queue->expects(self::never())->method('add');
        $this->queue->expects(self::once())->method('merge')->with(
            self::callback(static fn (array $row): bool => $row['next_attempt'] > time())
        );

        $this->push(Alerts::ORDER_STATUS);
    }

    public function testOrdersAreNeverGrouped(): void
    {
        $this->queue->method('countRecent')->willReturn(['minute' => 500, 'hour' => 500]);
        $this->queue->expects(self::once())->method('add')->willReturn(true);
        $this->queue->expects(self::never())->method('merge');

        $this->push(Alerts::ORDER_NEW);
    }

    public function testWaitsDuringQuietHours(): void
    {
        $until = time() + 3600;
        $this->settings->method('getQuietUntil')->willReturn($until);
        $this->queue->method('countRecent')->willReturn(['minute' => 0, 'hour' => 0]);
        $this->queue->expects(self::once())->method('add')->with(
            self::callback(static fn (array $row): bool => $row['next_attempt'] === $until)
        )->willReturn(true);
        $this->deferred->expects(self::never())->method('schedule');

        $this->push(Alerts::CUSTOMER_NEW);
    }

    public function testMonthlyLimitOnlyLeavesATrace(): void
    {
        $this->connection->method('getPause')->willReturn('quota');
        $this->queue->expects(self::once())->method('add')->with(
            self::callback(static fn (array $row): bool => $row['status'] === Queue::BLOCKED && !isset($row['payload']))
        );
        $this->deferred->expects(self::never())->method('schedule');

        $this->push(Alerts::ORDER_NEW);
    }
}
