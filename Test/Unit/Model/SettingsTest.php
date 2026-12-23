<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Test\Unit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use PHPUnit\Framework\TestCase;
use Pushimo\Notifications\Model\Alerts;
use Pushimo\Notifications\Model\Settings;
use Pushimo\Notifications\Model\Storage;

/**
 * @covers \Pushimo\Notifications\Model\Settings
 */
class SettingsTest extends TestCase
{
    /**
     * Settings on top of these stored values.
     *
     * @param array<string, array<string, mixed>> $stored
     * @return Settings
     */
    private function settings(array $stored = []): Settings
    {
        $storage = $this->createMock(Storage::class);
        $storage->method('getArray')->willReturnCallback(static fn (string $name): array => $stored[$name] ?? []);

        return new Settings(
            $storage,
            $this->createMock(ScopeConfigInterface::class),
            $this->createMock(TimezoneInterface::class)
        );
    }

    public function testDefaults(): void
    {
        $settings = $this->settings();

        self::assertTrue($settings->isOn(Alerts::ORDER_NEW, 0));
        self::assertFalse($settings->isOn(Alerts::CUSTOMER_NEWSLETTER, 0));
        self::assertFalse($settings->isOn('unknown', 0));
        self::assertFalse($settings->get('customer_details', 0));
        self::assertSame(5, $settings->get('low_stock', 0));
        self::assertNotContains('pending', $settings->get('statuses', 0));
    }

    public function testStoredChoiceWinsOverDefault(): void
    {
        $settings = $this->settings([Settings::EVENTS => [Alerts::ORDER_NEW => false]]);

        self::assertFalse($settings->isOn(Alerts::ORDER_NEW, 0));
        self::assertTrue($settings->isOn(Alerts::ORDER_REFUND, 0));
    }

    public function testBadValuesAreMadeSafe(): void
    {
        $clean = Settings::clean([
            'source' => "<b>My</b>\nshop",
            'min_total' => '-4',
            'statuses' => ['processing', 'processing', 'x y', ['nested'], '<script>'],
            'low_stock' => '1e99',
            'customer_details' => '1',
            'devices' => ['dev_01KD7H9ZZZZZZZZZZZZZZZZZZZ', 'phone'],
            'quiet' => '',
            'quiet_from' => '99',
            'quiet_to' => 'abc',
            'summary_hour' => ['8'],
        ]);

        self::assertSame('My shop', $clean['source']);
        self::assertSame(0.0, $clean['min_total']);
        self::assertSame(['processing'], $clean['statuses']);
        self::assertSame(100000, $clean['low_stock']);
        self::assertTrue($clean['customer_details']);
        self::assertSame(['dev_01KD7H9ZZZZZZZZZZZZZZZZZZZ'], $clean['devices']);
        self::assertFalse($clean['quiet']);
        self::assertSame([23, 0, 0], [$clean['quiet_from'], $clean['quiet_to'], $clean['summary_hour']]);
    }

    /**
     * @dataProvider quietHours
     */
    public function testQuietHours(int $from, int $to, string $now, ?string $end): void
    {
        $zone = new \DateTimeZone('Europe/Paris');
        $until = Settings::endOfQuiet($from, $to, new \DateTimeImmutable($now, $zone));

        self::assertSame($end === null ? null : (new \DateTimeImmutable($end, $zone))->getTimestamp(), $until);
    }

    /**
     * @return array<string, array{int, int, string, string|null}>
     */
    public static function quietHours(): array
    {
        return [
            'evening' => [22, 7, '2026-05-10 23:15', '2026-05-11 07:00'],
            'early morning' => [22, 7, '2026-05-11 06:59', '2026-05-11 07:00'],
            'over' => [22, 7, '2026-05-11 07:00', null],
            'same day' => [12, 14, '2026-05-11 12:00', '2026-05-11 14:00'],
            'before' => [12, 14, '2026-05-11 11:59', null],
            'same hour means never' => [8, 8, '2026-05-11 08:30', null],
            'clocks go forward' => [22, 7, '2026-03-28 23:00', '2026-03-29 07:00'],
        ];
    }

    public function testHighPriorityIgnoresQuietHours(): void
    {
        $settings = $this->settings([Settings::OPTIONS => ['quiet' => true, 'quiet_from' => 0, 'quiet_to' => 23]]);

        self::assertNull($settings->getQuietUntil('high', 0));
    }
}
