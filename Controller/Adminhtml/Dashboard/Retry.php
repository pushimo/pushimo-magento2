<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Controller\Adminhtml\Dashboard;

use Magento\Backend\App\Action\Context;
use Magento\Framework\View\LayoutInterface;
use Pushimo\Notifications\Model\Deferred;
use Pushimo\Notifications\Model\Queue;
use Pushimo\Notifications\ViewModel\Dashboard;

/**
 * Send a failed notification again.
 */
class Retry extends AbstractAjax
{
    /**
     * @param Context $context
     * @param Dashboard $view
     * @param LayoutInterface $layout
     * @param Queue $queue
     * @param Deferred $deferred
     */
    public function __construct(
        Context $context,
        Dashboard $view,
        LayoutInterface $layout,
        private readonly Queue $queue,
        private readonly Deferred $deferred
    ) {
        parent::__construct($context, $view, $layout);
    }

    /**
     * @inheritdoc
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    protected function run(int $websiteId): array
    {
        $this->queue->sendAgain((int) $this->getRequest()->getParam('id'));
        $this->deferred->schedule();

        return ['message' => __('Sending again.')] + $this->getParts('history');
    }
}
