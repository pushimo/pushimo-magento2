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
use Pushimo\Notifications\ViewModel\Dashboard;

/**
 * Ask Pushimo for the current plan, usage, phones and website checks.
 */
class Refresh extends AbstractAjax
{
    public const ADMIN_RESOURCE = 'Pushimo_Notifications::view';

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
        $key = $this->connection->getKey($websiteId);
        $answer = [];
        if ($key !== null) {
            try {
                $this->connection->refresh($key);
                $this->connection->refreshHealth($key);
            } catch (PushimoException $e) {
                $answer = $this->fail($this->view->getErrorText($e->errorCode));
            }
        }

        return $answer + $this->getParts('badge', 'status', 'setup', 'connection', 'health');
    }
}
