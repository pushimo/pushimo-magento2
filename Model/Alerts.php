<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Model;

/**
 * Every alert the module can send. Labels are in ViewModel\Dashboard.
 */
class Alerts
{
    public const ORDER_NEW = 'order.new';
    public const ORDER_FAILED = 'order.failed';
    public const ORDER_STATUS = 'order.status';
    public const ORDER_REFUND = 'order.refund';
    public const CUSTOMER_NEW = 'customer.new';
    public const CUSTOMER_MESSAGE = 'customer.message';
    public const CUSTOMER_REVIEW = 'customer.review';
    public const CUSTOMER_NEWSLETTER = 'customer.newsletter';
    public const STOCK_OUT = 'stock.out';
    public const STOCK_LOW = 'stock.low';
    public const REPORT_DAILY = 'report.daily';

    /**
     * Alerts with "group" can happen many times at once (imports, mass actions).
     * After a few in one minute, the rest is sent as one summary.
     */
    public const ALL = [
        self::ORDER_NEW =>
            ['section' => 'orders', 'icon' => 'bag', 'default' => true, 'priority' => 'high', 'group' => false],
        self::ORDER_FAILED =>
            ['section' => 'orders', 'icon' => 'card', 'default' => true, 'priority' => 'high', 'group' => true],
        self::ORDER_STATUS =>
            ['section' => 'orders', 'icon' => 'refresh', 'default' => true, 'priority' => 'normal', 'group' => true],
        self::ORDER_REFUND =>
            ['section' => 'orders', 'icon' => 'undo', 'default' => true, 'priority' => 'normal', 'group' => true],
        self::CUSTOMER_NEW =>
            ['section' => 'customers', 'icon' => 'user', 'default' => true, 'priority' => 'normal', 'group' => true],
        self::CUSTOMER_MESSAGE =>
            ['section' => 'customers', 'icon' => 'message', 'default' => true, 'priority' => 'normal', 'group' => true],
        self::CUSTOMER_REVIEW =>
            ['section' => 'customers', 'icon' => 'star', 'default' => true, 'priority' => 'normal', 'group' => true],
        self::CUSTOMER_NEWSLETTER =>
            ['section' => 'customers', 'icon' => 'mail', 'default' => false, 'priority' => 'low', 'group' => true],
        self::STOCK_OUT =>
            ['section' => 'stock', 'icon' => 'alert', 'default' => true, 'priority' => 'high', 'group' => true],
        self::STOCK_LOW =>
            ['section' => 'stock', 'icon' => 'chart-down', 'default' => true, 'priority' => 'normal', 'group' => true],
        self::REPORT_DAILY =>
            ['section' => 'reports', 'icon' => 'calendar', 'default' => false, 'priority' => 'normal', 'group' => false],
    ];
}
