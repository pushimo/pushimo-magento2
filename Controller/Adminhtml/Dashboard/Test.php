<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Controller\Adminhtml\Dashboard;

use Magento\Backend\App\Action\Context;
use Magento\Framework\View\LayoutInterface;
use Pushimo\Exception\PushimoException;
use Pushimo\Notifications\Model\Connection;
use Pushimo\Notifications\Model\Message;
use Pushimo\Notifications\Model\Queue;
use Pushimo\Notifications\Model\Settings;
use Pushimo\Notifications\ViewModel\Dashboard;

/**
 * Send a test notification now, and say what happened.
 */
class Test extends AbstractAjax
{
    /**
     * @param Context $context
     * @param Dashboard $view
     * @param LayoutInterface $layout
     * @param Connection $connection
     * @param Settings $settings
     * @param Queue $queue
     */
    public function __construct(
        Context $context,
        Dashboard $view,
        LayoutInterface $layout,
        private readonly Connection $connection,
        private readonly Settings $settings,
        private readonly Queue $queue
    ) {
        parent::__construct($context, $view, $layout);
    }

    /**
     * @inheritdoc
     */
    protected function run(int $websiteId): array
    {
        $key = $this->connection->getKey($websiteId);
        if ($key === null) {
            return $this->fail($this->view->getErrorText($this->connection->isConnected($websiteId) ? 'unreadable' : 'not_connected'));
        }
        $source = $this->settings->getSource($websiteId);
        $title = Message::line((string) __('Test from %1', $source), 250);
        $row = ['website_id' => $websiteId, 'event' => 'test', 'title' => $title, 'unique_key' => bin2hex(random_bytes(20))];
        try {
            $sent = $this->connection->getClient($key)->send(array_filter([
                'source' => $source,
                'title' => $title,
                'message' => (string) __('Your shop is connected. New orders will appear here.'),
                'priority' => 'high',
                'metadata' => ['event' => 'test', 'platform' => 'magento'],
                'devices' => $this->settings->get('devices', $websiteId),
            ]));
        } catch (PushimoException $e) {
            $this->connection->noteError($key, $e);
            $this->queue->add($row + ['status' => Queue::FAILED, 'error' => substr($e->errorCode, 0, 60)]);

            return $this->fail($this->view->getErrorText($e->errorCode)) + $this->getParts('badge', 'status', 'setup', 'connection', 'recent', 'history');
        }
        $this->connection->noteSuccess($key, $sent->quota?->limit, $sent->quota?->remaining);
        $this->queue->add($row + ['status' => Queue::SENT, 'devices' => $sent->devices]);

        return ($sent->devices === 0
            ? $this->fail(__('Pushimo works, but no phone is linked yet. Install the Pushimo app and enter your User Key in it.')) + ['tone' => 'warning']
            : ['message' => __('Test sent. It should be on your phone now.')]
        ) + $this->getParts('badge', 'status', 'setup', 'connection', 'recent', 'history');
    }
}
