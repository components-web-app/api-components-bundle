<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Uploads;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Exception\UnknownUploadProfileException;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableConstraintScanner;
use Silverback\ApiComponentsBundle\Helper\HealthCheck\Uploadable\UploadableFile;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyUploadedImage;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Validator\Constraints\UploadedFile;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class UploadProfilesTest extends FunctionalTestCase
{
    use AuthenticationTrait;
    use UploadsAreaTrait;

    public static function filesAgainstTheProfile(): iterable
    {
        yield 'a file of an allowed type within the size' => ['document', 'test_file.txt', null];
        yield 'a file over the profiles size' => ['document', 'test_file.pdf', File::TOO_LARGE_ERROR];
        yield 'a file of a type the profile does not allow' => ['document', 'unsized.svg', File::INVALID_MIME_TYPE_ERROR];
        yield 'a file the fields own size allows over the profiles size' => ['largeDocument', 'test_file.pdf', null];
        yield 'a file the profile allows of a type the fields own types refuse' => ['largeDocument', 'test_file.txt', File::INVALID_MIME_TYPE_ERROR];
    }

    #[DataProvider('filesAgainstTheProfile')]
    public function test_a_profile_applies_where_the_field_sets_no_option_of_its_own(string $field, string $file, ?string $code): void
    {
        $client = static::createClient();
        self::loginAsUser($client);

        $this->uploadMultipart($client, '/dummy_uploaded_images/upload', [$field => $file]);

        if (null === $code) {
            self::assertResponseStatusCodeSame(201);

            return;
        }
        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', $field);
        self::assertJsonNodeSame('violations[0].code', $code);
        self::assertJsonNodeNotExists('violations[1]');
    }

    public function test_a_constraint_naming_an_unknown_profile_fails_loudly_with_the_profile_named(): void
    {
        $this->expectException(UnknownUploadProfileException::class);
        $this->expectExceptionMessage('The upload profile "missing" is not configured.');

        static::getContainer()->get(ValidatorInterface::class)->validate(static::assetFile('test_file.txt'), new UploadedFile(profile: 'missing'));
    }

    public function test_the_orphaned_files_scan_fails_loudly_for_a_constraint_naming_an_unknown_profile(): void
    {
        $resource = self::createUploadable(new DummyUploadedImage(), ['document' => 'test_file.txt']);
        $stored = self::reloaded($resource);

        $this->expectException(UnknownUploadProfileException::class);

        static::getContainer()->get(UploadableConstraintScanner::class)->violations(new UploadableFile(self::filesystem(), (string) $stored->documentFilename), [new UploadedFile(profile: 'missing')]);
    }

    public function test_the_orphaned_files_report_checks_a_stored_file_against_its_fields_profile(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $tooLarge = self::createUploadable(new DummyUploadedImage(), ['document' => 'test_file.pdf']);
        self::createUploadable(new DummyUploadedImage(), ['document' => 'test_file.txt']);
        self::createUploadable(new DummyUploadedImage(), ['largeDocument' => 'test_file.pdf']);

        self::requestJsonLd($client, 'POST', '/_/uploadable_health/scan');
        self::requestJsonLd($client, 'GET', '/_/uploadable_health');

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeCount('invalidFiles', 1);
        self::assertJsonNodeSame('invalidFiles[0].resource', self::iriOf($tooLarge));
        self::assertJsonNodeSame('invalidFiles[0].field', 'document');
        self::assertJsonNodeCount('invalidFiles[0].violations', 1);
        self::assertStringStartsWith('The file is too large', self::jsonNode('invalidFiles[0].violations[0]'));
    }
}
