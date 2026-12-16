<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Fixture\Load;

use Doctrine\Persistence\ObjectManager;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPage;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Fixture\Builder\PageBuilder;
use Silverback\ApiComponentsBundle\Fixture\Builder\PageDataBuilder;
use Silverback\ApiComponentsBundle\Fixture\CwaFixtureSummary;
use Silverback\ApiComponentsBundle\Helper\Route\RouteGeneratorInterface;
use Silverback\ApiComponentsBundle\Helper\Timestamped\TimestampedDataPersister;
use Silverback\ApiComponentsBundle\Utility\RouteName;

/**
 * @internal
 */
final class FixtureRouteWriter
{
    /** @var list<RoutableSpec> */
    private array $specs = [];

    /** @var list<RedirectSpec> */
    private array $redirects = [];

    /** @var array<string, Route> */
    private array $namedRoutes = [];

    /** @var array<string, string> path keyed by name, for routes created by this builder */
    private array $createdRouteNames = [];

    /** @var array<int, true> keyed by spl_object_id of the route spec's builder */
    private array $routedSpecs = [];

    public function __construct(
        private readonly ?ObjectManager $manager,
        private readonly ExistingContentResolver $content,
        private readonly FixtureLoadLog $log,
        private readonly RouteGeneratorInterface $routeGenerator,
        private readonly TimestampedDataPersister $timestampedPersister,
    ) {
    }

    public function addSpec(RoutableSpec $spec): void
    {
        $this->specs[] = $spec;
    }

    public function addRedirect(RedirectSpec $redirect): void
    {
        $this->redirects[] = $redirect;
    }

    public function find(string $routeName): ?Route
    {
        if (!isset($this->namedRoutes[$routeName]) && ($existing = $this->manager?->getRepository(Route::class)->findOneBy(['name' => $routeName])) instanceof Route) {
            $this->content->markExisting($existing);
            $this->namedRoutes[$routeName] = $existing;
        }

        return $this->namedRoutes[$routeName] ?? null;
    }

    public function namedBy(string $routeName, string $referrer): Route
    {
        return $this->find($routeName) ?? throw new \LogicException(\sprintf('%s the route name "%s", but no route in this load or the database has that name. Routes in this load: %s.', $referrer, $routeName, [] === $this->namedRoutes ? 'none' : implode(', ', array_keys($this->namedRoutes))));
    }

    public function to(string|PageBuilder|PageDataBuilder $target, string $referrer): Route
    {
        if (\is_string($target)) {
            return $this->namedBy($target, $referrer);
        }

        return $target->getRoute() ?? $this->atDeclaredPath($target) ?? throw new \LogicException(\sprintf('%s %s, which has no route.', $referrer, $target instanceof PageBuilder ? \sprintf('the page "%s"', $target->getPage()->reference) : \sprintf('the page data %s %s', $target->getPageData()::class, null === $target->getPageData()->getTitle() ? '(untitled)' : \sprintf('"%s"', $target->getPageData()->getTitle()))));
    }

    public function write(): bool
    {
        $hadNew = false;

        foreach ($this->specs as $spec) {
            if ($this->writeOwnRoute($spec)) {
                $hadNew = true;
            }
        }

        foreach ($this->redirects as $redirect) {
            if ($this->writeRedirect($redirect)) {
                $hadNew = true;
            }
        }

        return $this->applyRedirectTo() || $hadNew;
    }

    public function applyRedirectTo(): bool
    {
        $applied = false;
        foreach ($this->specs as $spec) {
            $builder = $spec->builder;
            $decision = $this->content->decisionOf($builder);
            if (null === $decision) {
                continue;
            }
            $routeName = $builder->takeRedirectTo();
            if (null === $routeName || CwaFixtureSummary::CREATED !== $decision) {
                continue;
            }
            $label = $spec->redirectLabel();
            $route = $spec->entity()->getRoute();
            if (null === $route) {
                if (null !== $spec->route) {
                    continue;
                }
                throw new \LogicException(\sprintf('redirectTo(): %s has no route to redirect to "%s".', $label, $routeName));
            }
            $target = $this->namedBy($routeName, \sprintf('The route of %s redirects to', $label));
            if ($target === $route) {
                throw new \LogicException(\sprintf('redirectTo(): %s cannot redirect its own route "%s" to itself.', $label, $route->getPath()));
            }
            $route->setRedirect($target);
            $applied = true;
        }

        return $applied;
    }

    private function writeOwnRoute(RoutableSpec $spec): bool
    {
        $builder = $spec->builder;
        $builderId = spl_object_id($builder);
        if (isset($this->routedSpecs[$builderId])) {
            return false;
        }
        $decision = $this->content->decisionOf($builder) ?? CwaFixtureSummary::CREATED;
        $entity = $spec->entity();
        if (CwaFixtureSummary::SKIPPED === $decision) {
            $this->routedSpecs[$builderId] = true;

            return false;
        }
        if (CwaFixtureSummary::KEPT === $decision) {
            $this->routedSpecs[$builderId] = true;
            $this->register($spec, $this->content->resolve($entity));

            return false;
        }
        if (null !== $entity->getRoute()) {
            return false;
        }
        if (null === $spec->route && ($builder->isWithoutRoute() || null === $entity->getTitle())) {
            $this->routedSpecs[$builderId] = true;

            return false;
        }
        $hadNew = false;
        if (null !== $spec->route) {
            $name = $spec->routeName ?? RouteName::fromPath($spec->route);
            if (null !== $this->content->findOne(Route::class, ['path' => $spec->route]) || null !== $this->content->findOne(Route::class, ['name' => $name])) {
                $this->routedSpecs[$builderId] = true;
                $this->log->note(CwaFixtureSummary::SKIPPED, CwaFixtureSummary::ROUTE, $spec->route, 'path in use');
                $this->register($spec, null);

                return false;
            }
            $route = $this->createExplicitRoute($spec->route, $spec->routeName);
            $spec->attach($route);
            $this->timestampedPersister->persistTimestampedFields($route, true);
            $this->manager->persist($route);
            $this->registerCreated($route, $spec->routeName);
            $this->log->note(CwaFixtureSummary::CREATED, CwaFixtureSummary::ROUTE, $spec->route);
            $hadNew = true;
        } elseif ($spec->generatesRoute()) {
            $route = $this->routeGenerator->create($entity);
            $this->manager->persist($route);
            $generated = $entity->getRoute();
            if (null !== $generated) {
                $this->registerCreated($generated, $spec->routeName);
            }
            $this->log->note(CwaFixtureSummary::CREATED, CwaFixtureSummary::ROUTE, (string) $route->getPath());
            $hadNew = true;
        }
        $this->applyLiveAt($builder, $entity);

        return $hadNew;
    }

