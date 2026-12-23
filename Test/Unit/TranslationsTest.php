<?php
/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 */

declare(strict_types=1);

namespace Pushimo\Notifications\Test\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Every language must have every text, with the same placeholders.
 *
 * @coversNothing
 */
class TranslationsTest extends TestCase
{
    /**
     * @dataProvider languages
     */
    public function testLanguageIsComplete(string $locale): void
    {
        $english = $this->read('en_US');
        $texts = $this->read($locale);

        self::assertSame([], array_values(array_diff(array_keys($english), array_keys($texts))));
        foreach ($texts as $key => $text) {
            preg_match_all('/%\d/', (string) $key, $expected);
            preg_match_all('/%\d/', $text, $actual);
            sort($expected[0]);
            sort($actual[0]);
            self::assertSame($expected[0], $actual[0], (string) $key);
            self::assertNotSame('', $text, (string) $key);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function languages(): array
    {
        return ['French' => ['fr_FR'], 'Spanish' => ['es_ES'], 'German' => ['de_DE'], 'Italian' => ['it_IT']];
    }

    /**
     * @param string $locale
     * @return array<string, string>
     */
    private function read(string $locale): array
    {
        $file = new \SplFileObject(dirname(__DIR__, 2) . '/i18n/' . $locale . '.csv');
        $texts = [];
        while (!$file->eof()) {
            $row = $file->fgetcsv(',', '"', '');
            if (is_array($row) && isset($row[1])) {
                $texts[(string) $row[0]] = (string) $row[1];
            }
        }

        return $texts;
    }
}
