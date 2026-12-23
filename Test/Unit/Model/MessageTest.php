<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Test\Unit\Model;

use PHPUnit\Framework\TestCase;
use Pushimo\Notifications\Model\Message;

/**
 * @covers \Pushimo\Notifications\Model\Message
 */
class MessageTest extends TestCase
{
    public function testLineIsPlainText(): void
    {
        self::assertSame('Hello world', Message::line(" <b>Hello</b>\r\n\tworld ", 50));
        self::assertSame('alert(1)', Message::line('&lt;script&gt;alert(1)&lt;/script&gt;', 50));
        self::assertSame('Oak & Olive', Message::line('Oak &amp; Olive', 50));
    }

    public function testLongLineIsCut(): void
    {
        self::assertSame('Éléph…', Message::line('Éléphants', 6));
        self::assertSame(6, mb_strlen(Message::line('Éléphants', 6)));
    }

    public function testJoinSkipsEmptyParts(): void
    {
        self::assertSame('#42 · 2 items', Message::join(['#42', null, '', '2 items']));
    }
}
