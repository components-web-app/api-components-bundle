<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Validator\Constraints;

use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\Core\CollaborationState;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageData;
use Cwa\ApiBundle\Tests\Helper\Publishable\PublishableDatabaseTrait;
use Cwa\ApiBundle\Validator\Constraints\CurrentResourceVersion;
use Cwa\ApiBundle\Validator\Constraints\CurrentResourceVersionValidator;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

class CurrentResourceVersionValidatorTest extends ConstraintValidatorTestCase
{
    use PublishableDatabaseTrait;

    protected function createValidator(): ConstraintValidatorInterface
    {
        $this->setUpPublishableDatabase();

        return new CurrentResourceVersionValidator($this->registry);
    }

    public function test_a_stored_state_keeping_its_stored_version_is_valid_after_its_content_moved_on(): void
    {
        $state = $this->storedStateAtVersionOneOfAComponentNowAtTwo();
        $this->setObject($state);

        $this->validator->validate(1, new CurrentResourceVersion());

        $this->assertNoViolation();
    }

    public function test_a_stored_state_given_another_old_version_is_refused(): void
    {
        $state = $this->storedStateAtVersionOneOfAComponentNowAtTwo();
        $this->setObject($state);

        $this->validator->validate(3, new CurrentResourceVersion());

        $this->buildViolation('This state is for version {{ given }}, but the content is now at version {{ current }}.')
            ->setParameter('{{ given }}', '3')
            ->setParameter('{{ current }}', '2')
            ->assertRaised();
    }

    public function test_a_stored_state_given_the_current_version_is_valid(): void
    {
        $state = $this->storedStateAtVersionOneOfAComponentNowAtTwo();
        $this->setObject($state);

        $this->validator->validate(2, new CurrentResourceVersion());

        $this->assertNoViolation();
    }

    private function storedStateAtVersionOneOfAComponentNowAtTwo(): CollaborationState
    {
        $component = new DummyHtmlContent();
        $component->html = '<p>Before</p>';
        $this->entityManager->persist($component);
        $state = (new CollaborationState())->setComponent($component)->setField('html')->setState('AQID')->setHtmlHash('hash')->setForVersion(1);
        $this->entityManager->persist($state);
        $this->entityManager->flush();
        $component->html = '<p>After</p>';
        $this->entityManager->flush();
        self::assertSame(2, $component->getResourceVersion());

        return $state;
    }

    public function test_a_version_equal_to_the_components_current_version_is_valid(): void
    {
        $this->setObject(self::stateFor(self::componentAt(3)));

        $this->validator->validate(3, new CurrentResourceVersion());

        $this->assertNoViolation();
    }

    public function test_an_older_version_names_both_versions(): void
    {
        $this->setObject(self::stateFor(self::componentAt(3)));

        $this->validator->validate(2, new CurrentResourceVersion());

        $this->buildViolation('This state is for version {{ given }}, but the content is now at version {{ current }}.')
            ->setParameter('{{ given }}', '2')
            ->setParameter('{{ current }}', '3')
            ->assertRaised();
    }

    public function test_a_later_version_is_refused_too(): void
    {
        $this->setObject(self::stateFor(self::componentAt(3)));

        $this->validator->validate(4, new CurrentResourceVersion());

        $this->buildViolation('This state is for version {{ given }}, but the content is now at version {{ current }}.')
            ->setParameter('{{ given }}', '4')
            ->setParameter('{{ current }}', '3')
            ->assertRaised();
    }

    public function test_page_data_is_compared_with_its_own_version(): void
    {
        $pageData = new PageData();
        self::setVersion($pageData, 5);
        $state = new CollaborationState();
        $state->setPageData($pageData);
        $this->setObject($state);

        $this->validator->validate(5, new CurrentResourceVersion());

        $this->assertNoViolation();
    }

    public function test_a_missing_version_is_left_to_not_null(): void
    {
        $this->setObject(self::stateFor(self::componentAt(3)));

        $this->validator->validate(null, new CurrentResourceVersion());

        $this->assertNoViolation();
    }

    public function test_a_state_with_no_component_or_page_data_is_left_to_its_own_rule(): void
    {
        $this->setObject(new CollaborationState());

        $this->validator->validate(1, new CurrentResourceVersion());

        $this->assertNoViolation();
    }

    public function test_an_object_that_is_not_a_state_is_ignored(): void
    {
        $this->setObject(self::componentAt(3));

        $this->validator->validate(1, new CurrentResourceVersion());

        $this->assertNoViolation();
    }

    public function test_another_constraint_is_refused(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate(1, new NotBlank());
    }

    private static function componentAt(int $version): DummyComponent
    {
        $component = new DummyComponent();
        self::setVersion($component, $version);

        return $component;
    }

    private static function stateFor(DummyComponent $component): CollaborationState
    {
        return (new CollaborationState())->setComponent($component);
    }

    private static function setVersion(AbstractComponent|AbstractPageData $resource, int $version): void
    {
        (new \ReflectionProperty($resource instanceof AbstractComponent ? AbstractComponent::class : AbstractPageData::class, 'resourceVersion'))->setValue($resource, $version);
    }
}
