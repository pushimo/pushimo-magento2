<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;

/**
 * One small table is both the sending queue and the history. Times are Unix timestamps.
 */
class Queue
{
    public const QUEUED = 'queued';
    public const SENDING = 'sending';
    public const SENT = 'sent';
    public const FAILED = 'failed';
    public const BLOCKED = 'blocked';

    /** Internal work, never shown: "look at the stock of the products in this order". */
    public const STOCK_CHECK = 'stock.check';

    private const TABLE = 'pushimo_notification';

    /** Rows kept in the history. */
    private const KEEP = 500;

    /** Seconds after which a row is taken back from a process that was stopped while sending. */
    private const LOST = 600;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Add a row. The unique key makes sure an event is stored once, even by two processes at the same time.
     *
     * @param array<string, mixed> $row
     * @return bool false when it is already there
     */
    public function add(array $row): bool
    {
        $row = $this->prepare($row);

        return (bool) $this->db()->insertArray($this->table(), array_keys($row), [array_values($row)], AdapterInterface::INSERT_IGNORE);
    }

    /**
     * Add an event to a summary, or start the summary.
     *
     * @param array<string, mixed> $row
     * @return void
     */
    public function merge(array $row): void
    {
        $this->db()->insertOnDuplicate(
            $this->table(),
            $this->prepare(['merged' => 1] + $row),
            ['title', 'payload', 'merged' => new \Zend_Db_Expr('merged + 1')]
        );
    }

    /**
     * How often an event happened in the last minute and in the last hour.
     *
     * @param string $event
     * @param int $websiteId
     * @return array{minute: int, hour: int}
     */
    public function countRecent(string $event, int $websiteId): array
    {
        $select = $this->db()->select()
            ->from($this->table(), [
                'minute' => new \Zend_Db_Expr('COALESCE(SUM(created_at > ' . (time() - 60) . '), 0)'),
                'hour' => new \Zend_Db_Expr('COUNT(*)'),
            ])
            ->where('event = ?', $event)
            ->where('website_id = ?', $websiteId)
            ->where('created_at > ?', time() - 3600)
            ->where('merged = 0');

        return array_map('intval', $this->db()->fetchRow($select));
    }

    /**
     * Take due rows for this process only: two processes can never send the same row.
     *
     * @param int $limit
     * @return array<int, array<string, mixed>>
     */
    public function claim(int $limit): array
    {
        $db = $this->db();
        $now = time();
        $ids = $db->fetchCol(
            $db->select()->from($this->table(), 'notification_id')
                ->where('status = ?', self::QUEUED)
                ->where('next_attempt <= ?', $now)
                ->order(['next_attempt', 'notification_id'])
                ->limit($limit)
        );
        if (!$ids) {
            return [];
        }
        $claim = bin2hex(random_bytes(8));
        $taken = $db->update(
            $this->table(),
            ['status' => self::SENDING, 'claim' => $claim, 'next_attempt' => $now],
            ['notification_id IN (?)' => $ids, 'status = ?' => self::QUEUED]
        );

        return $taken < 1 ? [] : $db->fetchAll(
            $db->select()->from($this->table())
                ->where('notification_id IN (?)', $ids)
                ->where('claim = ?', $claim)
                ->order('notification_id')
        );
    }

    /**
     * Put rows back that were left behind by a stopped process.
     *
     * @return void
     */
    public function recover(): void
    {
        $this->db()->update(
            $this->table(),
            ['status' => self::QUEUED, 'claim' => ''],
            ['status = ?' => self::SENDING, 'next_attempt < ?' => time() - self::LOST]
        );
    }

    /**
     * The notification was sent. Only its title stays in the history.
     *
     * @param int $id
     * @param string $title
     * @param int|null $devices
     * @return void
     */
    public function sent(int $id, string $title, ?int $devices): void
    {
        $this->set($id, ['status' => self::SENT, 'error' => '', 'title' => self::plain($title), 'payload' => null, 'devices' => $devices]);
    }

    /**
     * The notification will not be sent.
     *
     * @param int $id
     * @param string $status
     * @param string $error
     * @return void
     */
    public function finish(int $id, string $status, string $error): void
    {
        $this->set($id, ['status' => $status, 'error' => substr($error, 0, 60)]);
    }

