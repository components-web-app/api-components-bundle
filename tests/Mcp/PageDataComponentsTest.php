<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Mcp;

use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Helper\SubRequest\SubRequestKernel;
use Cwa\ApiBundle\Mcp\ContentApi;
use Cwa\ApiBundle\Mcp\PageDataComponents;
use Cwa\ApiBundle\Mcp\PageDataTypes;
use Cwa\ApiBundle\Mcp\ToolResponse;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\AnnouncementPageData;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyImageComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageDataWithComponent;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[CoversClass(PageDataComponents::class)]
#[CoversClass(PageDataTypes::class)]
final class PageDataComponentsTest extends ContentToolsTestCase
{
    /**
     * @var list<Request>
     */
    private array $sent = [];

    public function test_a_place_is_an_empty_property_of_hidden_page_data_that_accepts_the_type(): void
    {
        $iri = $this->iri($this->announcement());
        $components = $this->pageDataComponents(static fn (): Response => new Response());

        $components->assertPlace($iri, 'text', DummyPublishableComponent::class, 'DummyPublishableComponent');

        self::assertRefused(422, '"strapline" is not a component property of AnnouncementPageData.', static fn () => $components->assertPlace($iri, 'strapline', DummyPublishableComponent::class, 'DummyPublishableComponent'));
        self::assertRefused(422, 'text does not accept DummyImageComponent. It accepts DummyPublishableComponent.', static fn () => $components->assertPlace($iri, 'text', DummyImageComponent::class, 'DummyImageComponent'));
        self::assertSame([], $this->sent);
    }

    public function test_a_component_with_no_drafts_is_refused(): void
    {
        $pageData = new PageDataWithComponent();
        $pageData->page = $this->template();
        $iri = $this->iri($this->persist($pageData));
        $this->entityManager->flush();

        self::assertRefused(409, 'DummyComponent has no drafts', fn () => $this->pageDataComponents(static fn (): Response => new Response())->assertPlace($iri, 'component', DummyComponent::class, 'DummyComponent'));
    }

    public function test_page_data_visitors_see_is_refused_unless_the_assistant_may_change_it(): void
    {
        $pageData = new PageDataWithComponent();
        $pageData->page = $this->template();
        $this->routeTo($pageData, new \DateTimeImmutable('-1 day'));
        $iri = $this->iri($this->persist($pageData));
        $this->entityManager->flush();
        $place = fn () => $this->pageDataComponents(static fn (): Response => new Response())->assertPlace($iri, 'publishableComponent', DummyPublishableComponent::class, 'DummyPublishableComponent');

        self::assertRefused(409, 'Visitors can see this page data, now or on a scheduled date. An admin has to add the component in the CMS.', $place);
        $this->isLive = true;
        $place();
    }

    public function test_a_component_is_linked_with_the_version_its_property_was_read_at(): void
    {
        $iri = $this->iri($this->announcement());

        $answer = $this->pageDataComponents(static fn (): Response => new JsonResponse([]))->link($iri, 'text', new ToolResponse(new JsonResponse(['@id' => '/draft'])));

        self::assertSame(['PATCH', '"1"', '{"text":"/draft"}'], [$this->sent[0]->getMethod(), $this->sent[0]->headers->get('If-Match'), str_replace('\\/', '/', $this->sent[0]->getContent())]);
        self::assertSame(['@id' => '/draft'], json_decode($answer->response->getContent(), true));
        self::assertSame([\sprintf('It is a draft in text of %s. An admin has to publish it.', $iri)], $answer->notes);
    }

    public function test_a_lost_race_is_tried_three_times_and_then_reported(): void
    {
        $iri = $this->iri($this->announcement());
        $status = 412;
        $components = $this->pageDataComponents(static function () use (&$status): never {
            throw new HttpException($status, 'It changed.');
        });

        self::assertRefused(412, \sprintf('The component was saved as the draft /draft, but text of %s does not hold it: It changed. An admin can remove the draft in the CMS.', $iri), static fn () => $components->link($iri, 'text', new ToolResponse(new JsonResponse(['@id' => '/draft']))));
        self::assertCount(3, $this->sent);
        $this->sent = [];
        $status = 422;
        self::assertRefused(422, 'The component was saved as the draft /draft', static fn () => $components->link($iri, 'text', new ToolResponse(new JsonResponse(['@id' => '/draft']))));
        self::assertCount(1, $this->sent);
    }

