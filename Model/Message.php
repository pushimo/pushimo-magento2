<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Model;

/**
 * One notification, ready for the queue.
 */
class Message
{
    /**
     * @param string $event One of Alerts::ALL
     * @param int $websiteId
     * @param string $title
     * @param string $text
     * @param string $unique What makes this notification unique, for example "42" for order 42
     * @param string $reference Shown after the title in the history, for example the order number
     */
    public function __construct(
        public readonly string $event,
        public readonly int $websiteId,
        public readonly string $title,
        public readonly string $text,
        public readonly string $unique,
        public readonly string $reference = ''
    ) {
    }

    /**
     * One clean line of plain text: no tags, no control characters, limited length.
     *
     * @param string $text
     * @param int $max
     * @return string
     */
    public static function line(string $text, int $max): string
    {
        // Decode first: an encoded tag must not come back.
        $text = strip_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = trim(preg_replace('/[\s\p{Cc}]+/u', ' ', $text) ?? '');

        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)) . '…' : $text;
    }

    /**
     * Join the parts that are not empty.
     *
     * @param array<string|null> $parts
     * @return string
     */
    public static function join(array $parts): string
    {
        return implode(' · ', array_filter($parts, static fn (?string $part): bool => $part !== null && $part !== ''));
    }
}
