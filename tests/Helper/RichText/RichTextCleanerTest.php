<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\RichText;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Exception\RichTextRefusedException;
use Silverback\ApiComponentsBundle\Helper\RichText\AttributeValueSanitizer;
use Silverback\ApiComponentsBundle\Helper\RichText\CleanedInput;
use Silverback\ApiComponentsBundle\Helper\RichText\HeadingIdSanitizer;
use Silverback\ApiComponentsBundle\Helper\RichText\RichTextCleaner;

#[CoversClass(RichTextCleaner::class)]
#[CoversClass(HeadingIdSanitizer::class)]
#[CoversClass(AttributeValueSanitizer::class)]
#[CoversClass(CleanedInput::class)]
#[CoversClass(RichTextRefusedException::class)]
final class RichTextCleanerTest extends TestCase
{
    public static function keptValues(): iterable
    {
        foreach ([
            'Fish & chips', 'I <3 you, 1 < 2 > 0', '', '  ', "line\r\nline", '&lt;b&gt;', '/shops/cardiff', 'https://example.com/?a=1&b=2', 'Our data: sales', 'database:x',
            '<p class="lead">a@b.com &amp; 1+1=2, it\'s</p>',
            '<h2>Hours</h2><ul class="list"><li><strong>Mon</strong> <em>9</em></li></ul>',
            '<a href="/shops?a=1&amp;b=2" title="t" target="_blank" rel="nofollow noopener noreferrer" class="button">x</a>',
            '<a href="/a" target="_self" rel="nofollow  external">x</a><a href="/b" target="_parent">x</a><a href="/c" target="_top">x</a>',
            '<p title="t">a</p><ul title="t"><li title="t">b</li></ul><h2 id="a" title="t">c</h2><span title="t">d</span>',
            '<ol start="2" type="a"><li>a</li></ol><ol type="I"><li>b</li></ol><ol type="1"><li>c</li></ol><ol type="A"><li>d</li></ol><ol type="i"><li>e</li></ol>',
            '<a href="/a" rel="opener nofollow">x</a><a target="_blank" rel="opener noopener noreferrer">y</a>',
            '<table title="t"><colgroup span="2" class="c"><col span="10" title="t" /></colgroup><colgroup><col /></colgroup><tbody><tr><td title="t">b</td></tr></tbody></table>',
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
        self::assertEquals(new CleanedInput(['v' => $value], []), (new RichTextCleaner())->clean(['v' => $value]));
    }

    public function test_an_image_keeps_its_safe_attributes(): void
    {
        $input = (new RichTextCleaner())->clean(['v' => '<img src="/a.jpg" alt="A" title="T" width="1" height="2" loading="lazy" class="c">']);

        self::assertEquals(new CleanedInput(['v' => '<img src="/a.jpg" alt="A" title="T" width="1" height="2" loading="lazy" class="c" />'], []), $input);
    }

    public static function imageSources(): iterable
    {
        foreach ([
            'a path' => ['/a.jpg', true],
            'a relative path' => ['images/a.jpg?w=1', true],
            'the API' => ['https://api.example.com/a.jpg', true],
            'the API without a scheme' => ['//API.example.com/a.jpg', true],
            'the front end on its port' => ['http://localhost:3000/a.jpg', true],
            'a configured host' => ['https://cdn.example/a.jpg', true],
            'a configured host with its usual port' => ['https://cdn.example:443/a.jpg', true],
            'a configured international host' => ['https://bücher.example/a.jpg', true],
            'another host' => ['https://evil.example/a.jpg', false],
            'a subdomain of a configured host' => ['https://a.cdn.example/a.jpg', false],
            'a host ending in a configured one' => ['https://evilcdn.example/a.jpg', false],
            'another port' => ['https://cdn.example:8443/a.jpg', false],
            'a configured host as the user name' => ['https://cdn.example@evil.example/a.jpg', false],
            'no scheme' => ['//evil.example/a.jpg', false],
            'three slashes' => ['///evil.example/a.jpg', false],
            'backslashes' => ['\\\\evil.example/a.jpg', false],
            'a slash and a backslash' => ['/\\evil.example/a.jpg', false],
            'a backslash and a slash' => ['\\/evil.example/a.jpg', false],
            'a tab between the slashes' => ['/&#9;/evil.example/a.jpg', false],
            'a line break between the slashes' => ["/\n/evil.example/a.jpg", false],
            'a space before the slashes' => [' //evil.example/a.jpg', false],
            'a control character before the slashes' => ["\x01//evil.example/a.jpg", false],
            'a scheme with no slashes' => ['https:evil.example/a.jpg', false],
            'an http scheme with no slashes' => ['http:evil.example/a.jpg', false],
            'a scheme with one slash' => ['https:/evil.example/a.jpg', false],
            'a scheme with a backslash' => ['https:\\evil.example/a.jpg', false],
            'a file' => ['file:///a.jpg', false],
        ] as $name => $source) {
            yield $name => $source;
        }
    }

    #[DataProvider('imageSources')]
    public function test_an_image_is_kept_only_when_opening_the_draft_contacts_no_unknown_server(string $source, bool $isKept): void
    {
        $cleaner = new RichTextCleaner(['https://api.example.com', 'http://localhost:3000', null, '', 'cdn.example', 'bücher.example']);

        $cleaned = $cleaner->clean(['v' => 'a<img alt=" src=&quot;/ok.jpg&quot; /&gt;" src="' . $source . '" class="c">b<img src="/b.jpg">']);

        self::assertSame($isKept ? 2 : 1, substr_count($cleaned->values['v'], ' src="'), $cleaned->values['v']);
        self::assertStringEndsWith('b<img src="/b.jpg" />', $cleaned->values['v']);
        $isKept || self::assertEquals(new CleanedInput(['v' => 'a<img alt=" src=&#34;/ok.jpg&#34; /&gt;" class="c" />b<img src="/b.jpg" />'], ['v']), $cleaned);
    }

    public function test_only_relative_images_are_kept_when_no_host_is_configured(): void
    {
        self::assertSame(['<img src="/a.jpg" /><img /><img alt="none" />'], (new RichTextCleaner())->clean(['<img src="/a.jpg"><img src="https://example.com/a.jpg"><img alt="none">'])->values);
    }

    public static function changedValues(): iterable
    {
        yield 'a script' => ['a<script>alert(1)</script>b', 'ab'];
        yield 'an event handler' => ['<p onclick="alert(1)">x</p>', '<p>x</p>'];
        yield 'an attribute the module would pass on as a link property' => ['<a href="/ok" to="javascript:alert(1)">x</a>', '<a href="/ok">x</a>'];
        yield 'a script link with a hidden tab' => ['<a href="Java&#9;script:alert(1)">x</a>', '<a>x</a>'];
        yield 'a data link' => ['<a href="data:text/html,x">x</a>', '<a>x</a>'];
        yield 'a data image' => ['a<img alt="a" src="data:image/png;base64,AA">', 'a<img alt="a" />'];
        yield 'a list type outside the module\'s' => ['<ol type="x" start="2"><li>a</li></ol><ol type="ii"><li>b</li></ol><ol type=" a"><li>c</li></ol>', '<ol start="2"><li>a</li></ol><ol><li>b</li></ol><ol><li>c</li></ol>'];
        yield 'a column span that is not a number' => ['<table><colgroup span="x" class="c"><col span="1.5" /><col span="-1" /><col span="" /></colgroup></table>', '<table><colgroup class="c"><col /><col /><col /></colgroup></table>'];
        yield 'a title on a tag that is unwrapped' => ['<article title="t">a</article>', 'a'];
        yield 'a span or type on a tag that does not take it' => ['<ul type="a"><li span="2">a</li></ul>', '<ul><li>a</li></ul>'];
        yield 'a new tab link gains noopener and noreferrer' => ['<a href="/a" target="_blank">x</a>', '<a href="/a" target="_blank" rel="noopener noreferrer">x</a>'];
        yield 'a new tab link keeps its own link types' => ['<a href="/a" rel="nofollow" target="_BLANK">x</a>', '<a href="/a" rel="nofollow noopener noreferrer" target="_BLANK">x</a>'];
        yield 'a new tab link adds only the missing type' => ['<a target="_blank" rel="NoOpener">x</a>', '<a target="_blank" rel="NoOpener noreferrer">x</a>'];
        yield 'a new tab link with an empty rel' => ['<a target="_blank" rel="">x</a>', '<a target="_blank" rel="noopener noreferrer">x</a>'];
        yield 'a new tab link whose title names rel' => ['<a title=" rel=&quot;x&quot;" target="_blank">x</a>', '<a title=" rel=&#34;x&#34;" target="_blank" rel="noopener noreferrer">x</a>'];
        yield 'a new tab link whose title holds rel as a word' => ['<a title="a rel b" rel="nofollow" target="_blank">x</a>', '<a title="a rel b" rel="nofollow noopener noreferrer" target="_blank">x</a>'];
        yield 'a named target' => ['<a href="/a" target="shop">x</a>', '<a href="/a">x</a>'];
        yield 'an empty target' => ['<a href="/a" target="">x</a>', '<a href="/a">x</a>'];
        yield 'a target on an image' => ['<img src="/a.jpg" target="_blank">', '<img src="/a.jpg" />'];
        yield 'an opener link type on a new tab link' => ['<a target="_blank" rel="opener">x</a>', '<a target="_blank" rel="opener noopener noreferrer">x</a>'];
        yield 'an image source that is not allowed' => ['<img alt="A" src="https://example.com/a.jpg" width="1" class="c">', '<img alt="A" width="1" class="c" />'];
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
        self::assertEquals(new CleanedInput(['v' => $expected], ['v']), (new RichTextCleaner())->clean(['v' => $value]));
    }

    public static function headingIds(): iterable
    {
        foreach (['h1', 'h2', 'h3', 'h4', 'h5', 'h6'] as $heading) {
            yield $heading => ['<' . $heading . ' id="opening-hours">Hours</' . $heading . '>'];
        }
        yield 'one letter' => ['<h2 id="A">Hours</h2>'];
        yield 'letters, digits, dashes and underscores' => ['<h2 id="a-B_9">Hours</h2>'];
        yield '64 characters' => ['<h2 id="a' . str_repeat('b', 63) . '">Hours</h2>'];
    }

    #[DataProvider('headingIds')]
    public function test_a_heading_keeps_an_id_the_module_can_link_to(string $value): void
    {
        self::assertEquals(new CleanedInput(['v' => $value], []), (new RichTextCleaner())->clean(['v' => $value]));
    }

    public static function droppedIds(): iterable
    {
        foreach (['h1', 'h2', 'h3', 'h4', 'h5', 'h6'] as $heading) {
            yield 'a leading digit on ' . $heading => ['<' . $heading . ' id="1hours">Hours</' . $heading . '>', '<' . $heading . '>Hours</' . $heading . '>'];
        }
        yield 'a space' => ['<h2 id="opening hours">Hours</h2>', '<h2>Hours</h2>'];
        yield '65 characters' => ['<h2 id="a' . str_repeat('b', 64) . '">Hours</h2>', '<h2>Hours</h2>'];
        yield 'a script link' => ['<h2 id="javascript:alert(1)">Hours</h2>', '<h2>Hours</h2>'];
        yield 'a double quote' => ['<h2 id="a&quot;b">Hours</h2>', '<h2>Hours</h2>'];
        yield 'a single quote' => ['<h2 id="a\'b">Hours</h2>', '<h2>Hours</h2>'];
        yield 'empty' => ['<h2 id="">Hours</h2>', '<h2>Hours</h2>'];
        yield 'a trailing line break' => ['<h2 id="hours&#10;">Hours</h2>', '<h2>Hours</h2>'];
        yield 'a leading dash' => ['<h2 id="-hours">Hours</h2>', '<h2>Hours</h2>'];
        yield 'a valid id on a paragraph' => ['<p id="hours">Hours</p>', '<p>Hours</p>'];
        yield 'a valid id on a link' => ['<a href="/a" id="hours">Hours</a>', '<a href="/a">Hours</a>'];
        yield 'a valid id on a block' => ['<div id="hours">Hours</div>', '<div>Hours</div>'];
    }

    #[DataProvider('droppedIds')]
    public function test_an_id_is_dropped_unless_it_is_a_valid_one_on_a_heading(string $value, string $expected): void
    {
        self::assertEquals(new CleanedInput(['v' => $expected], ['v']), (new RichTextCleaner())->clean(['v' => $value]));
    }

    public static function languagesAndDirections(): iterable
    {
        foreach (['en', 'fr-CA', 'zh-Hant-TW', 'x-klingon', 'i-default', 'EN-gb', 'abcdefgh-12345678'] as $lang) {
            yield 'the language ' . $lang => ['<p lang="' . $lang . '">a</p>'];
        }
        foreach (['ltr', 'rtl', 'auto', 'RTL', 'Auto'] as $dir) {
            yield 'the direction ' . $dir => ['<p dir="' . $dir . '">a</p>'];
        }
        yield 'both on every kind of tag' => ['<a href="/a" lang="cy" dir="ltr">a</a><span lang="ar" dir="rtl">b</span><h2 id="a" lang="he" dir="rtl">c</h2><img src="/a.jpg" lang="en" dir="auto" /><table lang="fr"><tbody><tr><td dir="rtl">d</td></tr></tbody></table><ol type="a" lang="en"><li dir="ltr">e</li></ol><blockquote lang="de"><pre dir="ltr">f</pre></blockquote>'];
    }

    #[DataProvider('languagesAndDirections')]
    public function test_a_tag_keeps_a_valid_language_and_direction(string $value): void
    {
        self::assertEquals(new CleanedInput(['v' => $value], []), (new RichTextCleaner())->clean(['v' => $value]));
    }

    public static function droppedLanguagesAndDirections(): iterable
    {
        foreach (['' => 'empty', 'en_GB' => 'an underscore', '-en' => 'a leading dash', 'en-' => 'a trailing dash', 'abcdefghi' => 'a first part over 8 letters', 'en-abcdefghi' => 'a later part over 8 characters', 'en GB' => 'a space', 'en&#10;' => 'a trailing line break', ' en' => 'a leading space', 'e1' => 'a digit in the first part', 'en--gb' => 'two dashes', 'é' => 'a letter outside ASCII'] as $lang => $name) {
            yield 'a language with ' . $name => ['<p lang="' . $lang . '" class="c" title="t">a</p>', '<p class="c" title="t">a</p>'];
        }
        foreach (['sideways' => 'an unknown word', '' => 'empty', 'rtl ' => 'a trailing space', 'rtl&#10;' => 'a trailing line break'] as $dir => $name) {
            yield 'a direction with ' . $name => ['<p dir="' . $dir . '" class="c" title="t">a</p>', '<p class="c" title="t">a</p>'];
        }
        yield 'an invalid one beside a valid one' => ['<span lang="en_GB" dir="rtl">a</span><span lang="cy" dir="up">b</span>', '<span dir="rtl">a</span><span lang="cy">b</span>'];
        yield 'on a tag that is unwrapped' => ['<article lang="en" dir="rtl">a</article>', 'a'];
    }

    #[DataProvider('droppedLanguagesAndDirections')]
    public function test_an_invalid_language_or_direction_drops_only_that_attribute(string $value, string $expected): void
    {
        self::assertEquals(new CleanedInput(['v' => $expected], ['v']), (new RichTextCleaner())->clean(['v' => $value]));
    }

    public function test_values_are_cleaned_at_any_depth_and_keep_their_types(): void
    {
        $bad = '<b onclick="x">a</b>';

        $input = (new RichTextCleaner())->clean(['title' => 'a', 'fields' => ['n' => 1, 'f' => 1.5, 'no' => false, 'nothing' => null, 'list' => ['a', $bad], 'object' => (object) ['deep' => $bad]]]);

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
        yield 'markup too long to clean whole' => [['a' => '<b>' . str_repeat('a', RichTextCleaner::MAX_MARKUP_LENGTH - 2)], 'a: text with markup can be 500000 bytes at most.'];
        yield 'nesting that would crash PHP' => [['a' => str_repeat('<b>', 160000)], 'a: markup can be nested 200 levels deep at most.'];
        yield 'nesting after a sibling' => [['a' => '<p><i>a</i></p>' . str_repeat('<div>', RichTextCleaner::MAX_NESTING + 1)], 'a: markup can be nested 200 levels deep at most.'];
    }

    #[DataProvider('refusedValues')]
    public function test_a_value_that_cannot_be_made_safe_is_refused(array $values, string $expected): void
    {
        $this->expectException(RichTextRefusedException::class);
        $this->expectExceptionMessage($expected);

        (new RichTextCleaner())->clean($values);
    }

    public function test_an_image_on_any_web_host_is_kept_when_any_host_is_allowed(): void
    {
        $images = '<img src="https://other.example/a.jpg" alt="A"><img src="//other.example/b.jpg"><img src="/c.jpg"><img src="file:///d.jpg" alt="D"><img alt="none">';

        $cleaned = (new RichTextCleaner(['cdn.example']))->clean(['v' => $images, 'n' => ['w' => '<img src="http://other.example/e.jpg">']], '', true);

        self::assertEquals(new CleanedInput(['v' => '<img src="https://other.example/a.jpg" alt="A" /><img src="//other.example/b.jpg" /><img src="/c.jpg" /><img alt="D" /><img alt="none" />', 'n' => ['w' => '<img src="http://other.example/e.jpg" />']], ['v']), $cleaned);
    }

    public static function dataImages(): iterable
    {
        yield 'a PNG' => ['data:image/png;base64,iVBORw0KGgo+/A==', true];
        yield 'a JPEG' => ['data:image/jpeg;base64,/9j/4AAQ', true];
        yield 'a GIF' => ['data:image/gif;base64,R0lGODlh', true];
        yield 'a WebP' => ['data:image/webp;base64,UklGRg=', true];
        yield 'an AVIF' => ['data:image/avif;base64,AAAAHGZ0eXA', true];
        yield 'an SVG' => ['data:image/svg+xml;base64,PHN2Zz4=', false];
        yield 'an SVG as text' => ['data:image/svg+xml,&lt;svg onload=alert(1)&gt;', false];
        yield 'a PNG that is not base64' => ['data:image/png,abc', false];
        yield 'a PNG with no content' => ['data:image/png;base64,', false];
        yield 'a PNG with a character outside base64' => ['data:image/png;base64,AA%3D', false];
        yield 'a PNG with too much padding' => ['data:image/png;base64,AA===', false];
        yield 'a PNG with a parameter' => ['data:image/png;charset=utf-8;base64,AA', false];
        yield 'a PNG with a type in capitals' => ['data:IMAGE/PNG;base64,AA', false];
        yield 'a BMP' => ['data:image/bmp;base64,Qk0=', false];
        yield 'a page' => ['data:text/html;base64,PHA+', false];
        yield 'text' => ['data:text/plain;base64,AA', false];
        yield 'a PNG after another URL' => ['https://example.com/?data:image/png;base64,AA', true];
    }

    #[DataProvider('dataImages')]
    public function test_a_written_data_image_is_kept_only_as_base64_of_a_raster_type(string $source, bool $isKept): void
    {
        $cleaned = (new RichTextCleaner())->clean(['v' => 'a<img src="' . $source . '" alt="A">'], '', true);

        self::assertEquals($isKept ? new CleanedInput(['v' => 'a<img src="' . $source . '" alt="A" />'], []) : new CleanedInput(['v' => 'a<img alt="A" />'], ['v']), $cleaned);
    }

    public function test_a_data_image_is_never_kept_unless_any_image_host_is(): void
    {
        $cleaned = (new RichTextCleaner(['cdn.example']))->clean(['v' => 'a<img src="data:image/png;base64,AA" alt="A">']);

        self::assertEquals(new CleanedInput(['v' => 'a<img alt="A" />'], ['v']), $cleaned);
    }

    public function test_a_data_url_is_never_kept_as_a_link(): void
    {
        $cleaned = (new RichTextCleaner())->clean(['v' => '<a href="data:image/png;base64,AA">x</a>'], '', true);

        self::assertEquals(new CleanedInput(['v' => '<a>x</a>'], ['v']), $cleaned);
    }

    public function test_a_data_image_still_counts_towards_the_markup_limit(): void
    {
        $this->expectException(RichTextRefusedException::class);
        $this->expectExceptionMessage('v: text with markup can be 500000 bytes at most.');

        (new RichTextCleaner())->clean(['v' => '<img src="data:image/png;base64,' . str_repeat('A', RichTextCleaner::MAX_MARKUP_LENGTH) . '">'], '', true);
    }

    public function test_a_refusal_names_the_path_under_the_given_one_and_the_reason_apart(): void
    {
        try {
            (new RichTextCleaner())->clean(['fields' => ['link' => 'javascript:x']], 'related');
            self::fail('The value was not refused.');
        } catch (RichTextRefusedException $exception) {
            self::assertSame('related.fields.link', $exception->path);
            self::assertSame('text cannot start with "javascript:", because a site may use it as a link and the browser would run it. Reword it if it is a sentence.', $exception->reason);
            self::assertSame('related.fields.link: ' . $exception->reason, $exception->getMessage());
        }
    }

    public function test_long_content_is_never_cut(): void
    {
        $markup = '<p>' . str_repeat('a', RichTextCleaner::MAX_MARKUP_LENGTH - 7) . '</p>';
        $flat = str_repeat('<p><b>a</b></p>', 1000);
        $nested = str_repeat('<div>', RichTextCleaner::MAX_NESTING) . str_repeat('</div>', RichTextCleaner::MAX_NESTING);
        $plain = str_repeat('a', RichTextCleaner::MAX_MARKUP_LENGTH + 1);

        self::assertEquals(new CleanedInput([$markup, $flat, $nested, $plain], []), (new RichTextCleaner())->clean([$markup, $flat, $nested, $plain]));
    }
}
