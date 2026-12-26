<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Model;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Pushimo\Client;
use Pushimo\Exception\PushimoException;
use Pushimo\Http\CurlTransport;
use Pushimo\Http\Request;
use Pushimo\Model\Device;

/**
 * The link between a website and a Pushimo account: one API key, stored encrypted,
 * plus what Pushimo last said about the account (plan, usage, phones).
 */
class Connection
{
    public const VERSION = '1.1.0';

    private const KEY_PATTERN = '/^pak_live_[A-Za-z0-9]{32}$/';

    /** Where the key comes from: made by one-click connect (value: address of the shop) or pasted (empty). */
    private const ORIGIN = 'origin';
    private const KEY = 'api_key';
    private const SINCE = 'connected_at';
    private const STATE = 'connect_state';
    private const UUID = 'uuid';

    /**
     * @param Storage $storage
     * @param Settings $settings
     * @param Links $links
     * @param Queue $queue
     * @param EncryptorInterface $encryptor
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly Settings $settings,
        private readonly Links $links,
        private readonly Queue $queue,
        private readonly EncryptorInterface $encryptor,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * API key of a website, or the one shared by all websites.
     *
     * @param int $websiteId
     * @return string|null
     */
    public function getKey(int $websiteId): ?string
    {
        return $this->decrypt((string) $this->storage->get(self::KEY, $websiteId));
    }

    /**
     * Is a key saved? It may still be unreadable or refused.
     *
     * @param int $websiteId
     * @return bool
     */
    public function isConnected(int $websiteId): bool
    {
        return $this->storage->get(self::KEY, $websiteId) !== null;
    }

    /**
     * Does this website use the connection of all websites?
     *
     * @param int $websiteId
     * @return bool
     */
    public function isShared(int $websiteId): bool
    {
        return $websiteId > 0 && $this->storage->getOwn(self::KEY, $websiteId) === null;
    }

    /**
     * When the website was connected.
     *
     * @param int $websiteId
     * @return int
     */
    public function getConnectedAt(int $websiteId): int
    {
        return (int) $this->storage->get(self::SINCE, $websiteId);
    }

    /**
     * Random id of this installation.
     *
     * @return string
     */
    public function getUuid(): string
    {
        $uuid = $this->storage->get(self::UUID);
        if ($uuid === null) {
            $uuid = bin2hex(random_bytes(16));
            $this->storage->set(self::UUID, $uuid);
        }

        return $uuid;
    }

    /**
     * SDK client for a key.
     *
     * @param string $key
     * @return Client
     */
    public function getClient(string $key): Client
    {
        return new Client($key, [
            'base_url' => $this->links->getApiUrl(),
            'timeout' => 10,
            'connect_timeout' => 5,
            'max_retries' => 0, // The queue does the retries.
            'app_info' => 'pushimo-magento2/' . self::VERSION,
        ]);
    }

    /**
     * Connect with what the owner pasted: the one-time code of their Pushimo dashboard, or an API key.
     *
     * @param string $value
     * @param int $websiteId
     * @return void
     * @throws ConnectionError
     */
    public function connectWithPasted(string $value, int $websiteId): void
    {
        $value = trim($value);
        if (!str_starts_with($value, 'pcc_')) {
            // Swapped for a key of this shop, which uses the website plan. The pasted key is not kept.
            $this->connectWith([], $websiteId, $this->check($value));

            return;
        }
        try {
            $this->connectWithCode($value, $websiteId);
        } catch (ConnectionError $e) {
            throw in_array($e->reason, ['invalid_token', 'unprocessable'], true) ? new ConnectionError('bad_code', $e) : $e;
        }
    }

    /**
     * An API key that looks right, before anything is sent.
     *
     * @param string $key
     * @return string
     * @throws ConnectionError
     */
    private function check(string $key): string
    {
        if (stripos($key, 'PUSHIMO-') === 0) {
            throw new ConnectionError('user_key');
        }
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new ConnectionError('invalid_key');
        }

