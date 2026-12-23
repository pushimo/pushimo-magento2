<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Model;

use Magento\Framework\File\Csv;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Module\Dir;

/**
 * Notification texts use the main language of the website, whatever language the customer is browsing in.
 */
class Text
{
    /** @var array<string, array<string, string>> */
    private array $dictionaries = [];

    /**
     * @param Settings $settings
     * @param ResolverInterface $localeResolver
     * @param Dir $moduleDir
     * @param Csv $csv
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly ResolverInterface $localeResolver,
        private readonly Dir $moduleDir,
        private readonly Csv $csv
    ) {
    }

    /**
     * Translate for the owner of a website. %1, %2… are replaced by the arguments.
     *
     * @param int $websiteId
     * @param string $text
     * @param string|int ...$arguments
     * @return string
     */
    public function t(int $websiteId, string $text, string|int ...$arguments): string
    {
        $locale = $this->getLocale($websiteId);
        $translated = $this->getDictionary($locale)[$text] ?? null;
        if ($translated === null && $locale === $this->localeResolver->getLocale()) {
            // A language pack or a theme may know it.
            // phpcs:ignore Magento2.Translation.ConstantUsage
            return (string) __($text, ...$arguments);
        }
        $replace = [];
        foreach (array_values($arguments) as $i => $argument) {
            $replace['%' . ($i + 1)] = (string) $argument;
        }

        return strtr($translated ?? $text, $replace);
    }

    /**
     * Amount in the format of the website's language.
     *
     * @param int $websiteId
     * @param float $amount
     * @param string $currency
     * @return string
     */
    public function price(int $websiteId, float $amount, string $currency): string
    {
        $price = (new \NumberFormatter($this->getLocale($websiteId), \NumberFormatter::CURRENCY))->formatCurrency($amount, $currency);

        return $price === false ? number_format($amount, 2, '.', ' ') . ' ' . $currency : $price;
    }

    /**
     * Main language of the website.
     *
     * @param int $websiteId
     * @return string
     */
    private function getLocale(int $websiteId): string
    {
        return $this->settings->getConfig($this->localeResolver->getDefaultLocalePath(), $websiteId) ?: 'en_US';
    }

    /**
     * The module's own translation file for a language. Canadian French uses the French file.
     *
     * @param string $locale
     * @return array<string, string>
     */
    private function getDictionary(string $locale): array
    {
        if (!isset($this->dictionaries[$locale])) {
            $dir = $this->moduleDir->getDir('Pushimo_Notifications') . '/i18n/';
            $files = ['fr' => 'fr_FR', 'es' => 'es_ES', 'de' => 'de_DE', 'it' => 'it_IT'];
            $file = $files[substr($locale, 0, 2)] ?? null;
            $this->dictionaries[$locale] = $file === null ? [] : $this->csv->getDataPairs($dir . $file . '.csv');
        }

        return $this->dictionaries[$locale];
    }
}
