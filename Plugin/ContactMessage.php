<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Plugin;

use Magento\Contact\Model\MailInterface;
use Magento\Framework\DataObject;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Pushimo\Notifications\Model\Alerts;
use Pushimo\Notifications\Model\Message;
use Pushimo\Notifications\Model\Notifier;
use Pushimo\Notifications\Model\Settings;
use Pushimo\Notifications\Model\Text;

/**
 * A customer wrote through the contact form. Magento has no event for it, only the mail service.
 */
class ContactMessage
{
    /**
     * @param Notifier $notifier
     * @param Settings $settings
     * @param Text $text
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Notifier $notifier,
        private readonly Settings $settings,
        private readonly Text $text,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * After the e-mail was sent.
     *
     * @param MailInterface $subject
     * @param mixed $result
     * @param string $replyTo
     * @param array<string, mixed> $variables
     * @return mixed
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterSend(MailInterface $subject, mixed $result, $replyTo, array $variables): mixed
    {
        try {
            $this->push((string) $replyTo, $variables['data'] ?? null);
        } catch (\Throwable $e) {
            $this->logger->error('Pushimo: ' . $e->getMessage(), ['exception' => $e]);
        }

        return $result;
    }

    /**
     * Queue the notification.
     *
     * @param string $email
     * @param mixed $form
     * @return void
     */
    private function push(string $email, mixed $form): void
    {
        $websiteId = (int) $this->storeManager->getStore()->getWebsiteId();
        if (!$this->notifier->wants(Alerts::CUSTOMER_MESSAGE, $websiteId)) {
            return;
        }
        $form = $form instanceof DataObject ? $form : new DataObject();
        $this->notifier->push(new Message(
            Alerts::CUSTOMER_MESSAGE,
            $websiteId,
            $this->text->t($websiteId, 'New customer message'),
            $this->settings->get('customer_details', $websiteId)
                ? Message::line($form->getData('name') . ': ' . $form->getData('comment'), 200)
                : $this->text->t($websiteId, 'It is in the inbox of your contact e-mail address.'),
            hash('sha256', $email . '|' . $form->getData('comment') . '|' . gmdate('Ymd'))
        ));
    }
}
