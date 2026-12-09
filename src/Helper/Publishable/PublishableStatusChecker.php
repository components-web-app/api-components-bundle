<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Publishable;

use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Annotation\Publishable;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\Security\PublishablePermissions;
use Silverback\ApiComponentsBundle\Utility\ClassMetadataTrait;
use Silverback\ApiComponentsBundle\Utility\PublicationDate;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;

/**
 * @author Vincent Chalamon <vincent@les-tilleuls.coop>
 * @author Daniel West <daniel@silverback.is>
 */
class PublishableStatusChecker
{
    use ClassMetadataTrait;

    private PublishablePermissions $permissions;

    public function __construct(
        ManagerRegistry $registry,
        private readonly PublishableAttributeReader $attributeReader,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        string $draftPermission,
        ?string $publishPermission = null,
    ) {
        $this->initRegistry($registry);
        $this->permissions = new PublishablePermissions($draftPermission, $publishPermission ?? $draftPermission);
    }

    public function isGranted(object|string $class): bool
    {
        return $this->granted($this->permissions->draft($this->configuration($class)));
    }

    public function isPublishGranted(object|string $class): bool
    {
        return $this->granted($this->permissions->publish($this->configuration($class)));
    }

    private function configuration(object|string $class): ?Publishable
    {
        return $this->attributeReader->isConfigured($class) ? $this->attributeReader->getConfiguration($class) : null;
    }

    private function granted(string $permission): bool
    {
        try {
            return $this->authorizationChecker->isGranted(new Expression($permission));
        } catch (AuthenticationCredentialsNotFoundException) {
            return false;
        }
    }

    public function isActivePublishedAt(object $object): bool
    {
        return PublicationDate::isActive($this->getPublicationDate($object));
    }

    public function hasPublicationDate(object $object): bool
    {
        return null !== $this->getPublicationDate($object);
    }

    public function getPublicationDate(object $object): ?\DateTimeInterface
    {
        if (!$this->attributeReader->isConfigured($object)) {
            throw new \InvalidArgumentException(\sprintf('Object of class %s does not implement publishable configuration.', $object::class));
        }

        $this->initializeLazyObject($object);

        return $this->getClassMetadata($object)->getFieldValue($object, $this->attributeReader->getConfiguration($object)->fieldName);
    }

    private function initializeLazyObject(object $object): void
    {
        $em = $this->registry->getManagerForClass($this->getObjectClass($object));
        if ($em && $em->isUninitializedObject($object)) {
            $em->initializeObject($object);
        }
    }

    public function isRequestForPublished(Request $request): bool
    {
        return $request->query->getBoolean('published', false);
    }

    public function getAttributeReader(): PublishableAttributeReader
    {
        return $this->attributeReader;
    }
}
