<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Model;

use Magento\Framework\App\DeploymentConfig;
use Pushimo\Client;

/**
 * Addresses on pushimo.com.
 */
class Links
{
    private const PATHS = [
        'connect' => '/connect-site/',
        'code' => '/dashboard/?tab=sites#connect-code',
        'keys' => '/dashboard/?tab=keys',
        'dashboard' => '/dashboard/',
        'user_key' => '/generate-key/',
        'app' => '/app/',
        'docs' => '/docs/',
        'pricing' => '/pricing/#wordpress-plans',
        'support' => '/contact/',
        'desktop' => '/desktop/',
        'chrome' => '/chrome-extension/',
    ];

    /**
     * @param DeploymentConfig $deploymentConfig
     */
    public function __construct(private readonly DeploymentConfig $deploymentConfig)
    {
    }

    /**
     * Page on the website.
     *
     * @param string $name
     * @return string
     */
    public function get(string $name): string
    {
        // "pushimo/website_url" and "pushimo/api_url" in app/etc/env.php exist for local development only.
        return rtrim((string) $this->deploymentConfig->get('pushimo/website_url', 'https://pushimo.com'), '/') . self::PATHS[$name];
    }

    /**
     * Base address of the API.
     *
     * @return string
     */
    public function getApiUrl(): string
    {
        return rtrim((string) $this->deploymentConfig->get('pushimo/api_url', Client::DEFAULT_BASE_URL), '/') . '/';
    }
}
