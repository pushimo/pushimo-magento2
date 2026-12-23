<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Test\Unit\Model;

use PHPUnit\Framework\TestCase;
use Pushimo\Notifications\Model\Alerts;
use Pushimo\Notifications\Model\Stock;

/**
 * @covers \Pushimo\Notifications\Model\Stock
 */
class StockTest extends TestCase
{
    /**
     * @dataProvider levels
     */
    public function testAlertOnlyWhenAnOrderCrossesTheLevel(float $before, float $after, ?string $event): void
    {
        self::assertSame($event, Stock::getEvent($before, $after, 5));
    }

    /**
     * @return array<string, array{float, float, string|null}>
     */
    public static function levels(): array
    {
        return [
            'enough' => [20, 18, null],
            'reaches the level' => [6, 5, Alerts::STOCK_LOW],
            'jumps over the level' => [9, 2, Alerts::STOCK_LOW],
            'was already low' => [4, 3, null],
            'last piece' => [1, 0, Alerts::STOCK_OUT],
            'straight to zero' => [8, 0, Alerts::STOCK_OUT],
            'backorder goes below zero' => [2, -1, Alerts::STOCK_OUT],
            'was already sold out' => [0, -2, null],
        ];
    }
}
