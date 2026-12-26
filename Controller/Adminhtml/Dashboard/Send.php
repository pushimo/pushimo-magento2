<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Controller\Adminhtml\Dashboard;

use Magento\Backend\App\Action\Context;
use Magento\Framework\View\LayoutInterface;
use Pushimo\Notifications\Model\ManualPush;
use Pushimo\Notifications\ViewModel\Dashboard;

/**
 * "Send a push".
 */
class Send extends AbstractAjax
{
    /**
     * @param Context $context
     * @param Dashboard $view
     * @param LayoutInterface $layout
     * @param ManualPush $push
     */
    public function __construct(
        Context $context,
        Dashboard $view,
        LayoutInterface $layout,
        private readonly ManualPush $push
    ) {
        parent::__construct($context, $view, $layout);
    }

    /**
     * @inheritdoc
     */
    protected function run(int $websiteId): array
    {
        // Everything is checked again there: this text comes from a form.
        $form = $this->getRequest()->getPostValue('push');
        $result = $this->push->send(is_array($form) ? $form : [], $websiteId, $this->view->getUserId());
        $error = $result['error'] ?? '';

        return [
            'ok' => $result['ok'],
            'text' => $result['text'] ?? match ($error) {
                'rate_limited' => __('Too many pushes in a short time. Wait a minute, then try again.'),
                'timeout' => __('Pushimo did not answer in time. Send it again: the same push is never delivered twice.'),
                default => $this->view->getErrorText($error),
            },
            'plans' => $error === 'quota_exceeded',
            // A new form after a push that was accepted; the same one again after a failure.
            'next' => $result['ok'] ? array_diff_key($this->view->getPush(), ['phones' => true]) : null,
        ] + $this->getParts('badge', 'status', 'setup', 'connection', 'recent', 'history');
    }
}