        return $key;
    }

    /**
     * Save the key of this shop once Pushimo has accepted it.
     *
     * @param string $key
     * @param int $websiteId
     * @param string $origin
     * @return void
     * @throws ConnectionError
     */
    private function save(string $key, int $websiteId, string $origin): void
    {
        try {
            $this->refresh($key);
        } catch (PushimoException $e) {
            throw new ConnectionError($e->errorCode === 'invalid_api_key' ? 'invalid_key' : $e->errorCode, $e);
        }
        $this->refreshHealth($key);
        $this->storage->set(self::KEY, $this->encryptor->encrypt($key), $websiteId);
        $this->storage->set(self::ORIGIN, $origin, $websiteId);
        $this->storage->set(self::SINCE, (string) time(), $websiteId);
        $this->queue->wake();
    }

    /**
     * Address of the approval page on pushimo.com.
     *
     * The secret "state" is accepted once, within 15 minutes. The admin address is kept here and never shared.
     *
     * @param int $websiteId
     * @param string $adminUrl
     * @return string
     */
    public function start(int $websiteId, string $adminUrl): string
    {
        $state = bin2hex(random_bytes(24));
        $this->storage->set(self::STATE, [
            'hash' => hash('sha256', $state),
            'expires' => time() + 900,
            'website' => $websiteId,
            'back' => $this->encryptor->encrypt($adminUrl),
        ]);
        // Store::getUrl() gives admin addresses when it is called from the admin.
        $return = $this->getStore($websiteId)->getBaseUrl(UrlInterface::URL_TYPE_LINK) . 'pushimo/connect/';

        return $this->links->get('connect') . '?' . http_build_query([
            'platform' => 'magento',
            'host' => $this->getHost($return),
            'site_uuid' => $this->getUuid(),
            'site_name' => $this->settings->getShopName($websiteId),
            'return' => $return,
            'state' => $state,
        ]);
    }

    /**
     * The connect request this state belongs to. It can be used once.
     *
     * @param string $state
     * @return array{website: int, back: string}|null
     */
    public function takeState(string $state): ?array
    {
        $saved = $this->storage->getArray(self::STATE);
        if ($state === '' || !hash_equals((string) ($saved['hash'] ?? ''), hash('sha256', $state))) {
            return null;
        }
        $this->storage->delete([self::STATE]);

        return (int) $saved['expires'] < time() ? null : [
            'website' => (int) $saved['website'],
            'back' => $this->encryptor->decrypt((string) $saved['back']),
        ];
    }

    /**
     * Swap a one-time code for this shop's own API key: pmc_ from one-click connect, pcc_ from the dashboard.
     *
     * @param string $code
     * @param int $websiteId
     * @return void
     * @throws ConnectionError
     */
    public function connectWithCode(string $code, int $websiteId): void
    {
        $pasted = str_starts_with($code, 'pcc_');
        if (preg_match('/^p[cm]c_[A-Za-z0-9]{32}$/', $code) !== 1) {
            throw new ConnectionError($pasted ? 'bad_code' : 'invalid_code');
        }
        $this->connectWith(['connect_code' => $code], $websiteId);
    }

    /**
     * Ask Pushimo for this shop's own key and save it.
     *
     * @param array<string, string> $proof The one-time code, or nothing with an API key
     * @param int $websiteId
     * @param string|null $ownKey
     * @return void
     * @throws ConnectionError
     */
    private function connectWith(array $proof, int $websiteId, ?string $ownKey = null): void
    {
        $url = $this->getStore($websiteId)->getBaseUrl(UrlInterface::URL_TYPE_LINK);
        try {
            $data = $this->call('POST', $ownKey, $proof + ['platform' => 'magento', 'shop_url' => $url]);
        } catch (ConnectionError $e) {
            throw $e->reason === 'invalid_api_key' ? new ConnectionError('invalid_key', $e) : $e;
        }
        $key = $data['api_key'] ?? null;
        if (!is_string($key)) {
            throw new ConnectionError('invalid_response');
        }
        $this->save($this->check($key), $websiteId, $url);

        // Pushimo keeps one key per shop address. Websites with the same address get the new one.
        foreach ($this->storage->getAll(self::ORIGIN) as $otherId => $otherUrl) {
            if ($otherId !== $websiteId && $otherUrl === $url && $this->isRefused($otherId)) {
                $this->storage->set(self::KEY, $this->encryptor->encrypt($key), $otherId);
            }
        }
    }

    /**
     * Forget the key of this website. The settings stay.
     *
     * @param int $websiteId
     * @return void
     * @throws ConnectionError
     */
    public function disconnect(int $websiteId): void
    {
        if ($this->isShared($websiteId)) {
            throw new ConnectionError('shared_key');
        }
        $key = $this->getKey($websiteId);
        $oneClick = (string) $this->storage->getOwn(self::ORIGIN, $websiteId) !== '';
        $this->storage->delete([self::KEY, self::ORIGIN, self::SINCE], $websiteId);
        if ($key !== null && $oneClick && !in_array($key, $this->getAllKeys(), true)) {
            $this->revoke($key);
        }
    }

    /**
     * Disconnect every website, when the module is uninstalled.
     *
     * @return void
     */
    public function disconnectAll(): void
    {
        foreach (array_keys($this->storage->getAll(self::KEY)) as $websiteId) {
            $this->disconnect($websiteId);
        }
    }

    /**
     * Plan, usage and phones as last seen.
     *
     * @param int $websiteId
     * @return array<string, mixed>
     */
    public function getAccount(int $websiteId): array
    {
        $key = $this->getKey($websiteId);

        return $key === null ? [] : $this->storage->getArray($this->getAccountName($key));
    }

    /**
     * Ask Pushimo for the account and remember the answer.
     *
     * @param string $key
     * @return void
     * @throws PushimoException
     */
    public function refresh(string $key): void
    {
        try {
            $account = $this->getClient($key)->account();
        } catch (PushimoException $e) {
            $this->noteError($key, $e);
            throw $e;
        }
        $use = $account->entitlements;
        $limit = $use->notificationLimit;
        // Paid plans may go 20 % over their limit.
        $full = $limit !== null && $use->notificationsUsed >= $limit * ($account->paid ? 1.2 : 1);
        $this->remember($key, [
            'name' => $account->name,
            'plan' => $account->planName,
            'paid' => $account->paid,
            'limit' => $limit,
            'used' => $use->notificationsUsed,
            'reset' => $use->periodEnd?->getTimestamp(),
            'devices' => array_map(
                static fn (Device $d): array => ['id' => $d->id, 'name' => $d->name, 'on' => $d->pushEnabled],
                $account->devices
            ),
            'checked' => time(),
            'pause' => $full ? 'quota' : null,
            'pause_until' => $full ? $use->periodEnd?->getTimestamp() : null,
        ]);
    }

    /**
     * What Pushimo last said about Website Health Check, and when it was asked.
     *
     * @param int $websiteId
     * @return array<string, mixed>
     */
    public function getHealth(int $websiteId): array
    {
        return $this->getAccount($websiteId)['health'] ?? [];
    }

    /**
     * Ask Pushimo for the last results of the checks. Without an answer the known ones stay.
     *
     * @param string $key
     * @return void
     */
    public function refreshHealth(string $key): void
    {
        $known = $this->storage->getArray($this->getAccountName($key))['health'] ?? [];
        try {
            $known = $this->call('GET', $key, null, 'shops/monitoring');
        } catch (ConnectionError) { // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock
            // Pushimo cannot be reached right now: the page still opens.
        }
        $this->remember($key, ['health' => ['checked' => time()] + $known]);
    }

    /**
     * Turn checks on or off. They run on Pushimo, never in the shop.
     *
     * @param int $websiteId
     * @param array<string, bool> $changes "enabled" (up or down), "ssl", "domain"; the others stay as they are
     * @return void
     * @throws ConnectionError
     */
    public function saveHealth(int $websiteId, array $changes): void
    {
        $key = $this->getKey($websiteId);
        if ($key === null) {
            throw new ConnectionError($this->isConnected($websiteId) ? 'unreadable' : 'not_connected');
        }
        $answer = $this->call('PUT', $key, $changes + [
            'shop_url' => $this->getStore($websiteId)->getBaseUrl(UrlInterface::URL_TYPE_LINK),
            'enabled' => !empty($this->getHealth($websiteId)['monitoring']['enabled']),
            'devices' => $this->settings->get('devices', $websiteId),
        ], 'shops/monitoring');
        $this->remember($key, ['health' => ['checked' => time()] + $answer]);
    }

    /**
     * Is any check on?
     *
     * @param int $websiteId
     * @return bool
     */
    public function hasHealthChecks(int $websiteId): bool
    {
        $now = $this->getHealth($websiteId)['monitoring'] ?? [];

        return !empty($now['enabled']) || !empty($now['ssl']['enabled']) || !empty($now['domain']['enabled']);
    }

    /**
     * A notification was accepted.
     *
     * @param string $key
     * @param int|null $limit
     * @param int|null $remaining
     * @return void
     */
    public function noteSuccess(string $key, ?int $limit, ?int $remaining): void
    {
        $values = ['pause' => null, 'pause_until' => null];
        if ($limit !== null && $remaining !== null) {
            $values += ['limit' => $limit, 'used' => max(0, $limit - $remaining)];
        }
        $this->remember($key, $values);
    }

    /**
     * A request was refused.
     *
     * @param string $key
     * @param PushimoException $e
     * @return string|null Why sending with this key must stop (auth, suspended, quota), or null
     */
    public function noteError(string $key, PushimoException $e): ?string
    {
        $reason = match (true) {
            $e->errorCode === 'account_suspended' => 'suspended',
            $e->httpStatus === 401, $e->errorCode === 'api_key_revoked' => 'auth',
            $e->httpStatus === 402 => 'quota',
            default => null,
        };
        if ($reason !== null) {
            $reset = $reason === 'quota' ? strtotime((string) ($e->details['resets_at'] ?? '')) : false;
            $this->remember($key, [
                'pause' => $reason,
                'pause_until' => $reason === 'quota' ? ($reset ?: time() + 3600) : null,
            ]);
        }

        return $reason;
    }

    /**
     * Why sending is paused, or null.
     *
     * @param int $websiteId
     * @return string|null
     */
    public function getPause(int $websiteId): ?string
    {
        if ($this->isConnected($websiteId) && $this->getKey($websiteId) === null) {
            return 'unreadable';
        }
        $account = $this->getAccount($websiteId);
        $until = (int) ($account['pause_until'] ?? 0);

        return empty($account['pause']) || ($until > 0 && $until <= time()) ? null : (string) $account['pause'];
    }

    /**
     * Save what is known about the account of a key.
     *
     * @param string $key
     * @param array<string, mixed> $values
     * @return void
     */
    private function remember(string $key, array $values): void
    {
        $name = $this->getAccountName($key);
        $this->storage->set($name, $values + $this->storage->getArray($name));
    }

    /**
     * Name of the account data of a key. The key itself cannot be read from it.
     *
     * @param string $key
     * @return string
     */
    private function getAccountName(string $key): string
    {
        return 'account/' . substr(hash('sha256', $key), 0, 16);
    }

    /**
     * Read a saved key.
     *
     * @param string $stored
     * @return string|null null when the encryption key of the shop changed, for example after a move
     */
    private function decrypt(string $stored): ?string
    {
        if ($stored === '') {
            return null;
        }
        try {
            $key = $this->encryptor->decrypt($stored);
        } catch (\Throwable) {
            return null;
        }

        return preg_match(self::KEY_PATTERN, $key) === 1 ? $key : null;
    }

    /**
     * Every key in use.
     *
     * @return array<string|null>
     */
    private function getAllKeys(): array
    {
        return array_map(fn (string $stored): ?string => $this->decrypt($stored), $this->storage->getAll(self::KEY));
    }

    /**
     * Does Pushimo refuse the key of this website?
     *
     * @param int $websiteId
     * @return bool
     */
    private function isRefused(int $websiteId): bool
    {
        $key = $this->getKey($websiteId);
        if ($key === null) {
            return true;
        }
        try {
            $this->getClient($key)->account();
        } catch (PushimoException $e) {
            return $e->httpStatus === 401 || $e->httpStatus === 403;
        }

        return false;
    }

    /**
     * Delete a key on Pushimo. Only for keys made by one-click connect: a pasted key may be used elsewhere.
     *
     * @param string $key
     * @return void
     */
    private function revoke(string $key): void
    {
        $this->storage->delete([$this->getAccountName($key)]);
        try {
            $this->call('DELETE', $key, null);
        } catch (ConnectionError) { // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock
            // Offline or already deleted. The shop is disconnected on this side anyway.
        }
    }

    /**
     * The calls the SDK does not have (this shop's key and its checks), over the SDK's transport.
     *
     * @param string $method
     * @param string|null $key
     * @param array<string, mixed>|null $body
     * @param string $path
     * @return array<string, mixed>
     * @throws ConnectionError
     */
    private function call(string $method, ?string $key, ?array $body, string $path = 'shops/connection'): array
    {
        $headers = ['Accept' => 'application/json', 'User-Agent' => 'pushimo-magento2/' . self::VERSION];
        if ($key !== null) {
            $headers['Authorization'] = 'Bearer ' . $key;
        }
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        $request = new Request(
            $method,
            $this->links->getApiUrl() . $path,
            $headers,
            $body === null ? null : (string) json_encode($body)
        );
        try {
            $response = (new CurlTransport())->send($request, 10, 5);
        } catch (\Throwable $e) {
            throw new ConnectionError('connection_error', $e);
        }
        $json = json_decode($response->body, true);
        if ($response->status < 200 || $response->status > 299) {
            throw new ConnectionError((string) ($json['error']['code'] ?? 'http_' . $response->status));
        }

        return is_array($json['data'] ?? null) ? $json['data'] : [];
    }

    /**
     * Main store view of a website.
     *
     * @param int $websiteId
     * @return Store
     */
    private function getStore(int $websiteId): Store
    {
        $website = $websiteId > 0 ? $this->storeManager->getWebsite($websiteId) : null;
        /** @var Store $store */
        $store = $website?->getDefaultStore() ?? $this->storeManager->getDefaultStoreView();

        return $store;
    }

    /**
     * Host of an address, with its port when it has one.
     *
     * @param string $url
     * @return string
     */
    private function getHost(string $url): string
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- reads the shop's own address
        $parts = parse_url($url);

        return strtolower((string) ($parts['host'] ?? '')) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
