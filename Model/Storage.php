<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Settings of the module, per website. Website 0 holds the values shared by all websites.
 *
 * They have their own small table instead of core_config_data: flipping a switch must not
 * flush the configuration cache of a busy shop, and a cache must never hide a change.
 */
class Storage
{
    private const TABLE = 'pushimo_setting';

    /** Seconds before a long-running process (queue consumer) reads the table again. */
    private const TTL = 30;

    /** @var array<int, array<string, string>>|null */
    private ?array $values = null;

    private int $loadedAt = 0;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Value for a website, or the one shared by all websites.
     *
     * @param string $name
     * @param int $websiteId
     * @return string|null
     */
    public function get(string $name, int $websiteId = 0): ?string
    {
        return $this->getOwn($name, $websiteId) ?? $this->getOwn($name, 0);
    }

    /**
     * Value saved for exactly this website.
     *
     * @param string $name
     * @param int $websiteId
     * @return string|null
     */
    public function getOwn(string $name, int $websiteId): ?string
    {
        return $this->load()[$websiteId][$name] ?? null;
    }

    /**
     * JSON value for a website, or an empty array.
     *
     * @param string $name
     * @param int $websiteId
     * @return array<string, mixed>
     */
    public function getArray(string $name, int $websiteId = 0): array
    {
        $value = json_decode((string) $this->get($name, $websiteId), true);

        return is_array($value) ? $value : [];
    }

    /**
     * Websites that have their own value.
     *
     * @param string $name
     * @return array<int, string>
     */
    public function getAll(string $name): array
    {
        return array_filter(
            array_map(static fn (array $values): ?string => $values[$name] ?? null, $this->load()),
            static fn (?string $value): bool => $value !== null
        );
    }

    /**
     * Save a value.
     *
     * @param string $name
     * @param string|array<string, mixed> $value
     * @param int $websiteId
     * @return void
     */
    public function set(string $name, string|array $value, int $websiteId = 0): void
    {
        $value = is_array($value) ? (string) json_encode($value) : $value;
        if ($this->getOwn($name, $websiteId) === $value) {
            return;
        }
        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName(self::TABLE),
            ['website_id' => $websiteId, 'name' => $name, 'value' => $value],
            ['value']
        );
        $this->values[$websiteId][$name] = $value;
    }

    /**
     * Delete values of one website.
     *
     * @param string[] $names
     * @param int $websiteId
     * @return void
     */
    public function delete(array $names, int $websiteId = 0): void
    {
        $this->resource->getConnection()->delete(
            $this->resource->getTableName(self::TABLE),
            ['website_id = ?' => $websiteId, 'name IN (?)' => $names]
        );
        $this->values = null;
    }

    /**
     * All rows, read once.
     *
     * @return array<int, array<string, string>>
     */
    private function load(): array
    {
        if ($this->values === null || time() - $this->loadedAt > self::TTL) {
            $connection = $this->resource->getConnection();
            $this->values = [];
            foreach ($connection->fetchAll($connection->select()->from($this->resource->getTableName(self::TABLE))) as $row) {
                $this->values[(int) $row['website_id']][(string) $row['name']] = (string) $row['value'];
            }
            $this->loadedAt = time();
        }

        return $this->values;
    }
}
