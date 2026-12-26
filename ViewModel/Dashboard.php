<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\ViewModel;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Sales\Model\ResourceModel\Order\Status\CollectionFactory;
use Magento\Store\Model\StoreManagerInterface;
use Pushimo\Notifications\Model\Alerts;
use Pushimo\Notifications\Model\Connection;
use Pushimo\Notifications\Model\Deferred;
use Pushimo\Notifications\Model\Links;
use Pushimo\Notifications\Model\ManualPush;
use Pushimo\Notifications\Model\Queue;
use Pushimo\Notifications\Model\Settings;

/**
 * Everything the Pushimo screen shows.
 */
class Dashboard implements ArgumentInterface
{
    public const EDIT = 'Pushimo_Notifications::edit';

    private const PER_PAGE = 20;

    /**
     * @param RequestInterface $request
     * @param AuthorizationInterface $authorization
     * @param UrlInterface $url
     * @param Connection $connection
     * @param Settings $settings
     * @param Queue $queue
     * @param Links $links
     * @param Deferred $deferred
     * @param StoreManagerInterface $storeManager
     * @param CollectionFactory $statusCollectionFactory
     * @param TimezoneInterface $timezone
     * @param ResourceConnection $resource
     * @param ResolverInterface $localeResolver
     * @param Session $session
     * @param ManualPush $push
     */
    public function __construct(
        private readonly RequestInterface $request,
        private readonly AuthorizationInterface $authorization,
        private readonly UrlInterface $url,
        private readonly Connection $connection,
        private readonly Settings $settings,
        private readonly Queue $queue,
        private readonly Links $links,
        private readonly Deferred $deferred,
        private readonly StoreManagerInterface $storeManager,
        private readonly CollectionFactory $statusCollectionFactory,
        private readonly TimezoneInterface $timezone,
        private readonly ResourceConnection $resource,
        private readonly ResolverInterface $localeResolver,
        private readonly Session $session,
        private readonly ManualPush $push
    ) {
    }

    /**
     * Website chosen at the top of the page, 0 for all websites.
     *
     * @return int
     */
    public function getWebsiteId(): int
    {
        $id = (int) $this->request->getParam('website');

        return isset($this->storeManager->getWebsites()[$id]) ? $id : 0;
    }

    /**
     * Websites to choose from, with the address of their screen. Empty when the shop has only one.
     *
     * @return array<int, array{name: string, url: string, on: bool}>
     */
    public function getWebsites(): array
    {
        $websites = $this->storeManager->getWebsites();
        if (count($websites) < 2) {
            return [];
        }
        $current = $this->getWebsiteId();
        $out = [['name' => (string) __('All Websites'), 'url' => $this->url->getUrl('pushimo/dashboard'), 'on' => $current === 0]];
        foreach ($websites as $website) {
            $out[] = [
                'name' => (string) $website->getName(),
                'url' => $this->url->getUrl('pushimo/dashboard', ['website' => $website->getId()]),
                'on' => $current === (int) $website->getId(),
            ];
        }

        return $out;
    }

    /**
     * May this user change anything?
     *
     * @return bool
     */
    public function canEdit(): bool
    {
        return $this->authorization->isAllowed(self::EDIT);
    }

    /**
     * Settings of the screen's script.
     *
     * @return string JSON
     */
    public function getScriptOptions(): string
    {
        $urls = [];
        foreach (['start', 'connect', 'disconnect', 'test', 'send', 'refresh', 'event', 'health', 'options', 'reset', 'history', 'retry', 'clear'] as $action) {
            $urls[$action] = $this->url->getUrl('pushimo/dashboard/' . $action, ['website' => $this->getWebsiteId()]);
        }
        $account = $this->getAccount();

        return (string) json_encode(['Pushimo_Notifications/js/dashboard' => [
            'urls' => $urls,
            // Right after setup the owner links a phone and comes back: look again soon.
            'stale' => $this->connection->getKey($this->getWebsiteId()) !== null
                && (time() - (int) ($account['checked'] ?? 0) > (empty($account['devices']) ? 10 : 600) || $this->isHealthStale()),
            'error' => (string) __('Something went wrong. Reload the page and try again.'),
        ]], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP);
    }