    private function writeRedirect(RedirectSpec $redirect): bool
    {
        if (null !== $redirect->route) {
            return false;
        }
        if (null !== $redirect->name && isset($this->createdRouteNames[$redirect->name])) {
            throw new \LogicException(\sprintf('The redirect "%s" cannot be named "%s", because the route "%s" already has that name.', $redirect->path, $redirect->name, $this->createdRouteNames[$redirect->name]));
        }
        $existing = $this->content->findOne(Route::class, ['path' => $redirect->path]);
        if ($existing instanceof Route) {
            $this->content->markExisting($existing);
            $this->namedRoutes[$redirect->name ?? $existing->getName()] = $existing;
            $redirect->settle($existing);
            $this->log->note(CwaFixtureSummary::KEPT, CwaFixtureSummary::ROUTE, $redirect->path);

            return false;
        }
        if (null !== $redirect->name) {
            $named = $this->content->findOne(Route::class, ['name' => $redirect->name]);
            if ($named instanceof Route) {
                $this->content->markExisting($named);
                $this->namedRoutes[$redirect->name] = $named;
                $redirect->settle($named);
                $this->log->note(CwaFixtureSummary::SKIPPED, CwaFixtureSummary::ROUTE, $redirect->path, 'name in use');

                return false;
            }
        }
        $route = $this->createExplicitRoute($redirect->path, $redirect->name ?? $this->uniqueRouteName(RouteName::fromPath($redirect->path)));
        $route->setRedirect($this->to($redirect->to, \sprintf('The redirect "%s" leads to', $redirect->path)));
        $this->timestampedPersister->persistTimestampedFields($route, true);
        $this->manager->persist($route);
        $this->registerCreated($route, null);
        $redirect->settle($route);
        $this->log->note(CwaFixtureSummary::CREATED, CwaFixtureSummary::ROUTE, $redirect->path);

        return true;
    }

    private function registerCreated(Route $route, ?string $routeName): void
    {
        $this->createdRouteNames[$route->getName()] = $route->getPath();
        $this->namedRoutes[$route->getName()] = $route;
        if (null !== $routeName) {
            $this->namedRoutes[$routeName] = $route;
        }
    }

    private function register(RoutableSpec $spec, ?AbstractPage $entity): void
    {
        if (null === $spec->routeName) {
            $route = $entity?->getRoute() ?? (null !== $spec->route ? $this->content->findOne(Route::class, ['path' => $spec->route]) : null);
            if (!$route instanceof Route) {
                return;
            }
            $this->content->markExisting($route);
            foreach (array_unique([$route->getName(), RouteName::fromPath($spec->route ?? $route->getPath())]) as $name) {
                $this->namedRoutes[$name] ??= $route;
            }

            return;
        }
        $route = null !== $spec->route ? $this->content->findOne(Route::class, ['path' => $spec->route]) : null;
        $route ??= $entity?->getRoute() ?? $this->content->findOne(Route::class, ['name' => $spec->routeName]);
        if (!$route instanceof Route) {
            $this->log->notice(\sprintf('The named route `%s` was not found, so getRoute() cannot return it.', $spec->routeName));

            return;
        }
        $this->content->markExisting($route);
        $this->namedRoutes[$spec->routeName] = $route;
        $this->log->debug(\sprintf('Registered the existing route `%s` as `%s`.', $route->getPath(), $spec->routeName));
    }

    private function atDeclaredPath(PageBuilder|PageDataBuilder $target): ?Route
    {
        foreach ($this->specs as $spec) {
            if ($spec->builder === $target && null !== $spec->route) {
                return $this->content->findOne(Route::class, ['path' => $spec->route]);
            }
        }

        return null;
    }

    private function applyLiveAt(PageBuilder|PageDataBuilder $builder, AbstractPage $page): void
    {
        if ($builder->hasLiveAt()) {
            $page->getRoute()?->setLiveAt($builder->getLiveAt());
        }
        if (null !== $builder->getLiveUntil()) {
            $page->getRoute()?->setLiveUntil($builder->getLiveUntil());
        }
    }

    private function createExplicitRoute(string $path, ?string $name): Route
    {
        $route = new Route();
        $route->setPath($path);
        $route->setName($name ?? RouteName::fromPath($path));

        return $route;
    }

    private function uniqueRouteName(string $name): string
    {
        $candidate = $name;
        for ($suffix = 1; isset($this->createdRouteNames[$candidate]) || null !== $this->content->findOne(Route::class, ['name' => $candidate]); ++$suffix) {
            $candidate = RouteName::withSuffix($name, $suffix);
        }

        return $candidate;
    }
}
