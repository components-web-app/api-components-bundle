<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Utility;

use Cwa\ApiBundle\Utility\TextExcerpt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TextExcerptTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function provideValues(): iterable
    {
        yield 'plain text' => ['Opening hours', 'Opening hours'];
        yield 'blocks are separate words' => ["<h2>Opening hours</h2><p>Monday<br>Tuesday</p>\n\n<p>Closed</p>", 'Opening hours Monday Tuesday Closed'];
        yield 'an inline tag does not split a word' => ['<p><strong>H</strong>ello <a href="/x">the<em>re</em></a></p>', 'Hello there'];
        yield 'entities and hard spaces' => ['<p>Fish&nbsp;&amp; chips &lt;3 &quot;caf&eacute;&quot;</p>', 'Fish & chips <3 "café"'];
        yield 'a less-than sign is not a tag' => ['1 < 2 and 3 > 2', '1 < 2 and 3 > 2'];
        yield 'scripts, styles and comments are not text' => ["<style>p{}</style><script>\nrun()</script><!-- note --><p>Hello</p>", 'Hello'];
        yield 'a sentence that starts with a word and a colon' => ['Note: closed today', 'Note: closed today'];
        yield 'sixty characters are kept whole' => [str_repeat('abcd ', 11) . 'abcde', str_repeat('abcd ', 11) . 'abcde'];
        yield 'longer is cut at a word' => [str_repeat('abcd ', 12) . 'abcde', rtrim(str_repeat('abcd ', 12)) . '…'];
        yield 'no punctuation before the ellipsis' => ['<p>We are open every day of the week except for the holidays, when we close early</p>', 'We are open every day of the week except for the holidays…'];
        yield 'one long word is cut in letters, not bytes' => [str_repeat('é', 61), str_repeat('é', 59) . '…'];
        yield 'empty' => ['', null];
        yield 'markup with no text' => ['<p>&nbsp;</p><img src="/a.png" alt="A">', null];
        yield 'an address' => ['https://example.com/a', null];
        yield 'an email link' => [' MAILTO:a@example.com ', null];
        yield 'a path' => ['/about', null];
        yield 'an anchor' => ['#contact', null];
        yield 'invalid UTF-8' => ["\xff\xfe", null];
    }

    #[DataProvider('provideValues')]
    public function test_an_excerpt_is_the_start_of_the_text_a_reader_sees(string $value, ?string $expected): void
    {
        self::assertSame($expected, TextExcerpt::of($value));
    }
}
