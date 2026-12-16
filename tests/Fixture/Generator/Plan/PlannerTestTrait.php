<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Fixture\Generator\Plan;

use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\AttributeReader\TimestampedAttributeReader;
use Cwa\ApiBundle\AttributeReader\UploadableAttributeReader;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Fixture\Generator\Plan\ComponentPlan;
use Cwa\ApiBundle\Fixture\Generator\Plan\MethodPlan;
use Cwa\ApiBundle\Fixture\Generator\Plan\ScaffoldPlan;
use Cwa\ApiBundle\Fixture\Generator\Site\EntityStateReader;
use Cwa\ApiBundle\Fixture\Generator\StoredFileExporter;
use Cwa\ApiBundle\Flysystem\FilesystemProvider;
use Cwa\ApiBundle\Tests\Fixture\Generator\GeneratorSiteTrait;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\ServiceLocator;

trait PlannerTestTrait
{
    use GeneratorSiteTrait;

    private function stateReader(ManagerRegistry $registry): EntityStateReader
    {
        return new EntityStateReader($registry, new UploadableAttributeReader($registry, true), new PublishableAttributeReader($registry), new TimestampedAttributeReader($registry));
    }

    private function storedFileExporter(): StoredFileExporter
    {
        return new StoredFileExporter(new FilesystemProvider(new ServiceLocator(['local' => fn () => $this->filesystem])), sys_get_temp_dir() . '/cwa-planner-test-assets');
    }

    /**
     * @param list<MethodPlan> $methods
     *
     * @return array<string, MethodPlan>
     */
    private function methodsByName(array $methods): array
    {
        $byName = [];
        foreach (ScaffoldPlan::inFileOrder($methods) as $method) {
            $byName[$method->name] = $method;
        }

        return $byName;
    }

    /**
     * @param list<ComponentPlan> $plans
     *
     * @return list<string>
     */
    private function names(array $plans): array
    {
        return array_map(static fn (ComponentPlan $plan): string => $plan->name, $plans);
    }

    private function ownGroup(AbstractComponent $owner, string $name): ComponentGroup
    {
        $iri = '/component/dummy_components/' . spl_object_id($owner);
        $group = new ComponentGroup();
        $group->reference = $name . '_' . $iri;
        $group->location = $iri;
        $owner->addComponentGroup($group);
        $group->components->add($owner);

        return $group;
    }
}
