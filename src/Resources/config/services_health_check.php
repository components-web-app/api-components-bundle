<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Command\CheckContentHealthCommand;
use Silverback\ApiComponentsBundle\Command\CheckUploadableHealthCommand;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\ContentHealthScanStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\ContentOrphanDeletionStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\UploadableHealthScanStateProcessor;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\UploadableOrphanDeletionStateProcessor;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\ContentHealthReportStateProvider;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\UploadableHealthReportStateProvider;
use Silverback\ApiComponentsBundle\Factory\HealthCheck\ContentOrphansChangedEmailFactory;
use Silverback\ApiComponentsBundle\Flysystem\FilesystemProvider;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Content\ContentOrphanDeleter;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Content\ContentOrphanNotifier;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Content\ContentOrphanScanner;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableConstraintScanner;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableFileLister;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableFileNameMatcher;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableHealthChecker;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableOrphanDeleter;
use Silverback\ApiComponentsBundle\Helper\RefererUrlResolver;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadableFileManager;
use Silverback\ApiComponentsBundle\Message\CheckContentHealthMessage;
use Silverback\ApiComponentsBundle\Message\CheckUploadableHealthMessage;
use Silverback\ApiComponentsBundle\MessageHandler\CheckContentHealthHandler;
use Silverback\ApiComponentsBundle\MessageHandler\CheckUploadableHealthHandler;
use Silverback\ApiComponentsBundle\Repository\Core\FileInfoRepository;
use Silverback\ApiComponentsBundle\Repository\Report\ContentHealthReportRepository;
use Silverback\ApiComponentsBundle\Repository\Report\UploadableHealthReportRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Mailer\MailerInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

