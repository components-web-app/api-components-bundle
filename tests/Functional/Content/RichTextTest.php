<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Content;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\JsonTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\SiteTrait;

final class RichTextTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use JsonTrait;
    use SiteTrait;

    public static function cleanedValues(): iterable
    {
        yield 'a script' => ['<p>a</p><script>alert(1)</script><p>b</p>', '<p>a</p><p>b</p>'];
        yield 'an error handler' => ['<p>a<img src="/a.jpg" onerror="alert(1)"></p>', '<p>a<img src="/a.jpg" /></p>'];
        yield 'a script link' => ['<p><a href="javascript:alert(1)">a</a></p>', '<p><a>a</a></p>'];
        yield 'an id the module cannot link to' => ['<h2 id="1 hours">Hours</h2><p id="hours">a</p>', '<h2>Hours</h2><p>a</p>'];
        yield 'styles and frames' => ['<p style="position:fixed">a</p><iframe src="https://example.com"></iframe>', '<p>a</p>'];
        yield 'a new tab link without noopener and noreferrer' => ['<p><a href="/a" target="_blank" rel="nofollow">a</a></p>', '<p><a href="/a" target="_blank" rel="nofollow noopener noreferrer">a</a></p>'];
        yield 'a named target' => ['<p><a href="/a" target="shop">a</a></p>', '<p><a href="/a">a</a></p>'];
        yield 'an SVG data image' => ['<p>a<img src="data:image/svg+xml;base64,PHN2Zz4=" alt="A" /></p>', '<p>a<img alt="A" /></p>'];
        yield 'a data image that is not base64' => ['<p>a<img src="data:image/png,abc" /></p>', '<p>a<img /></p>'];
        yield 'a list type outside the module\'s' => ['<ol type="x"><li>a</li></ol>', '<ol><li>a</li></ol>'];
        yield 'a language or direction outside the module\'s' => ['<p lang="en_GB" dir="sideways" title="t">a</p>', '<p title="t">a</p>'];
        yield 'a column span that is not a number' => ['<table><colgroup span="x"><col span="2" /></colgroup></table>', '<table><colgroup><col span="2" /></colgroup></table>'];
    }

    public static function keptValues(): iterable
    {
        yield 'rich text' => ['<h2>Hours</h2><p>Open <strong>daily</strong>, see <a href="https://example.com/hours" target="_blank" rel="noopener noreferrer">hours</a>.</p><ul><li>Mon</li><li><em>Tue</em></li></ul><ol start="2"><li>a</li></ol>'];
        yield 'a title on any tag' => ['<p title="Opening">a</p><ul title="Days"><li title="Monday">Mon</li></ul>'];
        yield 'a list type' => ['<ol type="a" start="3"><li>c</li></ol>'];
        yield 'an opener link type' => ['<p><a href="/a" target="_blank" rel="opener noopener noreferrer">a</a></p>'];
        yield 'table columns' => ['<table><colgroup span="2"><col span="1" /></colgroup><tbody><tr><td>a</td><td>b</td></tr></tbody></table>'];
        yield 'a base64 PNG image' => ['<p><img src="data:image/png;base64,iVBORw0KGgo+/A==" alt="A" /></p>'];
        yield 'headings with ids' => ['<h1 id="top">A</h1><h2 id="opening-hours">B</h2><h3 id="a_1">C</h3><h4 id="d">D</h4><h5 id="e">E</h5><h6 id="f">F</h6>'];
        yield 'an image on another host' => ['<p><img src="https://images.example/a.jpg" alt="A" /></p>'];
        yield 'a language and direction' => ['<p lang="ar" dir="rtl">a</p><p lang="zh-Hant-TW" dir="AUTO">b</p>'];
        yield 'plain text' => ["Fish & chips, 1 < 2 > 0, I <3 it, &amp;\r\n  spaced  "];
    }

    #[DataProvider('cleanedValues')]
    public function test_a_component_post_stores_rich_text_cleaned(string $value, string $expected): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);

        self::requestJsonLd($client, 'POST', '/component/dummy_html_contents', ['html' => $value]);

        self::assertResponseStatusCodeSame(201);
        self::assertJsonNodeSame('html', $expected);
        self::assertSame($expected, self::storedHtml(self::jsonNode('@id')));
    }

    #[DataProvider('cleanedValues')]
    public function test_a_component_patch_stores_rich_text_cleaned(string $value, string $expected): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $iri = self::htmlContent();

        self::requestJsonLd($client, 'PATCH', $iri, ['html' => $value]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($expected, self::storedHtml($iri));
    }

    #[DataProvider('cleanedValues')]
    public function test_a_page_data_write_stores_rich_text_cleaned(string $value, string $expected): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $page = self::newPage('template', true);
        self::persistAndFlush($page);

        self::requestJsonLd($client, 'POST', '/page_data/page_datas', ['page' => self::iriOf($page), 'title' => $value]);
        self::assertResponseStatusCodeSame(201);
        $iri = self::jsonNode('@id');
        self::requestJsonLd($client, 'PATCH', $iri, ['metaDescription' => $value]);

        self::assertResponseStatusCodeSame(200);
        $pageData = self::findByIri($iri);
        self::assertInstanceOf(PageData::class, $pageData);
        self::assertSame([$expected, $expected], [$pageData->getTitle(), $pageData->getMetaDescription()]);
    }

    #[DataProvider('keptValues')]
    public function test_rich_text_and_plain_text_are_stored_as_sent(string $value): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $iri = self::htmlContent();

        self::requestJsonLd($client, 'POST', '/component/dummy_html_contents', ['html' => $value]);
        self::assertResponseStatusCodeSame(201);
        $created = self::jsonNode('@id');
        self::requestJsonLd($client, 'PATCH', $iri, ['html' => $value]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([$value, $value], [self::storedHtml($created), self::storedHtml($iri)]);
    }

    public function test_a_value_that_cannot_be_made_safe_is_refused_on_its_field(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $iri = self::htmlContent();

        self::requestJsonLd($client, 'PATCH', $iri, ['html' => 'javascript:alert(1)']);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', 'html');
        self::assertJsonNodeSame('violations[0].message', 'text cannot start with "javascript:", because a site may use it as a link and the browser would run it. Reword it if it is a sentence.');
        self::assertNull(self::storedHtml($iri));
    }

    private static function htmlContent(): string
    {
        $component = new DummyHtmlContent();
        self::persistAndFlush($component);

        return self::iriOf($component);
    }

    private static function storedHtml(string $iri): ?string
    {
        $component = self::findByIri($iri);
        self::assertInstanceOf(DummyHtmlContent::class, $component);

        return $component->html;
    }
}
