<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Model;

use Magento\Framework\DataObject\IdentityGeneratorInterface;
use Magento\Framework\Phrase;
use Pushimo\Exception\PushimoException;

/**
 * "Send a push": an admin writes a notification and it is sent right away.
 *
 * The controller has checked the admin, the form key and the "edit" permission before send() runs.
 */
class ManualPush
{
    public const EVENT = 'pushimo.manual';
    public const TODO = 'TODO';
    public const MAX = ['source' => 100, 'title' => 250, 'message' => 4000, 'url' => 2048, 'image_url' => 2048];

    private const PRIORITIES = ['low', 'normal', 'high'];
    private const MAX_PHONES = 20;
    private const PER_MINUTE = 20;
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    /** Name of the stored value: the source each admin used last. */
    private const SOURCES = 'push_sources';

    /**
     * @param Connection $connection
     * @param Settings $settings
     * @param Storage $storage
     * @param Queue $queue
     * @param IdentityGeneratorInterface $identityGenerator
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly Settings $settings,
        private readonly Storage $storage,
        private readonly Queue $queue,
        private readonly IdentityGeneratorInterface $identityGenerator
    ) {
    }

    /**
     * Send what was written.
     *
     * @param array<string, mixed> $form as it was posted
     * @param int $websiteId
     * @param int $userId
     * @return array{ok: bool, text?: Phrase, error?: string} "error" is an error code of the API
     */
    public function send(array $form, int $websiteId, int $userId): array
    {
        $in = self::clean($form);
        $key = $this->connection->getKey($websiteId);
        $problem = $key === null ? __('Connect this shop to Pushimo first.') : $this->getProblem($in, $websiteId);
        if ($key === null || $problem !== null) {
            return ['ok' => false, 'text' => $problem];
        }

        $isTodo = $in['todo'] || strcasecmp($in['source'], self::TODO) === 0;
        $body = array_filter([
            'source' => $isTodo ? self::TODO : $in['source'],
            'title' => $in['title'],
            'message' => $in['message'],
            'priority' => $in['priority'],
            'url' => $in['url'],
            'image_url' => $in['image_url'],
            'devices' => $in['devices'],
        ], static fn (string|array $value): bool => $value !== '' && $value !== [])
            + ['metadata' => ['event' => self::EVENT, 'platform' => 'magento']];
        // The same form sent twice (double click, or again after a timeout) is one push.
        $unique = hash('sha1', $in['id'] . '|' . json_encode($body));
        $row = ['website_id' => $websiteId, 'event' => self::EVENT, 'title' => $in['title']];

        try {
            $sent = $this->connection->getClient($key)->send($body + ['dedupe_key' => 'manual-' . $unique]);
        } catch (PushimoException $e) {
            $this->connection->noteError($key, $e);
            $error = substr($e->errorCode, 0, 60);
            $this->queue->add($row + ['unique_key' => bin2hex(random_bytes(20)), 'status' => Queue::FAILED, 'error' => $error]);

            return ['ok' => false, 'error' => $e->errorCode];
        }
        $this->connection->noteSuccess($key, $sent->quota?->limit, $sent->quota?->remaining);
        if (!$isTodo) {
            $this->rememberSource($websiteId, $userId, $in['source']);
        }
        if ($isTodo && $sent->deduplicated && (int) $sent->devices === 0) {
            // The same open task is in the list already: nothing was sent and nothing is counted.
            return ['ok' => true, 'text' => __('This task is already in your TODO list, so it was not added again.')];
        }
        $this->queue->add($row + ['unique_key' => $unique, 'status' => Queue::SENT, 'devices' => $sent->devices]);

        return ['ok' => true, 'text' => $this->getSentText($sent->devices, $isTodo)];
    }

    /**
     * Plain text of the expected type and nothing else, whatever was posted.
     *
     * @param array<string, mixed> $form
     * @return array<string, mixed>
     */
    public static function clean(array $form): array
    {
        $text = static fn (string $name): string => is_string($form[$name] ?? null) && mb_check_encoding($form[$name], 'UTF-8')
            ? $form[$name] : '';
        $line = static fn (string $name): string => trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', strip_tags($text($name))));
        $message = str_replace(["\r\n", "\r"], "\n", strip_tags($text('message')));
        $devices = array_filter(
            is_array($form['devices'] ?? null) ? $form['devices'] : [],
            static fn (mixed $id): bool => is_string($id) && preg_match('/^dev_[0-9A-Z]{26}$/D', $id) === 1
        );
        $priority = $text('priority');

        return [
            'source' => $line('source'),
            'title' => $line('title'),
            'message' => trim((string) preg_replace('/[^\P{Cc}\n\t]+/u', '', $message)),
            'url' => trim($text('url')),
            'image_url' => trim($text('image_url')),
            'priority' => in_array($priority, self::PRIORITIES, true) ? $priority : 'normal',
            'id' => strtolower($text('id')),
            'devices' => array_values(array_unique($devices)),
            'todo' => !empty($form['todo']),
        ];
    }

