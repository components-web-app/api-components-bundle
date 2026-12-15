<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub;

use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\Mercure\Exception\RuntimeException;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Mercure\Jwt\TokenProviderInterface;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Component\Mercure\Update;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class HubStub implements HubInterface
{
    private static bool $unreachable = false;

    private static ?\Throwable $failure = null;

    /** @var list<Update> */
    private static array $published = [];

    private static int $requestStart = 0;

    public function __construct(private readonly TokenFactoryInterface $factory)
    {
    }

    public static function setUnreachable(bool $unreachable): void
    {
        self::$unreachable = $unreachable;
    }

    public static function failWith(?\Throwable $failure): void
    {
        self::$failure = $failure;
    }

    /**
     * @return list<Update>
     */
    public static function getPublished(): array
    {
        return self::$published;
    }

    /**
     * @return list<Update>
     */
    public static function getPublishedSinceRequestStart(): array
    {
        return \array_slice(self::$published, self::$requestStart);
    }

    public static function startRequest(): void
    {
        self::$requestStart = \count(self::$published);
    }

    public static function clearPublished(): void
    {
        self::$published = [];
        self::$requestStart = 0;
    }

    public function publish(Update $update): string
    {
        if (null !== self::$failure) {
            throw self::$failure;
        }
        if (self::$unreachable) {
            throw new RuntimeException('Failed to send an update.', 0, new TransportException('Could not resolve host: example.com'));
        }
        self::$published[] = $update;

        $postData = [
            'topic' => $update->getTopics(),
            'data' => $update->getData(),
            'private' => $update->isPrivate() ? 'on' : null,
            'id' => $update->getId(),
            'type' => $update->getType(),
            'retry' => $update->getRetry(),
        ];

        return json_encode($postData);
    }

    public function getUrl(): string
    {
        return 'https://example.com/.well-known/mercure';
    }

    public function getPublicUrl(): string
    {
        return 'https://example.com/.well-known/mercure';
    }

    public function getProvider(): TokenProviderInterface
    {
        return new StaticTokenProvider('foo');
    }

    public function getFactory(): ?TokenFactoryInterface
    {
        return $this->factory;
    }

    public function getProtocolVersion(): ProtocolVersion
    {
        return ProtocolVersion::V1;
    }

    public function getCookieName(): string
    {
        return '__Secure-mercure_access_token';
    }
}