    /**
     * Try again later.
     *
     * @param int $id
     * @param int $attempts
     * @param int $at
     * @param string $error
     * @return void
     */
    public function retry(int $id, int $attempts, int $at, string $error): void
    {
        $this->set($id, [
            'status' => self::QUEUED,
            'attempts' => $attempts,
            'next_attempt' => $at,
            'error' => substr($error, 0, 60),
        ]);
    }

    /**
     * Send waiting notifications now, after the owner connected again.
     *
     * @return void
     */
    public function wake(): void
    {
        $this->db()->update(
            $this->table(),
            ['attempts' => 0, 'next_attempt' => time(), 'created_at' => time()],
            ['status = ?' => self::QUEUED, "error <> ''"]
        );
    }

    /**
     * Send one failed notification again.
     *
     * @param int $id
     * @return bool
     */
    public function sendAgain(int $id): bool
    {
        return (bool) $this->db()->update(
            $this->table(),
            ['status' => self::QUEUED, 'attempts' => 0, 'next_attempt' => time(), 'created_at' => time()],
            ['notification_id = ?' => $id, 'status = ?' => self::FAILED, 'payload IS NOT NULL']
        );
    }

    /**
     * One page of the history. Website 0 shows every website.
     *
     * @param int $websiteId
     * @param bool $problemsOnly
     * @param int $page
     * @param int $perPage
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function getHistory(int $websiteId, bool $problemsOnly, int $page, int $perPage): array
    {
        $select = $this->db()->select()->from($this->table())->where('event <> ?', self::STOCK_CHECK);
        if ($websiteId > 0) {
            $select->where('website_id = ?', $websiteId);
        }
        if ($problemsOnly) {
            $select->where('status IN (?)', [self::FAILED, self::BLOCKED]);
        }
        $count = (clone $select)->reset(Select::COLUMNS)->columns(['COUNT(*)']);

        return [
            'rows' => $this->db()->fetchAll($select->order('notification_id DESC')->limitPage($page, $perPage)),
            'total' => (int) $this->db()->fetchOne($count),
        ];
    }

    /**
     * Clear the history. Waiting notifications stay.
     *
     * @param int $websiteId
     * @return void
     */
    public function clear(int $websiteId): void
    {
        $where = ['status IN (?)' => [self::SENT, self::FAILED, self::BLOCKED]];
        if ($websiteId > 0) {
            $where['website_id = ?'] = $websiteId;
        }
        $this->db()->delete($this->table(), $where);
    }

    /**
     * Keep the history small.
     *
     * @return void
     */
    public function trim(): void
    {
        $oldest = (int) $this->db()->fetchOne(
            $this->db()->select()->from($this->table(), 'notification_id')->order('notification_id DESC')->limit(1, self::KEEP)
        );
        if ($oldest > 0) {
            $this->db()->delete($this->table(), [
                'notification_id <= ?' => $oldest,
                'status NOT IN (?)' => [self::QUEUED, self::SENDING],
            ]);
        }
    }

    /**
     * Remove one row.
     *
     * @param int $id
     * @return void
     */
    public function delete(int $id): void
    {
        $this->db()->delete($this->table(), ['notification_id = ?' => $id]);
    }

    /**
     * Update one row and release it.
     *
     * @param int $id
     * @param array<string, mixed> $values
     * @return void
     */
    private function set(int $id, array $values): void
    {
        $this->db()->update($this->table(), $values + ['claim' => ''], ['notification_id = ?' => $id]);
    }

    /**
     * Fill in the defaults of a new row.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function prepare(array $row): array
    {
        $row += ['status' => self::QUEUED, 'payload' => null, 'next_attempt' => time(), 'created_at' => time()];
        $row['payload'] = $row['payload'] ? (string) json_encode($row['payload']) : null;
        $row['title'] = self::plain((string) $row['title']);

        return $row;
    }

    /**
     * Title for the history. Emoji are only in the payload: many Magento databases cannot store them.
     *
     * @param string $title
     * @return string
     */
    private static function plain(string $title): string
    {
        return mb_substr(trim(preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $title) ?? ''), 0, 255);
    }

    /**
     * Database connection.
     *
     * @return AdapterInterface
     */
    private function db(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    /**
     * Table name with the shop's prefix.
     *
     * @return string
     */
    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