    /**
     * Phones to choose from: only the ones that receive notifications, or the push would go to every phone.
     *
     * @param int $websiteId
     * @return array<int, array{id: string, name: string}>
     */
    public function getPhones(int $websiteId): array
    {
        $phones = [];
        foreach ($this->connection->getAccount($websiteId)['devices'] ?? [] as $device) {
            if (!empty($device['on'])) {
                $phones[] = ['id' => (string) $device['id'], 'name' => (string) $device['name']];
            }
        }

        return array_slice($phones, 0, self::MAX_PHONES);
    }

    /**
     * What this admin typed as the source last time, or the name of the shop. TODO is never kept.
     *
     * @param int $websiteId
     * @param int $userId
     * @return string
     */
    public function getLastSource(int $websiteId, int $userId): string
    {
        $source = $this->getSources($websiteId)[$userId] ?? '';

        return is_string($source) && $source !== '' ? $source : $this->getAddress($websiteId);
    }

    /**
     * The address of the store, such as example.com: what the source starts with.
     *
     * @param int $websiteId
     * @return string
     */
    private function getAddress(int $websiteId): string
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- reads the store's own address
        $host = (string) parse_url($this->settings->getConfig('web/unsecure/base_url', $websiteId), PHP_URL_HOST);
        $host = (string) preg_replace('/^www\./', '', $host);

        return $host !== '' ? mb_substr($host, 0, 100) : $this->settings->getSource($websiteId);
    }

    /**
     * Id of a new form.
     *
     * @return string
     */
    public function getNewId(): string
    {
        return $this->identityGenerator->generateId();
    }

    /**
     * Why this form cannot be sent, or null.
     *
     * @param array<string, mixed> $in
     * @param int $websiteId
     * @return Phrase|null
     */
    private function getProblem(array $in, int $websiteId): ?Phrase
    {
        if (preg_match(self::UUID, $in['id']) !== 1) {
            return __('This page was open for too long. Please send it again.');
        }
        if ($in['title'] === '') {
            return __('Write a title.');
        }
        if ($in['source'] === '' && !$in['todo']) {
            return __('Write a source.');
        }
        $labels = ['source' => __('Source'), 'title' => __('Title'), 'message' => __('Message'), 'url' => __('Link'), 'image_url' => __('Image link')];
        foreach (self::MAX as $name => $max) {
            if (mb_strlen($in[$name]) > $max) {
                return __('%1 is too long: %2 characters at most.', $labels[$name], $max);
            }
        }
        if ($in['url'] !== '' && !self::isUrl($in['url'], ['http', 'https'])) {
            return __('The link must be a full address that starts with https:// or http://.');
        }
        if ($in['image_url'] !== '' && !self::isUrl($in['image_url'], ['https'])) {
            return __('The image link must be a full address that starts with https://.');
        }
        // A phone that is gone must not turn into "all phones".
        if (count($in['devices']) > self::MAX_PHONES || array_diff($in['devices'], array_column($this->getPhones($websiteId), 'id'))) {
            return __('One of the chosen phones is no longer linked. Choose the phones again.');
        }
        if ($this->queue->countRecent(self::EVENT, $websiteId)['minute'] >= self::PER_MINUTE) {
            return __('That was a lot of pushes in a minute. Wait a moment, then try again.');
        }

        return null;
    }

    /**
     * Is this a full address without a user name, a password or anything that could break out of a link?
     *
     * @param string $url
     * @param string[] $schemes
     * @return bool
     */
    private static function isUrl(string $url, array $schemes): bool
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- only looks at the text, nothing is opened
        $parts = parse_url($url);

        return is_array($parts) && !empty($parts['host']) && in_array(strtolower($parts['scheme'] ?? ''), $schemes, true)
            && !isset($parts['user']) && !isset($parts['pass']) && preg_match('/[\s<>"\p{Cc}]/u', $url) === 0;
    }

    /**
     * Sentence after a push that was accepted.
     *
     * @param int|null $devices
     * @param bool $isTodo
     * @return Phrase
     */
    private function getSentText(?int $devices, bool $isTodo): Phrase
    {
        return match (true) {
            $devices === 0 => __('Pushimo accepted your push, but no phone is linked yet. Install the Pushimo app and enter your User Key in it.'),
            $isTodo && (int) $devices <= 1 => __('Your task is on its way to the TODO list on 1 phone.'),
            $isTodo => __('Your task is on its way to the TODO list on %1 phones.', $devices),
            (int) $devices <= 1 => __('Your push is on its way to 1 phone.'),
            default => __('Your push is on its way to %1 phones.', $devices),
        };
    }

    /**
     * Keep the source for the next time.
     *
     * @param int $websiteId
     * @param int $userId
     * @param string $source
     * @return void
     */
    private function rememberSource(int $websiteId, int $userId, string $source): void
    {
        $sources = $this->getSources($websiteId);
        if (($sources[$userId] ?? '') === $source) {
            return;
        }
        unset($sources[$userId]);
        $this->storage->set(self::SOURCES, array_slice($sources, -199, null, true) + [$userId => $source], $websiteId);
    }

    /**
     * Last sources by admin.
     *
     * @param int $websiteId
     * @return array<int, mixed>
     */
    private function getSources(int $websiteId): array
    {
        return json_decode((string) $this->storage->getOwn(self::SOURCES, $websiteId), true) ?: [];
    }
}