return static function (ContainerConfigurator $configurator) {
    $services = $configurator->services();

    $services
        ->set('silverback.api_components.repository.content_health_report')
        ->class(ContentHealthReportRepository::class)
        ->autoconfigure(false)
        ->args([
            new Reference(ManagerRegistry::class),
        ])
        ->tag('doctrine.repository_service');
    $services->alias(ContentHealthReportRepository::class, 'silverback.api_components.repository.content_health_report');
    $services->alias('silverback.api_components.health_check.content.report_store', 'silverback.api_components.repository.content_health_report');

    $services
        ->set('silverback.api_components.health_check.content.orphan_scanner')
        ->class(ContentOrphanScanner::class)
        ->autoconfigure(false)
        ->args([
            new Reference(ManagerRegistry::class),
            new Reference('silverback.api_components.attribute_reader.publishable'),
            new Reference(IriConverterInterface::class),
            new Reference('silverback.api_components.helper.component_relations'),
        ]);
    $services->alias(ContentOrphanScanner::class, 'silverback.api_components.health_check.content.orphan_scanner');

    $services
        ->set('silverback.api_components.message_handler.check_content_health')
        ->class(CheckContentHealthHandler::class)
        ->autoconfigure(false)
        ->args([
            new Reference('silverback.api_components.health_check.content.orphan_scanner'),
            new Reference('silverback.api_components.repository.content_health_report'),
        ])
        ->tag('messenger.message_handler', ['handles' => CheckContentHealthMessage::class]);
    $services->alias(CheckContentHealthHandler::class, 'silverback.api_components.message_handler.check_content_health');

    $services
        ->set(ContentHealthScanStateProcessor::class)
        ->args([
            new Reference('messenger.default_bus', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('silverback.api_components.message_handler.check_content_health'),
        ])
        ->autoconfigure(false)
        ->tag('api_platform.state_processor');
    $services->alias('silverback.api_components.api_platform.state_processor.content_health_scan', ContentHealthScanStateProcessor::class);

    $services
        ->set(ContentHealthReportStateProvider::class)
        ->args([
            new Reference('silverback.api_components.repository.content_health_report'),
        ])
        ->autoconfigure(false)
        ->tag('api_platform.state_provider');
    $services->alias('silverback.api_components.api_platform.state_provider.content_health_report', ContentHealthReportStateProvider::class);

    $services
        ->set('silverback.api_components.health_check.content.deleter')
        ->class(ContentOrphanDeleter::class)
        ->autoconfigure(false)
        ->args([
            new Reference(ManagerRegistry::class),
            new Reference('silverback.api_components.health_check.content.orphan_scanner'),
            new Reference('silverback.helper.orphaned_resource_helper'),
            new Reference(IriConverterInterface::class),
            new Reference('silverback.api_components.change_history.requested_deletions', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
    $services->alias(ContentOrphanDeleter::class, 'silverback.api_components.health_check.content.deleter');

    $services
        ->set(ContentOrphanDeletionStateProcessor::class)
        ->args([
            new Reference('silverback.api_components.health_check.content.deleter'),
            new Reference('silverback.api_components.message_handler.check_content_health'),
        ])
        ->autoconfigure(false)
        ->tag('api_platform.state_processor');
    $services->alias('silverback.api_components.api_platform.state_processor.content_orphan_deletion', ContentOrphanDeletionStateProcessor::class);

    $services
        ->set('silverback.api_components.factory.health_check.content_orphans_changed_email')
        ->class(ContentOrphansChangedEmailFactory::class)
        ->autoconfigure(false)
        ->args([
            '$twig' => new Reference('twig'),
            '$subject' => 'Orphaned resources changed on {{ website_name }}',
            '$context' => [],
        ]);
    $services->alias(ContentOrphansChangedEmailFactory::class, 'silverback.api_components.factory.health_check.content_orphans_changed_email');

    $services
        ->set('silverback.api_components.health_check.content.notifier')
        ->class(ContentOrphanNotifier::class)
        ->autoconfigure(false)
        ->args([
            '$mailer' => new Reference(MailerInterface::class),
            '$emailFactory' => new Reference('silverback.api_components.factory.health_check.content_orphans_changed_email'),
            '$urlResolver' => new Reference(RefererUrlResolver::class),
            '$recipients' => [],
            '$adminPagePath' => '/_cwa/orphaned',
            '$logger' => new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
    $services->alias(ContentOrphanNotifier::class, 'silverback.api_components.health_check.content.notifier');

    $services
        ->set('silverback.api_components.command.check_content_health')
        ->class(CheckContentHealthCommand::class)
        ->autoconfigure(false)
        ->args([
            new Reference('silverback.api_components.message_handler.check_content_health'),
            new Reference('silverback.api_components.health_check.content.notifier'),
        ])
        ->tag('console.command', ['command' => CheckContentHealthCommand::NAME])
        ->tag('console.command', ['command' => CheckContentHealthCommand::ALIASES[0]])
        ->tag('console.command', ['command' => CheckContentHealthCommand::ALIASES[1]]);
    $services->alias(CheckContentHealthCommand::class, 'silverback.api_components.command.check_content_health');

    $services
        ->set('silverback.api_components.repository.uploadable_health_report')
        ->class(UploadableHealthReportRepository::class)
        ->autoconfigure(false)
        ->args([
            new Reference(ManagerRegistry::class),
        ])
        ->tag('doctrine.repository_service');
    $services->alias(UploadableHealthReportRepository::class, 'silverback.api_components.repository.uploadable_health_report');
    $services->alias('silverback.api_components.health_check.uploadable.report_store', 'silverback.api_components.repository.uploadable_health_report');

    $services
        ->set('silverback.api_components.health_check.uploadable.lister')
        ->class(UploadableFileLister::class)
        ->autoconfigure(false);
    $services->alias(UploadableFileLister::class, 'silverback.api_components.health_check.uploadable.lister');

    $services
        ->set('silverback.api_components.health_check.uploadable.name_matcher')
        ->class(UploadableFileNameMatcher::class)
        ->autoconfigure(false);
    $services->alias(UploadableFileNameMatcher::class, 'silverback.api_components.health_check.uploadable.name_matcher');

    $services
        ->set('silverback.api_components.health_check.uploadable.constraint_scanner')
        ->class(UploadableConstraintScanner::class)
        ->autoconfigure(false)
        ->args([
            '$metadataFactory' => new Reference('validator'),
            '$limits' => new Reference('silverback.api_components.helper.upload_limits'),
            '$compositeValidatorFactory' => new Reference('validator.validator_factory', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
    $services->alias(UploadableConstraintScanner::class, 'silverback.api_components.health_check.uploadable.constraint_scanner');

    $services
        ->set('silverback.api_components.health_check.uploadable.checker')
        ->class(UploadableHealthChecker::class)
        ->autoconfigure(false)
        ->args([
            '$registry' => new Reference(ManagerRegistry::class),
            '$uploadableAttributeReader' => new Reference('silverback.api_components.attribute_reader.uploadable'),
            '$publishableAttributeReader' => new Reference('silverback.api_components.attribute_reader.publishable'),
            '$filesystemProvider' => new Reference(FilesystemProvider::class),
            '$iriConverter' => new Reference(IriConverterInterface::class),
            '$lister' => new Reference('silverback.api_components.health_check.uploadable.lister'),
            '$nameMatcher' => new Reference('silverback.api_components.health_check.uploadable.name_matcher'),
            '$fileInfoRepository' => new Reference(FileInfoRepository::class),
            '$cacheResolvers' => tagged_iterator('liip_imagine.cache.resolver'),
            '$excludedPaths' => [],
            '$minimumAge' => 3600,
            '$constraintChecker' => new Reference('silverback.api_components.health_check.uploadable.constraint_scanner'),
            '$logger' => new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
    $services->alias(UploadableHealthChecker::class, 'silverback.api_components.health_check.uploadable.checker');

    $services
        ->set('silverback.api_components.health_check.uploadable.deleter')
        ->class(UploadableOrphanDeleter::class)
        ->autoconfigure(false)
        ->args([
            new Reference('silverback.api_components.health_check.uploadable.checker'),
            new Reference(UploadableFileManager::class),
            new Reference(FilesystemProvider::class),
            new Reference('silverback.api_components.repository.uploadable_health_report'),
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);
    $services->alias(UploadableOrphanDeleter::class, 'silverback.api_components.health_check.uploadable.deleter');

    $services
        ->set('silverback.api_components.message_handler.check_uploadable_health')
        ->class(CheckUploadableHealthHandler::class)
        ->autoconfigure(false)
        ->args([
            new Reference('silverback.api_components.health_check.uploadable.checker'),
            new Reference('silverback.api_components.repository.uploadable_health_report'),
        ])
        ->tag('messenger.message_handler', ['handles' => CheckUploadableHealthMessage::class]);
    $services->alias(CheckUploadableHealthHandler::class, 'silverback.api_components.message_handler.check_uploadable_health');

    $services
        ->set(UploadableHealthScanStateProcessor::class)
        ->args([
            new Reference('messenger.default_bus', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('silverback.api_components.message_handler.check_uploadable_health'),
        ])
        ->autoconfigure(false)
        ->tag('api_platform.state_processor');
    $services->alias('silverback.api_components.api_platform.state_processor.uploadable_health_scan', UploadableHealthScanStateProcessor::class);

    $services
        ->set(UploadableHealthReportStateProvider::class)
        ->args([
            new Reference('silverback.api_components.repository.uploadable_health_report'),
        ])
        ->autoconfigure(false)
        ->tag('api_platform.state_provider');
    $services->alias('silverback.api_components.api_platform.state_provider.uploadable_health_report', UploadableHealthReportStateProvider::class);

    $services
        ->set(UploadableOrphanDeletionStateProcessor::class)
        ->args([
            new Reference('silverback.api_components.health_check.uploadable.deleter'),
        ])
        ->autoconfigure(false)
        ->tag('api_platform.state_processor');
    $services->alias('silverback.api_components.api_platform.state_processor.uploadable_orphan_deletion', UploadableOrphanDeletionStateProcessor::class);

    $services
        ->set('silverback.api_components.command.check_uploadable_health')
        ->class(CheckUploadableHealthCommand::class)
        ->autoconfigure(false)
        ->args([
            new Reference('silverback.api_components.message_handler.check_uploadable_health'),
        ])
        ->tag('console.command', ['command' => CheckUploadableHealthCommand::NAME])
        ->tag('console.command', ['command' => CheckUploadableHealthCommand::ALIASES[0]]);
    $services->alias(CheckUploadableHealthCommand::class, 'silverback.api_components.command.check_uploadable_health');
};