    /**
     * Page on pushimo.com.
     *
     * @param string $name
     * @return string
     */
    public function getLink(string $name): string
    {
        return $this->links->get($name);
    }

    /**
     * Version of the module.
     *
     * @return string
     */
    public function getVersion(): string
    {
        return Connection::VERSION;
    }

    /**
     * Name of the shop.
     *
     * @return string
     */
    public function getShopName(): string
    {
        return $this->settings->getShopName($this->getWebsiteId());
    }

    /**
     * Address of the shop, without https://.
     *
     * @return string
     */
    public function getShopHost(): string
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- reads the shop's own address
        return (string) parse_url($this->settings->getConfig('web/unsecure/base_url', $this->getWebsiteId()), PHP_URL_HOST);
    }

    /**
     * When Pushimo was last asked about the account.
     *
     * @return string
     */
    public function getLastChecked(): string
    {
        $time = (int) ($this->getAccount()['checked'] ?? 0);

        return $time > 0 ? $this->formatTime($time) : '';
    }

    /**
     * Who is signed in.
     *
     * @return int
     */
    public function getUserId(): int
    {
        return (int) $this->session->getUser()?->getId();
    }

    /**
     * The empty form of "Send a push".
     *
     * @return array{id: string, source: string, phones: array<int, array{id: string, name: string}>}
     */
    public function getPush(): array
    {
        $websiteId = $this->getWebsiteId();

        return [
            'id' => $this->push->getNewId(),
            'source' => $this->push->getLastSource($websiteId, $this->getUserId()),
            'phones' => $this->push->getPhones($websiteId),
        ];
    }

    /**
     * "Finish setting up": what is done and what is left. Empty when everything is done.
     *
     * @return array<string, bool>
     */
    public function getSetup(): array
    {
        $newest = $this->queue->getHistory($this->getWebsiteId(), false, 1, self::PER_PAGE)['rows'];
        $steps = [
            'connected' => true,
            'phone' => $this->countPhones() > 0,
            'alerts' => $this->countOn() > 0,
            'test' => in_array(Queue::SENT, array_column($newest, 'status'), true),
        ];

        return in_array(false, $steps, true) ? $steps : [];
    }

    /**
     * Is an API key saved?
     *
     * @return bool
     */
    public function isConnected(): bool
    {
        return $this->connection->isConnected($this->getWebsiteId());
    }

    /**
     * Does this website use the connection of all websites?
     *
     * @return bool
     */
    public function isSharedConnection(): bool
    {
        return $this->connection->isShared($this->getWebsiteId());
    }

    /**
     * Does this website have its own settings?
     *
     * @return bool
     */
    public function isCustomized(): bool
    {
        return $this->settings->isCustomized($this->getWebsiteId());
    }

    /**
     * Why sending is paused, or null.
     *
     * @return string|null
     */
    public function getPause(): ?string
    {
        return $this->connection->getPause($this->getWebsiteId());
    }

    /**
     * Last characters of the API key.
     *
     * @return string
     */
    public function getKeyHint(): string
    {
        $key = $this->connection->getKey($this->getWebsiteId());

        return $key === null ? '' : '••••' . substr($key, -4);
    }

    /**
     * What Pushimo last said about the account.
     *
     * @return array<string, mixed>
     */
    public function getAccount(): array
    {
        return $this->connection->getAccount($this->getWebsiteId());
    }

    /**
     * Phones that can receive notifications.
     *
     * @return int
     */
    public function countPhones(): int
    {
        return count(array_filter($this->getAccount()['devices'] ?? [], static fn (array $device): bool => !empty($device['on'])));
    }

    /**
     * Part of the monthly limit that is used, 0 to 100.
     *
     * @return int
     */
    public function getUsedPercent(): int
    {
        $account = $this->getAccount();
        $limit = (int) ($account['limit'] ?? 0);

        return $limit > 0 ? min(100, (int) round((int) ($account['used'] ?? 0) * 100 / $limit)) : 0;
    }

    /**
     * Number of alerts that are on.
     *
     * @return int
     */
    public function countOn(): int
    {
        return count(array_filter(array_keys(Alerts::ALL), fn (string $event): bool => $this->isOn($event)));
    }

    /**
     * Is this alert on?
     *
     * @param string $event
     * @return bool
     */
    public function isOn(string $event): bool
    {
        return $this->settings->isOn($event, $this->getWebsiteId());
    }

    /**
     * Has Magento's cron stopped? Retries, quiet hours and the daily summary need it.
     *
     * @return bool
     */
    public function isCronMissing(): bool
    {
        if (time() - $this->connection->getConnectedAt($this->getWebsiteId()) < 900) {
            return false; // Just connected: it may not have had its first run yet.
        }
        $db = $this->resource->getConnection();
        $last = $db->fetchOne(
            $db->select()
                ->from($this->resource->getTableName('cron_schedule'), [new \Zend_Db_Expr('MAX(executed_at)')])
                ->where('job_code = ?', 'pushimo_send')
        );

        return !$last || time() - (int) strtotime($last . ' UTC') > 900;
    }

    /**
     * Can this server send right after a page, without cron?
     *
     * @return bool
     */
    public function isInstant(): bool
    {
        return $this->deferred->isInstant();
    }

    /**
     * Name and explanation of every alert.
     *
     * @return array<string, array{label: Phrase, text: Phrase}>
     */
    public function getLabels(): array
    {
        return [
            Alerts::ORDER_NEW => ['label' => __('New order'), 'text' => __('A customer places an order. With an online payment, once the payment is in.')],
            Alerts::ORDER_FAILED => ['label' => __('Failed checkout'), 'text' => __('A customer cannot place an order, for example because the payment is refused.')],
            Alerts::ORDER_STATUS => ['label' => __('Order status change'), 'text' => __('An order moves to one of the statuses you choose.')],
            Alerts::ORDER_REFUND => ['label' => __('Refund'), 'text' => __('A credit memo is created.')],
            Alerts::CUSTOMER_NEW => ['label' => __('New customer'), 'text' => __('A customer creates an account.')],
            Alerts::CUSTOMER_MESSAGE => ['label' => __('Customer message'), 'text' => __('A customer writes through the contact form.')],
            Alerts::CUSTOMER_REVIEW => ['label' => __('Product review'), 'text' => __('A customer writes a review that waits for your approval.')],
            Alerts::CUSTOMER_NEWSLETTER => ['label' => __('Newsletter sign-up'), 'text' => __('Someone subscribes to your newsletter.')],
            Alerts::STOCK_OUT => ['label' => __('Out of stock'), 'text' => __('An order takes the last piece of a product.')],
            Alerts::STOCK_LOW => ['label' => __('Low stock'), 'text' => __('After an order, a product is almost sold out.')],
            Alerts::REPORT_DAILY => ['label' => __('Daily summary'), 'text' => __('Paid orders, sales and new customers of the day before.')],
        ];
    }

    /**
     * Alerts by section.
     *
     * @return array<int, array{title: Phrase, events: array<string, array<string, mixed>>}>
     */
    public function getSections(): array
    {
        $titles = ['orders' => __('Orders'), 'customers' => __('Customers'), 'stock' => __('Stock'), 'reports' => __('Reports')];
        $labels = $this->getLabels();
        $sections = [];
        foreach ($titles as $id => $title) {
            $events = array_filter(Alerts::ALL, static fn (array $alert): bool => $alert['section'] === $id);
            foreach ($events as $event => $alert) {
                $events[$event] = $alert + $labels[$event] + ['on' => $this->isOn($event)];
            }
            $sections[] = ['title' => $title, 'events' => $events];
        }

        return $sections;
    }

    /**
     * The Website Health Check card.
     *
     * @return array<string, mixed>
     */
    public function getHealth(): array
    {
        $health = $this->connection->getHealth($this->getWebsiteId());
        $now = $health['monitoring'] ?? [];
        $ready = !empty($health['available']);
        $reason = (string) ($health['reason'] ?? '');
        $on = $ready && !empty($now['enabled']);
        $state = $on ? (string) $now['state'] : 'idle';
        $since = $state === 'down' ? (int) strtotime((string) ($now['down_since'] ?? '')) : 0;

        return [
            'locked' => $reason === 'plan',
            'ready' => $ready,
            'reconnect' => $reason === 'reconnect',
            'note' => match ($reason) {
                'reconnect' => $this->getErrorText('reconnect_required'),
                'address' => $this->getErrorText('monitoring_unavailable'),
                default => '',
            },
            'on' => $on,
            'state' => $state,
            'status' => match ($state) {
                'up' => __('Online'),
                'down' => __('Down'),
                'unknown' => __('First check pending'),
                default => $reason === 'plan' ? __('Not monitored') : __('Monitoring off'),
            },
            // Not the time of the last check: this copy can be some minutes old, which would look like a missed check.
            'ms' => $state === 'up' ? (int) ($now['response_ms'] ?? 0) : 0,
            'down_for' => $since > 0 ? $this->getDuration(time() - $since) : '',
            'checks' => [
                $this->getExpiry('ssl', $ready ? $now : [], 14) + [
                    'icon' => 'lock',
                    'title' => __('SSL certificate expiry'),
                    'text' => __('A reminder 14, 7, 3 and 1 days before your SSL certificate expires, so customers never see a security warning.'),
                ],
                $this->getExpiry('domain', $ready ? $now : [], 30) + [
                    'icon' => 'globe',
                    'title' => __('Domain name expiry'),
                    'text' => __('A reminder 30, 14, 7 and 1 days before your domain name expires.'),
                ],
            ],
        ];
    }

    /**
     * One option.
     *
     * @param string $name
     * @return mixed
     */
    public function getOption(string $name): mixed
    {
        return $this->settings->get($name, $this->getWebsiteId());
    }

    /**
     * Currency of the minimum amount.
     *
     * @return string
     */
    public function getCurrency(): string
    {
        return $this->settings->getConfig('currency/options/base', $this->getWebsiteId());
    }

    /**
     * Order statuses to choose from.
     *
     * @return array<int, array{id: string, name: string, on: bool}>
     */
    public function getStatuses(): array
    {
        $chosen = $this->getOption('statuses');
        $statuses = [];
        foreach ($this->statusCollectionFactory->create()->setOrder('label', 'ASC') as $status) {
            $id = (string) $status->getData('status');
            $statuses[] = ['id' => $id, 'name' => (string) $status->getData('label'), 'on' => in_array($id, $chosen, true)];
        }

        return $statuses;
    }

    /**
     * Phones and computers to choose from.
     *
     * @return array<int, array{id: string, name: string, on: bool}>
     */
    public function getDevices(): array
    {
        $chosen = $this->getOption('devices');

        return array_map(static fn (array $device): array => [
            'id' => (string) $device['id'],
            'name' => (string) $device['name'],
            'on' => in_array($device['id'], $chosen, true),
        ], $this->getAccount()['devices'] ?? []);
    }

    /**
     * One page of the history.
     *
     * @param int|null $perPage
     * @return array{rows: array<int, array<string, mixed>>, page: int, pages: int, total: int, problems: bool}
     */
    public function getHistory(?int $perPage = null): array
    {
        $page = max(1, (int) $this->request->getParam('page'));
        $problems = $this->request->getParam('status') === 'problem';
        $result = $this->queue->getHistory($this->getWebsiteId(), $problems, $perPage ? 1 : $page, $perPage ?? self::PER_PAGE);
        $labels = $this->getLabels();
        $rows = [];
        foreach ($result['rows'] as $row) {
            $rows[] = [
                'id' => (int) $row['notification_id'],
                'title' => (string) $row['title'],
                'icon' => Alerts::ALL[$row['event']]['icon'] ?? ($row['event'] === ManualPush::EVENT ? 'send' : 'bell'),
                'event' => $labels[$row['event']]['label'] ?? ($row['event'] === ManualPush::EVENT ? __('Send a push') : __('Test notification')),
                'status' => in_array($row['status'], [Queue::QUEUED, Queue::SENDING], true) ? 'waiting' : (string) $row['status'],
                'detail' => $this->getDetail($row),
                'date' => $this->formatTime((int) $row['created_at']),
                'can_retry' => $row['status'] === Queue::FAILED && $row['payload'] !== null,
            ];
        }

        return [
            'rows' => $rows,
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
            'total' => $result['total'],
            'problems' => $problems,
        ];
    }

    /**
     * Date in the language and time zone of the admin.
     *
     * @param int $time
     * @param bool $withTime
     * @return string
     */
    public function formatTime(int $time, bool $withTime = true): string
    {
        return $this->timezone->formatDateTime(
            new \DateTime('@' . $time),
            \IntlDateFormatter::MEDIUM,
            $withTime ? \IntlDateFormatter::SHORT : \IntlDateFormatter::NONE
        );
    }

    /**
     * Whole number in the language of the admin.
     *
     * @param int $number
     * @return string
     */
    public function formatNumber(int $number): string
    {
        return (string) (new \NumberFormatter($this->localeResolver->getLocale(), \NumberFormatter::DECIMAL))->format($number);
    }

    /**
     * Result of one-click connect, from the address of the page.
     *
     * @return array{ok: bool, text: Phrase}|null
     */
    public function getResult(): ?array
    {
        $result = (string) $this->request->getParam('pushimo_result');

        return match ($result) {
            '' => null,
            'connected' => ['ok' => true, 'text' => __('Your shop is connected. Send a test notification to see it on your phone.')],
            default => ['ok' => false, 'text' => $this->getErrorText($result)],
        };
    }

    /**
     * Plain sentence for an error or a pause.
     *
     * @param string $code
     * @return Phrase
     */
    public function getErrorText(string $code): Phrase
    {
        return match ($code) {
            'user_key' => __('This is your User Key. It links your phone in the Pushimo app. Paste an API key here: it starts with pak_live_.'),
            'invalid_key' => __('This does not look like a working API key. It starts with pak_live_ and you can copy it from your Pushimo dashboard.'),
            'invalid_api_key', 'api_key_revoked', 'auth' => __('Pushimo does not accept this API key any more. Connect again to resume notifications. Your settings are kept.'),
            'unreadable' => __('The saved key cannot be read, often because the shop was moved to another server. Connect again. Your settings are kept.'),
            'account_suspended', 'suspended' => __('This Pushimo account is locked. Please contact Pushimo support.'),
            'quota_exceeded', 'quota' => __('You have reached the monthly limit of your Pushimo plan. Notifications start again when it resets, or right after an upgrade.'),
            'activation_limit_reached' => __('Your Pushimo plan has no website left. Upgrade it, or disconnect another website in your Pushimo dashboard, then connect again.'),
            'access_denied' => __('The connection was canceled. Nothing was changed.'),
            'invalid_code', 'invalid_token' => __('This connection request has expired. Please click Connect to Pushimo again.'),
            'bad_code' => __('This code has expired, was already used or belongs to another address. Get a new one in your Pushimo dashboard, under Sites & shops.'),
            'rate_limited' => __('Too many attempts. Please wait a minute and try again.'),
            'timeout', 'connection_error' => __('Your server could not reach Pushimo. Check its internet connection or firewall and try again.'),
            'shared_key' => __('This website uses the connection of all your websites. Choose "All Websites" at the top of the page to disconnect.'),
            'event_not_in_plan' => __('Website Health Check needs a paid website plan.'),
            'reconnect_required' => __('Connect this shop again to use Website Health Check. Your settings are kept.'),
            'monitoring_unavailable' => __('Website Health Check works for live shops with a public address only.'),
            'other_address' => __('This shop shares the connection of another address. Connect it on its own to use Website Health Check.'),
            'not_connected' => __('This shop was not connected.'),
            'todo_full' => __('Your TODO list is full. Complete some tasks on your phone, then send it again.'),
            'conflict' => __('This push is already being sent. Wait a moment before you try again.'),
            'too_old' => __('Not sent within 24 hours.'),
            default => __('Pushimo could not complete the request (%1). Please try again.', substr($code, 0, 60)),
        };
    }

    /**
     * SSL certificate or domain name: switch and days left.
     *
     * @param string $key
     * @param array<string, mixed> $now
     * @param int $soon
     * @return array{key: string, on: bool, tone: string, info: Phrase|string, name: string}
     */
    private function getExpiry(string $key, array $now, int $soon): array
    {
        $check = $now[$key] ?? [];
        $days = $check['days_left'] ?? null;
        $date = empty($check['expires_at']) ? '' : $this->formatTime((int) strtotime((string) $check['expires_at']), false);
        [$tone, $info] = match (true) {
            empty($check['enabled']) => ['', ''],
            ($check['status'] ?? '') === 'unsupported' => ['', __('The registry of this domain does not publish its expiry date.')],
            $days === null => ['', __('First check pending')],
            $days < 0 => ['down', __('Expired on %1', $date)],
            default => [$days <= $soon ? 'unknown' : 'up', __('Days left: %1 · %2', (int) $days, $date)],
        };

        return [
            'key' => $key,
            'on' => !empty($check['enabled']),
            'tone' => $tone,
            'info' => $info,
            'name' => $tone === '' ? '' : (string) ($check['name'] ?? ''),
        ];
    }

    /**
     * Is it time to ask for the checks again? One that waits for its first result is looked at after a minute.
     *
     * @return bool
     */
    private function isHealthStale(): bool
    {
        $health = $this->connection->getHealth($this->getWebsiteId());
        $waiting = !empty($health['monitoring']['enabled']) && ($health['monitoring']['state'] ?? '') === 'unknown';

        return time() - (int) ($health['checked'] ?? 0) > ($waiting ? 60 : 600);
    }

    /**
     * How long something lasts.
     *
     * @param int $seconds
     * @return Phrase
     */
    private function getDuration(int $seconds): Phrase
    {
        return $seconds < 7200 ? __('%1 min', max(1, intdiv($seconds, 60))) : __('%1 h', intdiv($seconds, 3600));
    }

    /**
     * Second line of a history row.
     *
     * @param array<string, mixed> $row
     * @return Phrase|string
     */
    private function getDetail(array $row): Phrase|string
    {
        $next = (int) $row['next_attempt'];

        return match (true) {
            $row['status'] === Queue::SENT => match (true) {
                $row['devices'] === null => '',
                (int) $row['devices'] === 0 => __('No phone linked'),
                (int) $row['devices'] === 1 => __('1 device'),
                default => __('%1 devices', (int) $row['devices']),
            },
            $row['status'] === Queue::BLOCKED => '', // The badge says it all.
            $row['status'] !== Queue::QUEUED && $row['status'] !== Queue::SENDING => $this->getErrorText((string) $row['error']),
            $row['error'] !== '' => __('Next try: %1', $this->formatTime($next)),
            (int) $row['merged'] > 0 => __('Summary, sent at the end of the minute or hour'),
            $next > time() => __('Quiet hours, until %1', $this->formatTime($next)),
            default => __('Sending now'),
        };
    }
}
