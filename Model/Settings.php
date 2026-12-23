<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * The store owner's choices. Values are checked when they are saved and when they are read.
 */
class Settings
{
    public const EVENTS = 'events';
    public const OPTIONS = 'options';

    private const DEFAULTS = [
        'source' => '',
        'min_total' => 0.0,
        'statuses' => ['processing', 'complete', 'canceled', 'fraud'],
        'low_stock' => 5,
        'customer_details' => false,
        'devices' => [],
        'quiet' => false,
        'quiet_from' => 22,
        'quiet_to' => 7,
        'summary_hour' => 8,
    ];

    /**
     * @param Storage $storage
     * @param ScopeConfigInterface $scopeConfig
     * @param TimezoneInterface $timezone
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * Is this alert turned on?
     *
     * @param string $event
     * @param int $websiteId
     * @return bool
     */
    public function isOn(string $event, int $websiteId): bool
    {
        return (bool) ($this->storage->getArray(self::EVENTS, $websiteId)[$event] ?? Alerts::ALL[$event]['default'] ?? false);
    }

    /**
     * Turn an alert on or off.
     *
     * @param string $event
     * @param bool $on
     * @param int $websiteId
     * @return void
     */
    public function setOn(string $event, bool $on, int $websiteId): void
    {
        $this->storage->set(self::EVENTS, [$event => $on] + $this->storage->getArray(self::EVENTS, $websiteId), $websiteId);
    }

    /**
     * All options.
     *
     * @param int $websiteId
     * @return array<string, mixed>
     */
    public function getOptions(int $websiteId): array
    {
        return self::clean($this->storage->getArray(self::OPTIONS, $websiteId) + self::DEFAULTS);
    }

    /**
     * One option.
     *
     * @param string $name
     * @param int $websiteId
     * @return mixed
     */
    public function get(string $name, int $websiteId): mixed
    {
        return $this->getOptions($websiteId)[$name];
    }

    /**
     * Save the options form. A field that is missing from the form is off or empty.
     *
     * @param array<string, mixed> $form
     * @param int $websiteId
     * @return void
     */
    public function save(array $form, int $websiteId): void
    {
        $empty = array_map(static fn (mixed $value): mixed => is_array($value) ? [] : '', self::DEFAULTS);
        $form = array_intersect_key($form, self::DEFAULTS) + $empty;
        $form['min_total'] = str_replace(',', '.', is_scalar($form['min_total']) ? (string) $form['min_total'] : '');
        $this->storage->set(self::OPTIONS, self::clean($form), $websiteId);
    }

    /**
     * Does this website have its own settings?
     *
     * @param int $websiteId
     * @return bool
     */
    public function isCustomized(int $websiteId): bool
    {
        return $websiteId > 0 && ($this->storage->getOwn(self::EVENTS, $websiteId) !== null
            || $this->storage->getOwn(self::OPTIONS, $websiteId) !== null);
    }

    /**
     * Go back to the settings shared by all websites.
     *
     * @param int $websiteId
     * @return void
     */
    public function reset(int $websiteId): void
    {
        $this->storage->delete([self::EVENTS, self::OPTIONS], $websiteId);
    }

    /**
     * Make every value safe to use.
     *
     * @param array<string, mixed> $v
     * @return array<string, mixed>
     */
    public static function clean(array $v): array
    {
        $number = static fn (mixed $n): float => is_numeric($n) ? (float) $n : 0.0;
        $hour = static fn (mixed $h): int => (int) max(0, min(23, $number($h)));
        $list = static fn (mixed $items, string $pattern): array => array_slice(array_values(array_unique(array_filter(
            is_array($items) ? $items : [],
            static fn (mixed $item): bool => is_string($item) && preg_match($pattern, $item) === 1
        ))), 0, 100);

        return [
            'source' => Message::line(is_string($v['source']) ? $v['source'] : '', 100),
            'min_total' => round(max(0.0, min(99999999.0, $number($v['min_total']))), 2),
            'statuses' => $list($v['statuses'], '/^[A-Za-z0-9_-]{1,64}$/'),
            'low_stock' => (int) max(0, min(100000, $number($v['low_stock']))),
            'customer_details' => (bool) $v['customer_details'],
            'devices' => $list($v['devices'], '/^dev_[0-9A-Z]{26}$/'),
            'quiet' => (bool) $v['quiet'],
            'quiet_from' => $hour($v['quiet_from']),
            'quiet_to' => $hour($v['quiet_to']),
            'summary_hour' => $hour($v['summary_hour']),
        ];
    }

    /**
     * Name shown as the sender in the Pushimo app.
     *
     * @param int $websiteId
     * @return string
     */
    public function getSource(int $websiteId): string
    {
        $source = (string) $this->get('source', $websiteId);

        return $source !== '' ? $source : $this->getShopName($websiteId);
    }

    /**
     * Name of the shop: the store name from the configuration, or the domain.
     *
     * @param int $websiteId
     * @return string
     */
    public function getShopName(int $websiteId): string
    {
        $name = Message::line($this->getConfig('general/store_information/name', $websiteId), 100);
        if ($name === '') {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- reads the shop's own address
            $name = (string) parse_url($this->getConfig('web/unsecure/base_url', $websiteId), PHP_URL_HOST);
        }

        return $name !== '' ? $name : 'Magento';
    }

    /**
     * End of the quiet hours when a notification has to wait, or null to send it now.
     *
     * @param string $priority
     * @param int $websiteId
     * @return int|null
     */
    public function getQuietUntil(string $priority, int $websiteId): ?int
    {
        $options = $this->getOptions($websiteId);

        return !$options['quiet'] || $priority === 'high'
            ? null
            : self::endOfQuiet($options['quiet_from'], $options['quiet_to'], $this->getNow($websiteId));
    }

    /**
     * End of the quiet hours that contain this moment, or null.
     *
     * @param int $from
     * @param int $to
     * @param \DateTimeImmutable $now
     * @return int|null
     */
    public static function endOfQuiet(int $from, int $to, \DateTimeImmutable $now): ?int
    {
        $hour = (int) $now->format('G');
        $quiet = $from < $to ? $hour >= $from && $hour < $to : $from !== $to && ($hour >= $from || $hour < $to);
        if (!$quiet) {
            return null;
        }
        $end = $now->setTime($to, 0);

        return ($end <= $now ? $end->modify('+1 day') : $end)->getTimestamp();
    }

    /**
     * Current time in the time zone of the website.
     *
     * @param int $websiteId
     * @return \DateTimeImmutable
     */
    public function getNow(int $websiteId): \DateTimeImmutable
    {
        $zone = $this->getConfig($this->timezone->getDefaultTimezonePath(), $websiteId);

        return new \DateTimeImmutable('now', new \DateTimeZone($zone !== '' ? $zone : 'UTC'));
    }

    /**
     * Magento configuration of the website.
     *
     * @param string $path
     * @param int $websiteId
     * @return string
     */
    public function getConfig(string $path, int $websiteId): string
    {
        return (string) ($websiteId > 0
            ? $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_WEBSITE, $websiteId)
            : $this->scopeConfig->getValue($path));
    }
}
