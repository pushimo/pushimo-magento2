# Contributing

Bug reports and pull requests are welcome.

1. Clone this repository to `app/code/Pushimo/Notifications` of a **test** store in developer mode, and run `composer require pushimo/pushimo-php` there.
2. Make your change.
3. Run the unit tests and the coding standard from the folder of the store:

```bash
vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist app/code/Pushimo/Notifications/Test/Unit
vendor/bin/phpcs --standard=Magento2 --severity=9 app/code/Pushimo/Notifications
```

## Rules

- Every text goes through `__()` (admin) or `Text::t()` (notifications) and is added to the files in `i18n/`. A test checks that every language is complete.
- Escape every value in the templates.
- An observer only queues a notification. It never calls the API.
- An error in the module must never stop an order.

## Release

1. Change the version in `Model/Connection.php` and add it to `CHANGELOG.md`.
2. Publish a GitHub release with a tag such as `v1.0.1`. Packagist picks it up.