    public function test_a_link_the_site_fails_to_save_is_logged_and_names_the_draft(): void
    {
        $iri = $this->iri($this->announcement());
        $exception = new \RuntimeException('Secret');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('A component created by an assistant could not be linked to its page data.', ['exception' => $exception]);

        self::assertRefused(500, 'does not hold it: the site failed to save the link. An admin', fn () => $this->pageDataComponents(static fn () => throw $exception, $logger)->link($iri, 'text', new ToolResponse(new JsonResponse(['@id' => '/draft']))));
    }

    public function test_the_types_are_described_with_no_fields_as_an_object(): void
    {
        $announcement = $this->announcement();

        $description = $this->pageDataTypes()->describe();

        $types = array_column($description['types'], null, 'type');
        self::assertEquals([
            'type' => 'AnnouncementPageData',
            'routePrefix' => '/announcements',
            'templates' => [['@id' => $this->iri($announcement->page), 'reference' => 'template', 'title' => 'Entries']],
            'fields' => (object) ['internalCode' => 'string', 'strapline' => 'string'],
            'components' => (object) ['picture' => [], 'text' => ['DummyPublishableComponent']],
            'example' => $this->iri($announcement),
        ], $types['AnnouncementPageData']);
        self::assertNull($types['PageDataWithComponent']['routePrefix']);
        self::assertNull($types['PageDataWithComponent']['example']);
        self::assertSame('{}', json_encode($types['PageDataWithComponent']['fields']));
        self::assertSame(['DummyComponent', 'DummyPublishableComponent'], array_keys($description['componentTypes']));
        self::assertSame([false, true], array_column($description['componentTypes'], 'drafts'));
    }

    public function test_the_types_and_templates_are_not_named_to_a_caller_who_may_not_edit_drafts(): void
    {
        $this->isGranted = false;

        self::assertRefused(403, 'You may not edit drafts on this site.', fn () => $this->pageDataTypes()->describe());
        self::assertRefused(403, 'You may not edit drafts on this site.', fn () => $this->pageDataTypes()->template(AnnouncementPageData::class, 'X', null));
    }

    public function test_a_template_is_checked_when_given_and_found_when_not(): void
    {
        $types = $this->pageDataTypes();
        self::assertRefused(422, 'template: no template is known for X.', static fn () => $types->template(AnnouncementPageData::class, 'X', null));
        $first = $this->iri($this->announcement()->page);
        $ordinary = $this->template('ordinary', false);
        $this->entityManager->flush();

        self::assertSame($first, $types->template(AnnouncementPageData::class, 'X', null));
        self::assertSame($first, $types->template(PageDataWithComponent::class, 'X', $first));
        self::assertRefused(422, \sprintf('template: %s is not a template.', $this->iri($ordinary)), fn () => $types->template(AnnouncementPageData::class, 'X', $this->iri($ordinary)));
        $second = $this->iri($this->announcement('z')->page);
        self::assertRefused(422, \sprintf('template: X has several templates, so send the @id of one: %s (template), %s (z).', $first, $second), static fn () => $types->template(AnnouncementPageData::class, 'X', null));
    }

    private function announcement(string $template = 'template'): AnnouncementPageData
    {
        $announcement = new AnnouncementPageData();
        $announcement->page = $this->template($template);
        $this->persist($announcement);
        $this->entityManager->flush();

        return $announcement;
    }

    private function template(string $reference = 'template', bool $isTemplate = true): Page
    {
        $template = new Page();
        $template->reference = $reference;
        $template->isTemplate = $isTemplate;
        $template->setTitle('Entries');

        return $this->persist($template);
    }

    private function pageDataComponents(\Closure $answer, ?LoggerInterface $logger = null): PageDataComponents
    {
        $kernel = self::createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willReturnCallback(function (Request $request) use ($answer): Response {
            $this->sent[] = $request;

            return $answer();
        });
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('http://example.com/mcp'));

        return new PageDataComponents(new ContentApi(new SubRequestKernel($kernel), $requestStack, $this->registry, []), $this->iriResolver(), $this->pageDataTypes(), $this->publishableComponents(), $this->hiddenContentChecker(), $this->liveChanges(), $logger);
    }
}
