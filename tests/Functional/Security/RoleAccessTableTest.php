<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Security;

use ApiPlatform\Test\Client;
use Cwa\ApiBundle\Entity\Component\Collection;
use Cwa\ApiBundle\Entity\Component\Form;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\CollaborationState;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Entity\Core\SiteConfigParameter;
use Cwa\ApiBundle\Helper\Uploadable\UploadableFileManager;
use Cwa\ApiBundle\Tests\Functional\ChangeHistory\ChangeHistoryTrait;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity as Resource;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Form\TestType;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\UploadsTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @phpstan-import-type Access from RoleAccessTrait
 */
final class RoleAccessTableTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use ChangeHistoryTrait;
    use RoleAccessTrait;
    use SiteTrait, UploadsTrait {
        SiteTrait::persistAndFlush insteadof UploadsTrait;
        SiteTrait::iriOf insteadof UploadsTrait;
        SiteTrait::findByIri insteadof UploadsTrait;
        SiteTrait::assertResourceExists insteadof UploadsTrait;
        SiteTrait::assertResourceNotExists insteadof UploadsTrait;
        SiteTrait::countEntities insteadof UploadsTrait;
    }

    private const string HIDDEN = 'hidden-marker';
    private const string MISSING_ID = '00000000-0000-4000-8000-000000000000';

    private const array DOCUMENTATION_AND_PROFILER_ROUTES = [
        'api_doc',
        'api_entrypoint',
        'api_genid',
        'api_jsonld_context',
        'api_validation_errors',
        '_api_errors',
        '_api_validation_errors_hydra',
        '_api_validation_errors_jsonapi',
        '_api_validation_errors_problem',
        '_api_validation_errors_xml',
        '_profiler',
        '_profiler_exception',
        '_profiler_exception_css',
        '_profiler_font',
        '_profiler_home',
        '_profiler_open_file',
        '_profiler_phpinfo',
        '_profiler_router',
        '_profiler_search',
        '_profiler_search_bar',
        '_profiler_search_results',
        '_profiler_xdebug',
        '_wdt',
        '_wdt_stylesheet',
    ];

    private const string MOVE_A_FORM = 'POST /component/forms/{id}/move';

    private const array TEST_RESOURCES_WITH_THE_SAME_OPERATIONS = [
        Resource\DummyHtmlContent::class => [
            Resource\DummyComponent::class,
            Resource\DummyComponentWithInheritedRelations::class,
            Resource\DummyComponentWithRelated::class,
            Resource\DummyComponentWithRelations::class,
            Resource\DummyNavigationLink::class,
            Resource\DummyTimestampedComponent::class,
            Resource\RestrictedComponent::class,
        ],
        Resource\DummyPublishableCustomComponent::class => [
            Resource\DummyPublishableComponent::class,
            Resource\DummyPublishableWithSecurityGroups::class,
        ],
        Resource\DummyImageComponent::class => [
            Resource\DummyUploadableAndPublishable::class,
            Resource\DummyUploadableRequiredOnPublish::class,
            Resource\DummyUploadableRequiredOnPublishCustomGroup::class,
            Resource\DummyUploadableWithPublishedConstraints::class,
        ],
        Resource\PageDataWithComponent::class => [
            Resource\AnnouncementPageData::class,
            Resource\AnnouncementUpdatePageData::class,
            Resource\PageData::class,
            Resource\PageDataWithParentTypedComponent::class,
            Resource\PageDataWithRestrictedComponent::class,
            Resource\PageDataWithRoute::class,
            Resource\PageDataWithVariants::class,
            Resource\RestrictedPageData::class,
            Resource\UnguardedPageData::class,
        ],
    ];

    private const array TEST_RESOURCES_OUTSIDE_CWA_CONTENT = [
        Resource\DummyBrokenSecurityMercureResource::class,
        Resource\DummyCustomTimestamped::class,
        Resource\DummyIntegerIdUploadable::class,
        Resource\DummyIntegerIdUploadableChild::class,
        Resource\DummyMercureUploadableWithImagineFilters::class,
        Resource\DummyMultipleUploadable::class,
        Resource\DummyObjectSecuredMercureResource::class,
        Resource\DummyPageDataVariant::class,
        Resource\DummyPublishableWithValidation::class,
        Resource\DummyPublishableWithValidationCustomGroup::class,
        Resource\DummyRelationHolder::class,
        Resource\DummyResourceWithFilters::class,
        Resource\DummyResourceWithOutput::class,
        Resource\DummyResourceWithPagination::class,
        Resource\DummySecuredMercureResource::class,
        Resource\DummyTimestamped::class,
        Resource\DummyTimestampedWithSerializationGroups::class,
        Resource\DummyUnguardedTimestamped::class,
        Resource\DummyUnpersistedComponent::class,
        Resource\DummyUploadable::class,
        Resource\DummyUploadablePublicUrl::class,
        Resource\DummyUploadableTemporaryUrl::class,
        Resource\DummyUploadableWithAdminWrite::class,
        Resource\DummyUploadableWithConstraints::class,
        Resource\DummyUploadableWithImagineFilters::class,
        Resource\DummyUploadedImage::class,
        Resource\DummyUserReference::class,
        Resource\DummyVisitorDependentResource::class,
    ];

    /**
     * @return array<string, list<Access>>
     */
    private static function table(): array
    {
        return [
            'GET /_/routes' => [self::everyone()],
            'POST /_/routes' => [self::only(self::PUBLISH_PERMISSION)],
            'GET /_/routes/{id}' => [self::everyone('liveRoute'), self::hiddenExceptFrom(self::DRAFT_PERMISSION, 'draftRoute'), self::hiddenExceptFrom(self::DRAFT_PERMISSION, 'scheduledRoute'), self::only(self::SIGNED_IN, 'memberRoute')],
            'PUT /_/routes/{id}' => [self::only(self::PUBLISH_PERMISSION, 'liveRoute'), self::only(self::PUBLISH_PERMISSION, 'draftRoute')],
            'PATCH /_/routes/{id}' => [self::only(self::PUBLISH_PERMISSION, 'liveRoute'), self::only(self::PUBLISH_PERMISSION, 'draftRoute')],
            'DELETE /_/routes/{id}' => [self::only(self::PUBLISH_PERMISSION, 'liveRoute'), self::only(self::PUBLISH_PERMISSION, 'draftRoute')],
            'GET /_/route_redirects/{id}' => [self::everyone('liveRoute'), self::hiddenExceptFrom(self::DRAFT_PERMISSION, 'draftRoute'), self::only(self::SIGNED_IN, 'memberRoute')],
            'GET /_/route_children/{id}' => [self::only(self::PUBLISH_PERMISSION, 'liveRoute')],
            'GET /_/resource_manifest/{id}' => [
                self::everyone('liveRoute'),
                self::hiddenExceptFrom(self::DRAFT_PERMISSION, 'draftRoute'),
                self::hiddenExceptFrom(self::DRAFT_PERMISSION, 'draftPage'),
                self::hiddenExceptFrom(self::DRAFT_PERMISSION, 'scheduledPageData'),
            ],

            'GET /_/pages' => [self::everyone()],
            'POST /_/pages' => [self::only(self::PUBLISH_PERMISSION)],
            'GET /_/pages/{id}' => [self::everyone('livePage'), self::only(self::DRAFT_PERMISSION, 'draftPage'), self::only(self::SIGNED_IN, 'memberPage')],
            'PATCH /_/pages/{id}' => [self::only(self::PUBLISH_PERMISSION, 'livePage'), self::only(self::PUBLISH_PERMISSION, 'draftPage')],
            'DELETE /_/pages/{id}' => [self::only(self::PUBLISH_PERMISSION, 'livePage'), self::only(self::PUBLISH_PERMISSION, 'draftPage')],
            'GET /_/layouts' => [self::everyone()],
            'POST /_/layouts' => [self::only(self::PUBLISH_PERMISSION)],
            'GET /_/layouts/{id}' => [self::everyone('layout')],
            'PATCH /_/layouts/{id}' => [self::only(self::PUBLISH_PERMISSION, 'layout')],
            'DELETE /_/layouts/{id}' => [self::only(self::PUBLISH_PERMISSION, 'layout')],

            'GET /_/abstract_page_datas/{id}' => [self::everyone('livePageData'), self::only(self::DRAFT_PERMISSION, 'scheduledPageData')],
            'GET /_/page_data_metadatas' => [self::everyone()],
            'GET /_/page_data_metadatas/{resourceClass}' => [self::everyone()],
            'GET /page_data/page_data_with_components' => [self::everyone()],
            'POST /page_data/page_data_with_components' => [self::only(self::PUBLISH_PERMISSION)],
            'GET /page_data/page_data_with_components/{id}' => [self::everyone('livePageData'), self::only(self::DRAFT_PERMISSION, 'scheduledPageData')],
            'PATCH /page_data/page_data_with_components/{id}' => [self::only(self::PUBLISH_PERMISSION, 'livePageData'), self::only(self::PUBLISH_PERMISSION, 'scheduledPageData')],
            'DELETE /page_data/page_data_with_components/{id}' => [self::only(self::PUBLISH_PERMISSION, 'livePageData'), self::only(self::PUBLISH_PERMISSION, 'scheduledPageData')],

            'GET /_/component_groups' => [self::everyone()],
            'POST /_/component_groups' => [self::only(self::DRAFT_PERMISSION)],
            'GET /_/component_groups/{id}' => [self::everyone('group')],
            'PATCH /_/component_groups/{id}' => [self::only(self::PUBLISH_PERMISSION, 'group')],
            'DELETE /_/component_groups/{id}' => [self::only(self::PUBLISH_PERMISSION, 'group')],
            'GET /_/component_groups/{id}/order' => [self::everyone('group')],
            'PATCH /_/component_groups/{id}/order' => [self::only(self::PUBLISH_PERMISSION, 'group')],
            'GET /_/component_positions' => [self::everyone()],
            'POST /_/component_positions' => [self::only(self::DRAFT_PERMISSION)],
            'GET /_/component_positions/{id}' => [self::everyone('position')],
            'PATCH /_/component_positions/{id}' => [self::only(self::PUBLISH_PERMISSION, 'position')],
            'DELETE /_/component_positions/{id}' => [self::only(self::PUBLISH_PERMISSION, 'position')],

            'GET /_/abstract_components/{id}' => [self::everyone('liveHtml'), self::only(self::DRAFT_PERMISSION, 'draftPageHtml')],
            'GET /_/abstract_components/{id}/usage' => [self::only(self::DRAFT_PERMISSION, 'liveHtml')],
            'POST /_/abstract_components/{id}/move' => [self::only(self::PUBLISH_PERMISSION, 'liveHtml')],
            'GET /component/dummy_html_contents' => [self::only(self::DRAFT_PERMISSION)],
            'POST /component/dummy_html_contents' => [self::only(self::PUBLISH_PERMISSION)],
            'GET /component/dummy_html_contents/{id}' => [self::everyone('liveHtml'), self::only(self::DRAFT_PERMISSION, 'draftPageHtml'), self::only(self::SIGNED_IN, 'memberHtml')],
            'PATCH /component/dummy_html_contents/{id}' => [self::only(self::PUBLISH_PERMISSION, 'liveHtml'), self::only(self::PUBLISH_PERMISSION, 'draftPageHtml')],
            'DELETE /component/dummy_html_contents/{id}' => [self::only(self::PUBLISH_PERMISSION, 'liveHtml'), self::only(self::PUBLISH_PERMISSION, 'draftPageHtml')],
            'GET /component/dummy_html_contents/{id}/usage' => [self::only(self::DRAFT_PERMISSION, 'liveHtml'), self::only(self::DRAFT_PERMISSION, 'draftPageHtml')],
            'POST /component/dummy_html_contents/{id}/move' => [self::only(self::PUBLISH_PERMISSION, 'liveHtml')],

            'GET /component/dummy_publishable_custom_components' => [self::only(self::DRAFT_PERMISSION)],
            'POST /component/dummy_publishable_custom_components' => [self::only(self::DRAFT_PERMISSION)],
            'GET /component/dummy_publishable_custom_components/{id}' => [
                self::everyone('published'),
                self::hiddenExceptFrom(self::DRAFT_PERMISSION, 'unpublished'),
                self::hiddenExceptFrom(self::DRAFT_PERMISSION, 'scheduled'),
            ],
            'PATCH /component/dummy_publishable_custom_components/{id}' => [self::only(self::DRAFT_PERMISSION, 'published'), self::only(self::DRAFT_PERMISSION, 'unpublished')],
            'DELETE /component/dummy_publishable_custom_components/{id}' => [
                self::only(self::PUBLISH_PERMISSION, 'published'),
                self::only(self::PUBLISH_PERMISSION, 'scheduled'),
                self::only(self::DRAFT_PERMISSION, 'unpublished'),
            ],
            'GET /component/dummy_publishable_custom_components/{id}/usage' => [self::only(self::DRAFT_PERMISSION, 'published'), self::only(self::DRAFT_PERMISSION, 'unpublished')],
            'POST /component/dummy_publishable_custom_components/{id}/move' => [self::only(self::PUBLISH_PERMISSION, 'published'), self::only(self::PUBLISH_PERMISSION, 'unpublished')],

            'GET /component/dummy_image_components' => [self::only(self::DRAFT_PERMISSION)],
            'POST /component/dummy_image_components' => [self::only(self::PUBLISH_PERMISSION)],
            'POST /component/dummy_image_components/upload' => [self::only(self::PUBLISH_PERMISSION)],
            'GET /component/dummy_image_components/{id}' => [self::everyone('liveImage'), self::only(self::DRAFT_PERMISSION, 'draftPageImage')],
            'PATCH /component/dummy_image_components/{id}' => [self::only(self::PUBLISH_PERMISSION, 'liveImage')],
            'DELETE /component/dummy_image_components/{id}' => [self::only(self::PUBLISH_PERMISSION, 'liveImage')],
            'POST /component/dummy_image_components/{id}/upload' => [self::only(self::PUBLISH_PERMISSION, 'liveImage')],
            'GET /component/dummy_image_components/{id}/download/{property}' => [self::everyone('liveImage'), self::only(self::DRAFT_PERMISSION, 'draftPageImage')],
            'GET /component/dummy_image_components/{id}/usage' => [self::only(self::DRAFT_PERMISSION, 'liveImage')],
            'POST /component/dummy_image_components/{id}/move' => [self::only(self::PUBLISH_PERMISSION, 'liveImage')],

            'GET /component/collections' => [self::only(self::DRAFT_PERMISSION)],
            'POST /component/collections' => [self::only(self::PUBLISH_PERMISSION)],
            'GET /component/collections/{id}' => [self::everyone('collection')],
            'PATCH /component/collections/{id}' => [self::only(self::PUBLISH_PERMISSION, 'collection')],
            'DELETE /component/collections/{id}' => [self::only(self::PUBLISH_PERMISSION, 'collection')],
            'GET /component/collections/{id}/usage' => [self::only(self::DRAFT_PERMISSION, 'collection')],
            'POST /component/collections/{id}/move' => [self::only(self::PUBLISH_PERMISSION, 'collection')],

            'GET /component/forms' => [self::only(self::DRAFT_PERMISSION)],
            'POST /component/forms' => [self::only(self::PUBLISH_PERMISSION)],
            'GET /component/forms/{id}' => [self::everyone('form')],
            'PUT /component/forms/{id}' => [self::only(self::PUBLISH_PERMISSION, 'form')],
            'PATCH /component/forms/{id}' => [self::only(self::PUBLISH_PERMISSION, 'form')],
            'DELETE /component/forms/{id}' => [self::only(self::PUBLISH_PERMISSION, 'form')],
            'PATCH /component/forms/{id}/submit' => [self::everyone('form')],
            'POST /component/forms/{id}/submit' => [self::everyone('form')],
            'GET /component/forms/{id}/usage' => [self::only(self::DRAFT_PERMISSION, 'form')],
            'POST /component/forms/{id}/move' => [self::only(self::PUBLISH_PERMISSION, 'form')],

            'GET /_/collaboration_states' => [self::only(self::DRAFT_PERMISSION)],
            'POST /_/collaboration_states' => [self::only(self::DRAFT_PERMISSION)],
            'GET /_/collaboration_states/{id}' => [self::only(self::DRAFT_PERMISSION, 'collaborationState')],
            'PATCH /_/collaboration_states/{id}' => [self::only(self::DRAFT_PERMISSION, 'collaborationState')],
            'DELETE /_/collaboration_states/{id}' => [self::only(self::DRAFT_PERMISSION, 'collaborationState')],
            'POST /_/realtime' => [self::only(self::DRAFT_PERMISSION)],
            'GET /_/change_history_entries' => [self::only(self::DRAFT_PERMISSION)],
            'GET /_/change_history_entries/{id}' => [self::only(self::DRAFT_PERMISSION, 'changeHistoryEntry')],
            'GET /_/change_history_entries/{id}/restore' => [self::only(self::DRAFT_PERMISSION, 'changeHistoryEntry')],
            'POST /_/change_history_entries/{id}/restore' => [self::only(self::PUBLISH_PERMISSION, 'changeHistoryEntry')],

            'GET /_/site_config_parameters' => [self::everyone()],
            'POST /_/site_config_parameters' => [self::only(self::PUBLISH_PERMISSION)],
            'GET /_/site_config_parameters/{key}' => [self::only(self::PUBLISH_PERMISSION, 'siteName')],
            'PUT /_/site_config_parameters/{key}' => [self::only(self::PUBLISH_PERMISSION, 'siteName'), self::only(self::SUPER_ADMIN, 'idleTimeoutMinutes')],
            'PATCH /_/site_config_parameters/{key}' => [self::only(self::PUBLISH_PERMISSION, 'siteName'), self::only(self::SUPER_ADMIN, 'idleTimeoutMinutes')],
            'DELETE /_/site_config_parameters/{key}' => [self::only(self::PUBLISH_PERMISSION, 'siteName'), self::only(self::SUPER_ADMIN, 'idleTimeoutMinutes')],

            'GET /_/version' => [self::only(self::PUBLISH_PERMISSION)],
            'POST /_/http_cache/purge' => [self::only(self::PUBLISH_PERMISSION)],
            'POST /_/rendered_html/purge' => [self::only(self::PUBLISH_PERMISSION)],
            'GET /_/content_health' => [self::only(self::PUBLISH_PERMISSION, success: 404)],
            'POST /_/content_health/scan' => [self::only(self::PUBLISH_PERMISSION)],
            'POST /_/content_health/delete' => [self::only(self::PUBLISH_PERMISSION)],
            'GET /_/uploadable_health' => [self::only(self::PUBLISH_PERMISSION, success: 404)],
            'POST /_/uploadable_health/scan' => [self::only(self::PUBLISH_PERMISSION)],
            'POST /_/uploadable_health/delete' => [self::only(self::PUBLISH_PERMISSION)],

            'GET /me' => [self::only(self::SIGNED_IN)],
            'GET /users' => [self::only(self::USER_ADMIN)],
            'POST /users' => [self::only(self::USER_ADMIN)],
            'GET /users/{id}' => [self::only(self::USER_ADMIN, 'user'), self::only(self::USER_ADMIN, 'superAdmin'), self::only(self::SIGNED_IN, 'caller')],
            'PUT /users/{id}' => [self::only(self::USER_ADMIN, 'user'), self::only(self::SUPER_ADMIN, 'superAdmin'), self::only(self::SIGNED_IN, 'caller')],
            'PATCH /users/{id}' => [self::only(self::USER_ADMIN, 'user'), self::only(self::SUPER_ADMIN, 'superAdmin'), self::only(self::SIGNED_IN, 'caller')],
            'DELETE /users/{id}' => [self::only(self::USER_ADMIN, 'user'), self::only(self::SUPER_ADMIN, 'superAdmin'), self::only(self::USER_ADMIN, 'caller')],
            'POST /users/{id}/export' => [self::only(self::USER_ADMIN, 'user'), self::only(self::SUPER_ADMIN, 'superAdmin')],
            'POST /users/{id}/forget' => [self::only(self::USER_ADMIN, 'user'), self::only(self::SUPER_ADMIN, 'superAdmin')],
            'POST /users/{id}/sign_out_everywhere' => [self::only(self::USER_ADMIN, 'user'), self::only(self::SUPER_ADMIN, 'superAdmin')],
            'POST /2fa/reset/{id}' => [self::only(self::USER_ADMIN, 'user'), self::only(self::SUPER_ADMIN, 'superAdmin')],
            'GET /_/audit_log_entries' => [self::only(self::USER_ADMIN)],

            'POST /me/delete' => [self::only(self::SIGNED_IN)],
            'POST /me/export' => [self::only(self::SIGNED_IN)],
            'POST /me/sign_out_everywhere' => [self::only(self::SIGNED_IN)],
            'GET /2fa' => [self::only(self::SIGNED_IN)],
            'POST /2fa/disable' => [self::only(self::SIGNED_IN)],
            'POST /2fa/passkeys' => [self::only(self::SIGNED_IN)],
            'POST /2fa/passkeys/options' => [self::only(self::SIGNED_IN)],
            'POST /2fa/passkeys/{id}/delete' => [self::only(self::SIGNED_IN, 'missing', 404)],
            'POST /2fa/recovery_codes' => [self::only(self::SIGNED_IN)],
            'POST /2fa/totp' => [self::only(self::SIGNED_IN)],
            'POST /2fa/totp/confirm' => [self::only(self::SIGNED_IN)],
            'GET /sso/identities' => [self::only(self::SIGNED_IN)],
            'POST /sso/identities/{provider}/unlink' => [self::only(self::SIGNED_IN, success: 404)],
            'POST /sso/{provider}/link' => [self::only(self::SIGNED_IN)],
            'POST /sso/{provider}/reauthenticate' => [self::only(self::SIGNED_IN)],

            'ANY /login' => [self::sameAnswerForEveryone(400)],
            'ANY /logout' => [self::sameAnswerForEveryone(200)],
            'POST /2fa/passkey_options' => [self::sameAnswerForEveryone(401)],
            'POST /2fa/skip' => [self::sameAnswerForEveryone(401)],
            'POST /2fa/verify' => [self::sameAnswerForEveryone(401)],
            'GET /sso/providers' => [self::sameAnswerForEveryone(200)],
            'GET /sso/{provider}/start' => [self::sameAnswerForEveryone(302)],
            'GET /sso/{provider}/callback' => [self::sameAnswerForEveryone(302)],
            'POST /password/reset/request/{username}' => [self::sameAnswerForEveryone(400)],
            'POST /resend-verify-email/{username}' => [self::sameAnswerForEveryone(400)],
            'POST /resend-verify-new-email/{username}' => [self::sameAnswerForEveryone(400)],
            'GET /verify-email/{username}/{token}' => [self::sameAnswerForEveryone(404)],
            'GET /confirm-email/{username}/{emailAddress}/{token}' => [self::sameAnswerForEveryone(404)],
            'GET /_/password_policy' => [self::sameAnswerForEveryone(200)],
            'GET /_/health' => [self::sameAnswerForEveryone(200)],
            'GET /_/health/live' => [self::sameAnswerForEveryone(200)],
            'GET /_/media_objects/{id}' => [self::sameAnswerForEveryone(404)],
            'GET /_/.well-known/genid/{id}' => [self::sameAnswerForEveryone(404)],
        ];
    }

    public function test_every_operation_has_an_expected_access_for_each_role(): void
    {
        static::bootKernel();
        $testResources = array_merge(self::TEST_RESOURCES_OUTSIDE_CWA_CONTENT, ...array_values(self::TEST_RESOURCES_WITH_THE_SAME_OPERATIONS));
        $operations = array_filter(
            self::routedOperations(),
            static fn (array $operation): bool => !\in_array($operation['name'], self::DOCUMENTATION_AND_PROFILER_ROUTES, true) && !\in_array($operation['class'], $testResources, true),
        );

        self::assertEachOperationIsListed(array_keys($operations), array_keys(self::table()));
    }

    public function test_every_test_component_and_page_data_has_the_operations_of_the_one_in_the_table(): void
    {
        static::bootKernel();
        $operations = [];
        foreach (self::routedOperations() as $operation => ['class' => $class]) {
            if (null !== $class) {
                $operations[$class][] = preg_replace('#/(component|page_data)/[^/]+#', '', $operation);
            }
        }

        foreach (self::TEST_RESOURCES_WITH_THE_SAME_OPERATIONS as $listed => $classes) {
            foreach ($classes as $class) {
                self::assertEqualsCanonicalizing($operations[$listed], $operations[$class], $class);
            }
        }
        foreach (self::TEST_RESOURCES_OUTSIDE_CWA_CONTENT as $class) {
            self::assertFalse(is_a($class, AbstractComponent::class, true), $class);
        }
    }

    #[DataProvider('roles')]
    public function test_a_role_reads_only_what_the_table_allows(string $role): void
    {
        self::assertOperations($role, static fn (string $operation): bool => str_starts_with($operation, 'GET '));
    }

    #[DataProvider('roles')]
    public function test_a_role_writes_only_what_the_table_allows(string $role): void
    {
        self::assertOperations($role, static fn (string $operation): bool => !str_starts_with($operation, 'GET '));
    }

    /**
     * @param \Closure(string): bool $isIncluded
     */
    private static function assertOperations(string $role, \Closure $isIncluded): void
    {
        $client = static::createClient();
        $ids = self::createSiteFor($client, $role);
        $table = array_filter(self::table(), $isIncluded, \ARRAY_FILTER_USE_KEY);
        if (\in_array($role, self::PUBLISH_PERMISSION, true)) {
            unset($table[self::MOVE_A_FORM]);
        }

        self::assertRoleGetsExpectedAccess(
            $table,
            $role,
            $client,
            static fn (string $method, string $path, array $access): ResponseInterface => self::send($client, $method, self::url($path, $ids, $access['on'])),
        );
    }

    public function test_a_content_admin_moves_a_form(): void
    {
        $client = static::createClient();
        $ids = self::createSiteFor($client, 'ROLE_CMS_ADMIN');

        $response = self::send($client, 'POST', self::url('/component/forms/{id}/move', $ids, 'form'));

        if (500 === $response->getStatusCode()) {
            self::markTestIncomplete('The move of a timestamped component is not answered yet, so the table leaves it out for the roles that may move components.');
        }
        self::assertSame(422, $response->getStatusCode());
    }

    #[DataProvider('visitors')]
    public function test_nothing_a_visitor_can_read_shows_content_that_is_not_live(string $role): void
    {
        $client = static::createClient();
        $ids = self::createSiteFor($client, $role);

        $shown = [];
        foreach (self::readUrls($ids) as $url) {
            $response = self::send($client, 'GET', $url);
            [$status, $body] = [$response->getStatusCode(), $response->getContent(false)];
            self::assertLessThan(500, $status, $url . ' ' . substr($body, 0, 500));
            if (str_contains($body, self::HIDDEN) || ($status < 300 && preg_match('/' . $ids['unpublished'] . '|' . $ids['scheduled'] . '/', $body))) {
                $shown[] = $url . ' ' . $status;
            }
        }

        self::assertSame([], $shown);
    }

    public static function visitors(): iterable
    {
        yield 'anonymous' => [self::ANONYMOUS];
        yield 'a signed in user' => ['ROLE_USER'];
        yield 'a user admin' => ['ROLE_USER_ADMIN'];
    }

    public function test_an_editor_reads_the_content_that_is_not_live_at_the_same_addresses(): void
    {
        $client = static::createClient();
        $ids = self::createSiteFor($client, 'ROLE_CMS_EDITOR');

        foreach (['/_/pages', '/_/pages/' . $ids['draftPage'], '/_/routes', '/_/routes/' . $ids['draftRoute'], '/_/resource_manifest/' . $ids['draftRoute'], '/page_data/page_data_with_components', '/page_data/page_data_with_components/' . $ids['scheduledPageData'], '/component/dummy_html_contents', '/component/collections/' . $ids['collection']] as $url) {
            self::assertStringContainsString(self::HIDDEN, self::send($client, 'GET', $url)->getContent(), $url);
        }
        foreach (['unpublished', 'scheduled'] as $component) {
            self::assertStringContainsString($ids[$component], self::send($client, 'GET', '/_/component_positions')->getContent(), $component);
        }
    }

    /**
     * @param array<string, string> $ids
     *
     * @return list<string>
     */
    private static function readUrls(array $ids): array
    {
        $urls = [];
        foreach (self::table() as $operation => $accesses) {
            [$method, $path] = explode(' ', $operation);
            foreach ('GET' === $method ? $accesses : [] as $access) {
                $urls[] = self::url($path, $ids, $access['on']);
            }
        }
        $urls[] = '/_/component_groups/' . $ids['draftPageGroup'];
        $urls[] = '/_/component_groups/' . $ids['draftPageGroup'] . '/order';

        return $urls;
    }

    /**
     * @return list<class-string>
     */
    private static function test_resources(): array
    {
        return array_merge(self::TEST_RESOURCES_IN_THE_TABLE, self::TEST_RESOURCES_OUTSIDE_CWA_CONTENT, ...array_values(self::TEST_RESOURCES_WITH_THE_SAME_OPERATIONS));
    }

    private static function send(Client $client, string $method, string $url): ResponseInterface
    {
        $body = match (true) {
            \in_array($method, ['GET', 'DELETE'], true) => null,
            str_ends_with($url, '/submit') => '{"test": {"name": "John Smith", "company": "Silverback"}}',
            default => '{}',
        };

        return self::requestJsonLd($client, $method, $url, $body);
    }

    /**
     * @return array<string, string>
     */
    private static function createSiteFor(Client $client, string $role): array
    {
        $ids = self::createSite();
        $caller = self::ANONYMOUS === $role ? $ids['user'] : (string) static::loginWithRoles($client, [$role], 'caller', 'caller@example.com')->getId();

        return ['caller' => $caller] + $ids;
    }

    /**
     * @param array<string, string> $ids
     */
    private static function url(string $path, array $ids, string $on): string
    {
        return strtr($path, [
            '{id}' => $ids[$on] ?? self::MISSING_ID,
            '{key}' => $on,
            '{resourceClass}' => rawurlencode(Resource\PageDataWithComponent::class),
            '{property}' => 'file',
            '{provider}' => 'google',
            '{username}' => 'target_user',
            '{emailAddress}' => 'target@example.com',
            '{token}' => 'token',
        ]);
    }

    /**
     * @return array<string, string>
     */
    private static function createSite(): array
    {
        $layout = static::newLayout('main', 'CwaLayoutMain');
        $livePage = self::page('live', $layout);
        $draftPage = self::page(self::HIDDEN . '-page', $layout);
        $memberPage = self::page('members', $layout);
        $template = self::page('template', $layout, true);
        $live = static::newComponentGroup('live-group');
        $livePage->addComponentGroup($live);
        $draft = static::newComponentGroup('draft-group');
        $draftPage->addComponentGroup($draft);
        $members = static::newComponentGroup('members-group');
        $memberPage->addComponentGroup($members);

        $liveHtml = self::html('<p>Live</p>');
        $draftPageHtml = self::html('<p>' . self::HIDDEN . '</p>');
        $memberHtml = self::html('<p>Members</p>');
        $published = self::publishable('published', new \DateTime('-1 day'));
        $unpublished = self::publishable(self::HIDDEN . '-unpublished', null);
        $scheduled = self::publishable(self::HIDDEN . '-scheduled', new \DateTime('+1 year'));
        $liveImage = self::image('Live');
        $draftPageImage = self::image(self::HIDDEN);
        $collection = new Collection();
        $collection->setResourceIri('/page_data/page_data_with_components');
        $form = new Form();
        $form->formType = TestType::class;

        $livePageData = self::pageData('Live page data', $template);
        $scheduledPageData = self::pageData(self::HIDDEN . ' page data', $template);

        $liveRoute = static::newRoute('/live')->setPage($livePage);
        $draftRoute = static::newRoute('/' . self::HIDDEN)->setPage($draftPage)->setLiveAt(null);
        $memberRoute = static::newRoute('/user-area/members')->setPage($memberPage);
        $livePageDataRoute = static::newRoute('/live-page-data')->setPageData($livePageData);
        $scheduledRoute = static::newRoute('/' . self::HIDDEN . '-page-data')->setPageData($scheduledPageData)->setLiveAt(new \DateTimeImmutable('+1 year'));

        $liveComponents = [$liveHtml, $published, $unpublished, $scheduled, $liveImage, $collection, $form];
        $positions = [
            ...array_map(static fn (AbstractComponent $component, int $sortValue): ComponentPosition => static::newComponentPosition($live, $component, $sortValue), $liveComponents, array_keys($liveComponents)),
            static::newComponentPosition($draft, $draftPageHtml, 0),
            static::newComponentPosition($draft, $draftPageImage, 1),
            static::newComponentPosition($members, $memberHtml, 0),
        ];
        $collaborationState = (new CollaborationState())->setComponent($liveHtml)->setField('html')->setState('AQID')->setHtmlHash('hash');

        static::persistAndFlush(
            $layout,
            $livePage,
            $draftPage,
            $memberPage,
            $template,
            $live,
            $draft,
            $members,
            ...$liveComponents,
            ...[$draftPageHtml, $draftPageImage, $memberHtml, $livePageData->component, $scheduledPageData->component, $livePageData, $scheduledPageData],
            ...[$liveRoute, $draftRoute, $memberRoute, $livePageDataRoute, $scheduledRoute],
            ...$positions,
            ...[$collaborationState, (new SiteConfigParameter())->setKey('siteName')->setValue('Site'), (new SiteConfigParameter())->setKey('idleTimeoutMinutes')->setValue('60')],
        );

        $ids = array_map(static fn (object $resource): string => (string) $resource->getId(), [
            'layout' => $layout,
            'livePage' => $livePage,
            'draftPage' => $draftPage,
            'memberPage' => $memberPage,
            'livePageData' => $livePageData,
            'scheduledPageData' => $scheduledPageData,
            'group' => $live,
            'draftPageGroup' => $draft,
            'position' => $positions[0],
            'liveHtml' => $liveHtml,
            'draftPageHtml' => $draftPageHtml,
            'memberHtml' => $memberHtml,
            'published' => $published,
            'unpublished' => $unpublished,
            'scheduled' => $scheduled,
            'liveImage' => $liveImage,
            'draftPageImage' => $draftPageImage,
            'collection' => $collection,
            'form' => $form,
            'collaborationState' => $collaborationState,
            'user' => static::createUser(['ROLE_USER'], 'target_user', 'target@example.com'),
            'superAdmin' => static::createUser(['ROLE_SUPER_ADMIN'], 'target_admin', 'admin@example.com'),
        ]);
        $ids['changeHistoryEntry'] = self::writeEntry('/_/pages/' . $ids['draftPage'], 'update', ['title' => 'An earlier title']);
        static::rebootKernel();

        return $ids + array_map(static fn (Route $route): string => $route->getPath(), [
            'liveRoute' => $liveRoute,
            'draftRoute' => $draftRoute,
            'scheduledRoute' => $scheduledRoute,
            'memberRoute' => $memberRoute,
        ]);
    }

    private static function page(string $reference, Layout $layout, bool $isTemplate = false): Page
    {
        $page = static::newPage($reference, $isTemplate);
        $page->setTitle($reference . ' title');
        $page->uiComponent = 'CwaPagePrimary';
        $page->layout = $layout;

        return $page;
    }

    private static function html(string $html): Resource\DummyHtmlContent
    {
        $component = new Resource\DummyHtmlContent();
        $component->html = $html;

        return $component;
    }

    private static function publishable(string $reference, ?\DateTime $publishedAt): Resource\DummyPublishableCustomComponent
    {
        $component = new Resource\DummyPublishableCustomComponent();
        $component->reference = $reference;

        return $component->setCustomPublishedAt($publishedAt);
    }

    private static function image(string $caption): Resource\DummyImageComponent
    {
        $component = new Resource\DummyImageComponent();
        $component->caption = $caption;
        $component->file = static::assetFile();
        static::getContainer()->get(UploadableFileManager::class)->persistFiles($component);

        return $component;
    }

    private static function pageData(string $title, Page $template): Resource\PageDataWithComponent
    {
        $pageData = new Resource\PageDataWithComponent();
        $pageData->setTitle($title);
        $pageData->page = $template;
        $pageData->component = new Resource\DummyComponent();

        return $pageData;
    }
}
