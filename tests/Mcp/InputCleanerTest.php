<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mcp;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Mcp\CleanedInput;
use Silverback\ApiComponentsBundle\Mcp\InputCleaner;
use Silverback\ApiComponentsBundle\Mcp\ToolRefusedException;

#[CoversClass(InputCleaner::class)]
#[CoversClass(CleanedInput::class)]
final class InputCleanerTest extends TestCase
{
    public static function keptValues(): iterable
    {
        foreach ([
            'Fish & chips', 'I <3 you, 1 < 2 > 0', '', '  ', "line\r\nline", '&lt;b&gt;', '/shops/cardiff', 'https://example.com/?a=1&b=2', 'Our data: sales', 'database:x',
            '<p class="lead">a@b.com &amp; 1+1=2, it\'s</p>',
            '<h2>Hours</h2><ul class="list"><li><strong>Mon</strong> <em>9</em></li></ul>',
            '<a href="/shops?a=1&amp;b=2" title="t" target="_blank" rel="nofollow" class="button">x</a>',
            '<a href="#hours">x</a><a href="mailto:a@b.com">x</a><a href="tel:029">x</a><a href="https://example.com/">x</a>',
            '<table><tbody><tr><th scope="row">a</th><td colspan="2" rowspan="3">b</td></tr></tbody></table>',
            '<blockquote><pre>a  b</pre></blockquote>',
        ] as $value) {
            yield json_encode($value) => [$value];
        }
    }

    #[DataProvider('keptValues')]
    public function test_plain_text_and_content_markup_are_stored_unchanged(string $value): void
    {
        self::assertEquals(new CleanedInput(['v' => $value], []), (new InputCleaner())->clean(['v' => $value]));
    }

    public function test_an_image_keeps_its_safe_attributes(): void
    {
        $input = (new InputCleaner())->clean(['v' => '<img src="/a.jpg" alt="A" title="T" width="1" height="2" loading="lazy" class="c">']);

        self::assertEquals(new CleanedInput(['v' => '<img src="/a.jpg" alt="A" title="T" width="1" height="2" loading="lazy" class="c" />'], []), $input);
    }

    public static function changedValues(): iterable
    {
        yield 'a script' => ['a<script>alert(1)</script>b', 'ab'];
        yield 'an event handler' => ['<p onclick="alert(1)">x</p>', '<p>x</p>'];
        yield 'an attribute the module would pass on as a link property' => ['<a href="/ok" to="javascript:alert(1)">x</a>', '<a href="/ok">x</a>'];
        yield 'a script link with a hidden tab' => ['<a href="Java&#9;script:alert(1)">x</a>', '<a>x</a>'];
        yield 'a data link' => ['<a href="data:text/html,x">x</a>', '<a>x</a>'];
        yield 'a data image' => ['<img alt="a" src="data:image/png;base64,AA">', '<img alt="a" />'];
        yield 'styles and ids' => ['<p style="position:fixed" id="__NUXT_DATA__" data-x="1">x</p>', '<p>x</p>'];
        yield 'a frame' => ['a<iframe src="https://example.com"><p>b</p></iframe>', 'a'];
        yield 'a form keeps its text' => ['<form action="/x"><label>Name</label><input name="a"><button>Go</button></form>', 'NameGo'];
        yield 'a video' => ['<video src="/a.mp4" controls></video>a', 'a'];
        yield 'drawing and maths' => ['<svg><script>1</script></svg><math><mi>x</mi></math>a', 'a'];
        yield 'markup hidden by noscript' => ['<noscript><p title="</noscript><img src=x onerror=alert(1)>">', ''];
        yield 'a style sheet' => ['<style>p{}</style>a', 'a'];
        yield 'a comment' => ['a<!-- b -->', 'a'];
        yield 'a tag that never ends' => ['a<b', 'a'];
        yield 'only a tag that never ends' => ['<script', ''];
    }

    #[DataProvider('changedValues')]
    public function test_anything_that_could_run_or_disguise_itself_is_removed_and_reported(string $value, string $expected): void
    {
        self::assertEquals(new CleanedInput(['v' => $expected], ['v']), (new InputCleaner())->clean(['v' => $value]));
    }

    public function test_values_are_cleaned_at_any_depth_and_keep_their_types(): void
    {
        $bad = '<b onclick="x">a</b>';

        $input = (new InputCleaner())->clean(['title' => 'a', 'fields' => ['n' => 1, 'f' => 1.5, 'no' => false, 'nothing' => null, 'list' => ['a', $bad], 'object' => (object) ['deep' => $bad]]]);

        self::assertEquals(['title' => 'a', 'fields' => ['n' => 1, 'f' => 1.5, 'no' => false, 'nothing' => null, 'list' => ['a', '<b>a</b>'], 'object' => (object) ['deep' => '<b>a</b>']]], $input->values);
        self::assertSame(['fields.list.1', 'fields.object.deep'], $input->changed);
    }

    public static function refusedValues(): iterable
    {
        foreach (['javascript:alert(1)' => 'javascript', 'JavaScript:alert(1)' => 'javascript', " \x01\tjava\r\nscript\t:alert(1)" => 'javascript', "\u{FEFF}\u{A0}\u{200B}vbscript:x" => 'vbscript', 'data:text/html,x' => 'data', 'Data: our sales' => 'data', '<script></script>javascript:x' => 'javascript', 'javascript:x//<b>a</b>' => 'javascript'] as $value => $scheme) {
            yield json_encode($value) => [['a' => ['b' => $value]], 'a.b: text cannot start with "' . $scheme . ':"'];
        }
        yield 'a null character' => [['a' => "a\0b"], 'a: the text contains a null character'];
        yield 'invalid UTF-8' => [['a' => "\xFF"], 'a: the text contains a null character or is not valid UTF-8'];
        yield 'markup in a key' => [['a' => ['<b onclick="x">' => 1]], 'a key cannot contain markup.'];
        yield 'a script link in a key' => [['javascript:x' => 1], 'text cannot start with "javascript:"'];
        yield 'markup too long to clean whole' => [['a' => '<b>' . str_repeat('a', InputCleaner::MAX_MARKUP_LENGTH - 2)], 'a: text with markup can be 500000 bytes at most.'];
        yield 'nesting that would crash PHP' => [['a' => str_repeat('<b>', 160000)], 'a: markup can be nested 200 levels deep at most.'];
        yield 'nesting after a sibling' => [['a' => '<p><i>a</i></p>' . str_repeat('<div>', InputCleaner::MAX_NESTING + 1)], 'a: markup can be nested 200 levels deep at most.'];
    }

    #[DataProvider('refusedValues')]
    public function test_a_value_that_cannot_be_made_safe_is_refused(array $values, string $expected): void
    {
        $this->expectException(ToolRefusedException::class);
        $this->expectExceptionMessage($expected);

        (new InputCleaner())->clean($values);
    }

    public function test_long_content_is_never_cut(): void
    {
        $markup = '<p>' . str_repeat('a', InputCleaner::MAX_MARKUP_LENGTH - 7) . '</p>';
        $flat = str_repeat('<p><b>a</b></p>', 1000);
        $nested = str_repeat('<div>', InputCleaner::MAX_NESTING) . str_repeat('</div>', InputCleaner::MAX_NESTING);
        $plain = str_repeat('a', InputCleaner::MAX_MARKUP_LENGTH + 1);

        self::assertEquals(new CleanedInput([$markup, $flat, $nested, $plain], []), (new InputCleaner())->clean([$markup, $flat, $nested, $plain]));
    }
}
