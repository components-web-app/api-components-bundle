<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\SubRequest;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\SubRequest\SubRequests;
use Symfony\Component\HttpFoundation\Request;

#[CoversClass(SubRequests::class)]
final class SubRequestsTest extends TestCase
{
    public function test_a_request_without_a_body_carries_only_the_deployment_and_json_ld_accept(): void
    {
        $main = Request::create('https://api.example.com/mcp', 'POST', [], ['session' => 'x'], [], ['HTTP_AUTHORIZATION' => 'Bearer x', 'HTTP_ACCEPT' => 'text/html', 'HTTP_X_FORWARDED_PREFIX' => '/_api']);

        $request = SubRequests::json($main, 'GET', '/pages?page=2');

        self::assertSame(['https://api.example.com/pages?page=2', 'GET', 'application/ld+json', '/_api', null, null, '', []], [
            $request->getUri(),
            $request->getMethod(),
            $request->headers->get('accept'),
            $request->headers->get('x-forwarded-prefix'),
            $request->headers->get('authorization'),
            $request->headers->get('content-type'),
            $request->getContent(),
            $request->cookies->all(),
        ]);
    }

    public function test_a_body_is_encoded_as_an_object_with_its_content_type(): void
    {
        $request = SubRequests::json(null, 'PATCH', '/page/1', 'application/merge-patch+json', ['price' => 1.0, 'tags' => ['a']]);

        self::assertSame(['PATCH', 'application/merge-patch+json', '{"price":1.0,"tags":["a"]}'], [$request->getMethod(), $request->headers->get('content-type'), $request->getContent()]);
        self::assertSame('{}', SubRequests::json(null, 'POST', '/pages', 'application/ld+json', [])->getContent());
        self::assertSame('{}', SubRequests::json(null, 'POST', '/pages', 'application/ld+json')->getContent());
    }

    public function test_extra_server_values_are_added_but_never_replace_the_accept_header(): void
    {
        $request = SubRequests::json(null, 'PATCH', '/page/1', 'application/merge-patch+json', [], ['HTTP_IF_MATCH' => '"3"', 'HTTP_ACCEPT' => 'text/html']);

        self::assertSame(['"3"', 'application/ld+json'], [$request->headers->get('if-match'), $request->headers->get('accept')]);
    }
}
