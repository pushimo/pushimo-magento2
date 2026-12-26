<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Controller\Adminhtml\Dashboard;

use Magento\Backend\App\Action\Context;
use Magento\Framework\View\LayoutInterface;
use Pushimo\Notifications\Model\Connection;
use Pushimo\Notifications\Model\ConnectionError;
use Pushimo\Notifications\ViewModel\Dashboard;

/**
 * One switch of the Website Health Check card. Saved only when Pushimo accepts it.
 */
class Health extends AbstractAjax
{
    /**
     * @param Context $context
     * @param Dashboard $view
     * @param LayoutInterface $layout
     * @param Connection $connection
     */
    public function __construct(
        Context $context,
        Dashboard $view,
        LayoutInterface $layout,
        private readonly Connection $connection
    ) {
        parent::__construct($context, $view, $layout);
    }

    /**
     * @inheritdoc
     */
    protected function run(int $websiteId): array
    {
        $check = (string) $this->getRequest()->getParam('check');
        if (!in_array($check, ['enabled', 'ssl', 'domain'], true)) {
            return $this->fail($this->view->getErrorText('invalid_request'));
        }
        try {
            $this->connection->saveHealth($websiteId, [$check => (bool) $this->getRequest()->getParam('on')]);
        } catch (ConnectionError $e) {
            $key = $this->connection->getKey($websiteId);
            if ($key !== null && $e->reason !== 'connection_error') {
                $this->connection->refreshHealth($key); // For example the plan has just ended.
            }

            return $this->fail($this->view->getErrorText($e->reason)) + $this->getParts('health');
        }

        return ['message' => __('Saved')] + $this->getParts('health');
    }
}
