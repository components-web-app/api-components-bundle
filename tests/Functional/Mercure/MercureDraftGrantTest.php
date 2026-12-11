<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Mercure;

use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Mercure\MercureAuthorization;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Mercure\GrantedUrlPattern;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class MercureDraftGrantTest extends FunctionalTestCase
{
    use AuthenticationTrait;

    private const array PATHS = [
        'component' => '/component/dummy_publishable_components/1',
        'layout' => '/_/layouts/1',
        'site config' => '/_/site_config_parameters/1',
        'user' => '/users/1',
        'application resource' => '/dummy_timestampeds/1',
        'application resource naming ROLE_ADMIN' => '/dummy_secured_mercure_resources/1',
        'application resource whose live topic names ROLE_USER' => '/dummy_uploadables/1',
    ];

    /**
     * @return iterable<string, array{?string, list<string>}>
     */
    public static function callers(): iterable
    {
        yield 'anonymous' => [null, []];
        yield 'a user' => ['ROLE_USER', []];
        yield 'a CMS admin' => ['ROLE_CMS_ADMIN', ['component', 'layout', 'site config']];
        yield 'a user admin' => ['ROLE_USER_ADMIN', []];
        yield 'an admin' => ['ROLE_ADMIN', ['component', 'layout', 'site config', 'application resource naming ROLE_ADMIN']];
        yield 'a super admin' => ['ROLE_SUPER_ADMIN', ['component', 'layout', 'site config', 'application resource naming ROLE_ADMIN']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('callers')]
    public function test_the_draft_topic_is_granted_for_content_and_for_a_resource_that_names_its_own_security(?string $role, array $expected): void
    {
        self::assertSame($expected, self::grantedDrafts($role, []));
    }

    /**
     * @return iterable<string, array{?string, list<string>}>
     */
    public static function callersOfLiveTopics(): iterable
    {
        yield 'anonymous' => [null, []];
        yield 'a user' => ['ROLE_USER', ['application resource whose live topic names ROLE_USER']];
        yield 'a CMS admin' => ['ROLE_CMS_ADMIN', ['component', 'layout', 'site config', 'application resource whose live topic names ROLE_USER']];
        yield 'a user admin' => ['ROLE_USER_ADMIN', ['application resource whose live topic names ROLE_USER']];
        yield 'an admin' => ['ROLE_ADMIN', ['component', 'layout', 'site config', 'application resource naming ROLE_ADMIN', 'application resource whose live topic names ROLE_USER']];
        yield 'a super admin' => ['ROLE_SUPER_ADMIN', ['component', 'layout', 'site config', 'application resource naming ROLE_ADMIN', 'application resource whose live topic names ROLE_USER']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('callersOfLiveTopics')]
    public function test_the_live_topic_is_granted_with_the_draft_topic_or_for_a_resource_that_names_its_security(?string $role, array $expected): void
    {
        self::assertSame($expected, self::grantedTopics($role, [], ''));
    }

    /**
     * @return iterable<string, array{?string, bool}>
     */
    public static function editors(): iterable
    {
        yield 'anonymous' => [null, false];
        yield 'a user' => ['ROLE_USER', false];
        yield 'a user admin' => ['ROLE_USER_ADMIN', false];
        yield 'a CMS admin' => ['ROLE_CMS_ADMIN', true];
    }

    #[DataProvider('editors')]
    public function test_both_topics_of_content_published_privately_are_granted_to_editors_alone(?string $role, bool $granted): void
    {
        foreach (['', '?draft=1'] as $query) {
            self::assertSame($granted, \in_array('layout', self::grantedTopics($role, [], $query, Layout::class, ['private' => true]), true));
        }
    }

    /**
     * @return iterable<string, array{?string, bool}>
     */
    public static function userAdmins(): iterable
    {
        yield 'anonymous' => [null, false];
        yield 'a user' => ['ROLE_USER', false];
        yield 'a CMS admin' => ['ROLE_CMS_ADMIN', false];
        yield 'a user admin' => ['ROLE_USER_ADMIN', true];
        yield 'an admin' => ['ROLE_ADMIN', false];
        yield 'a super admin' => ['ROLE_SUPER_ADMIN', true];
    }

    #[DataProvider('userAdmins')]
    public function test_a_user_resource_naming_role_user_admin_grants_its_draft_topic_to_user_admins_alone(?string $role, bool $granted): void
    {
        $drafts = self::grantedDrafts($role, [MercureAuthorization::PRIVATE_UPDATES_SECURITY_EXTRA_PROPERTY => "is_granted('ROLE_USER_ADMIN')"]);

        self::assertSame($granted, \in_array('user', $drafts, true));
    }

    /**
     * @param array<string, mixed> $userExtraProperties
     *
     * @return list<string>
     */
    private static function grantedDrafts(?string $role, array $userExtraProperties): array
    {
        return self::grantedTopics($role, $userExtraProperties, '?draft=1');
    }

    /**
     * @param array<string, mixed>      $extraProperties
     * @param class-string              $mercureClass
     * @param bool|array<string, mixed> $mercure
     *
     * @return list<string>
     */
    private static function grantedTopics(?string $role, array $extraProperties, string $query, string $mercureClass = User::class, bool|array $mercure = true): array
    {
        static::bootKernel();
        $container = static::getContainer();
        if (null !== $role) {
            $name = 'grant_' . bin2hex(random_bytes(4));
            $user = self::createUser([$role], $name, $name . '@example.com');
            $container->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        }

        $authorization = new MercureAuthorization(
            $container->get('api_platform.metadata.resource.name_collection_factory'),
            self::metadataWithMercureOn($mercureClass, $mercure, $container->get('api_platform.metadata.resource.metadata_collection_factory'), $extraProperties),
            $container->get(PublishableStatusChecker::class),
            new RequestContext(host: 'example.com'),
            $container->get(Authorization::class),
            $container->get(HubRegistry::class),
            $container->get('request_stack'),
            $container->get('security.authorization_checker'),
            $container->get('router'),
            60,
            secureSubscriptions: true,
        );
        $patterns = array_map(static fn (string $pattern): GrantedUrlPattern => new GrantedUrlPattern($pattern), $authorization->getSubscribeTopics());

        return array_keys(array_filter(
            self::PATHS,
            static fn (string $path): bool => array_any($patterns, static fn (GrantedUrlPattern $pattern): bool => $pattern->matches('http://example.com' . $path . $query)),
        ));
    }

    /**
     * @param class-string              $mercureClass
     * @param bool|array<string, mixed> $mercure
     * @param array<string, mixed>      $extraProperties
     */
    private static function metadataWithMercureOn(string $mercureClass, bool|array $mercure, ResourceMetadataCollectionFactoryInterface $decorated, array $extraProperties): ResourceMetadataCollectionFactoryInterface
    {
        return new class($mercureClass, $mercure, $decorated, $extraProperties) implements ResourceMetadataCollectionFactoryInterface {
            /**
             * @param class-string              $mercureClass
             * @param bool|array<string, mixed> $mercure
             * @param array<string, mixed>      $extraProperties
             */
            public function __construct(private readonly string $mercureClass, private readonly bool|array $mercure, private readonly ResourceMetadataCollectionFactoryInterface $decorated, private readonly array $extraProperties)
            {
            }

            public function create(string $resourceClass): ResourceMetadataCollection
            {
                $collection = $this->decorated->create($resourceClass);
                if ($this->mercureClass !== $resourceClass) {
                    return $collection;
                }

                $resources = [];
                foreach ($collection as $resource) {
                    $operations = clone $resource->getOperations();
                    foreach ($operations as $name => $operation) {
                        $operations->add($name, $operation->withMercure($this->mercure)->withExtraProperties([...$operation->getExtraProperties(), ...$this->extraProperties]));
                    }
                    $resources[] = $resource->withOperations($operations);
                }

                return new ResourceMetadataCollection($resourceClass, $resources);
            }
        };
    }
}
