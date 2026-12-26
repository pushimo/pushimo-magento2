<p align="center"><img src="docs/images/overview.png" alt="Pushimo in the Magento 2 admin" width="860"></p>

# Pushimo for Magento 2

Get a push notification on your phone for each new order, failed checkout, customer message and low stock.

The official [Pushimo](https://pushimo.com) module. Free, open source, nothing added to your store's pages.

## What you need

- Magento Open Source or Adobe Commerce 2.4.6 to 2.4.9
- PHP 8.1 or newer
- Composer and command line access to your server
- A free [Pushimo account](https://pushimo.com/signup/) and the [Pushimo app](https://pushimo.com/app/) on your phone

## Install

In the folder of your store:

```bash
composer require pushimo/pushimo-magento2
bin/magento module:enable Pushimo_Notifications
bin/magento setup:upgrade
```

If your store runs in production mode, also run:

```bash
bin/magento setup:di:compile
bin/magento setup:static-content:deploy
```

## Connect your store

1. In your admin, open **Stores > Settings > Pushimo Notifications**.
2. Click **Connect to Pushimo**. Log in or sign up on pushimo.com and click **Connect shop**. You are back in your store.
3. Click **Send test notification**. Your phone rings.

<img src="docs/images/connect.png" alt="The Connect to Pushimo screen in Magento 2" width="860">

If your phone is not linked yet, the screen shows the three steps to do it.

You can also connect with a one-time code from your [Pushimo dashboard](https://pushimo.com/dashboard/?tab=sites) or with an API key: open **Connect with a code or an API key**.

## Choose your alerts

Open **Notifications**. Every switch is saved at once.

<img src="docs/images/notifications.png" alt="The order alerts of the Magento 2 module" width="860">

| Alert | On at first | Options |
| --- | --- | --- |
| New order | Yes | Minimum amount |
| Failed checkout | Yes | |
| Order status change | Yes | Choose the statuses |
| Refund | Yes | |
| New customer | Yes | |
| Customer message (contact form) | Yes | |
| Product review | Yes | |
| Newsletter sign-up | No | |
| Out of stock | Yes | |
| Low stock | Yes | Your own level |
| Daily summary | No | Hour |

In **Settings** you choose which devices receive them, set quiet hours, and decide if customer names are shown. They are hidden at first.

### Website Health Check

With a paid [website plan](https://pushimo.com/pricing/#wordpress-plans), Pushimo opens your store from outside every 5 minutes. You get an alert when it goes down and another when it is back, plus reminders before your SSL certificate and domain name expire. These alerts are not counted in your monthly notifications. Turn it on at the top of **Notifications**.

## Good to know

- **Your customers never wait.** The order is confirmed first, the notification leaves after it.
- **Page caches do not matter.** Notifications start from the order itself, on the server, not from a page.
- **Online payments:** the alert comes once the payment is in. An abandoned payment is not announced as an order.
- **No doubles.** Each event is stored once, and Pushimo refuses a second copy.
- **Bulk changes are grouped.** Change 200 orders at once and you get 5 alerts and one summary, not 200. New orders are never grouped.
- **If Pushimo cannot be reached**, the module tries again for up to 24 hours. **History** shows what was sent and lets you send a failed alert again.
- **Stock alerts** follow your orders and use the salable quantity of all your sources (MSI). "Notify for Quantity Below" set on a product comes before your own level.
- **Several websites:** choose one at the top of the page to give it its own settings or its own account.
- **Send a push:** write your own notification in the module, choose the phones and send it, or send it as a TODO that stays on top until you complete it.
- **Languages:** English, French, Spanish, Italian and German. Notifications use the language of each website.

## Privacy and security

- The API key is encrypted with your store's own encryption key.
- Customer names, e-mails and messages are not sent unless you turn on **Show customer details**.
- Two permissions in **System > User Roles**: see the screen, and change settings.
- Found a security problem? See [SECURITY.md](SECURITY.md).

## Questions

**Do I need cron?** Magento itself needs its cron, so yours is most likely running. The module uses it for retries, quiet hours and the daily summary. With PHP-FPM or LiteSpeed, new alerts leave right after the order, without waiting for cron. The screen warns you when cron has stopped.

**Do I need RabbitMQ or a queue consumer?** No.

**I moved my store and it says "Paused".** The key cannot be read with another encryption key. Click **Connect again**. Your settings are kept.

**How do I remove it?**

```bash
bin/magento module:uninstall --remove-data Pushimo_Notifications
```

This removes the settings, the history and, with one-click connect, the store's API key.

**Something else?** [Write to us](https://pushimo.com/contact/).

## For developers

Events only add a row to the table `pushimo_notification`. Sending runs after the response or in the cron job `pushimo_send`, through the official [PHP SDK](https://github.com/pushimo/pushimo-php). No core class is replaced. See [CONTRIBUTING.md](CONTRIBUTING.md).

## License

[Academic Free License 3.0](LICENSE.md)
