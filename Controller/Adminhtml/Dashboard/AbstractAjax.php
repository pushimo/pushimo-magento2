<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Controller\Adminhtml\Dashboard;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Block\Template;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Phrase;
use Magento\Framework\View\LayoutInterface;
use Pushimo\Notifications\Model\ConnectionError;
use Pushimo\Notifications\ViewModel\Dashboard;

/**
 * Buttons and switches of the Pushimo screen. Magento has checked the user, the permission and the form key.
 */
abstract class AbstractAjax extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = Dashboard::EDIT;

    /**
     * @param Context $context
     * @param Dashboard $view
     * @param LayoutInterface $layout
     */
    public function __construct(
        Context $context,
        protected readonly Dashboard $view,
        private readonly LayoutInterface $layout
    ) {
        parent::__construct($context);
    }

    /**
     * Do the work and answer with JSON.
     *
     * @return Json
     */
    public function execute(): Json
    {
        try {
            $answer = $this->run($this->view->getWebsiteId());
        } catch (ConnectionError $e) {
            $answer = $this->fail($this->view->getErrorText($e->reason));
        }
        /** @var Json $json */
        $json = $this->resultFactory->create(ResultFactory::TYPE_JSON);

        return $json->setData($answer + ['ok' => true]);
    }

    /**
     * The work.
     *
     * @param int $websiteId
     * @return array<string, mixed>
     * @throws ConnectionError
     */
    abstract protected function run(int $websiteId): array;

    /**
     * Answer for something that did not work.
     *
     * @param Phrase $message
     * @return array<string, mixed>
     */
    protected function fail(Phrase $message): array
    {
        return ['ok' => false, 'message' => $message];
    }

    /**
     * Parts of the screen that changed.
     *
     * @param string ...$names
     * @return array{parts: array<string, string>}
     */
    protected function getParts(string ...$names): array
    {
        $parts = [];
        foreach ($names as $name) {
            /** @var Template $block */
            $block = $this->layout->createBlock(Template::class, '', ['data' => ['view_model' => $this->view]]);
            $parts[$name] = $block->setTemplate("Pushimo_Notifications::$name.phtml")->toHtml();
        }

        return ['parts' => $parts];
    }
}
