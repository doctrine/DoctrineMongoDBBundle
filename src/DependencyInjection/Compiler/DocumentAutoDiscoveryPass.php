<?php

declare(strict_types=1);

namespace Doctrine\Bundle\MongoDBBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function array_filter;
use function array_keys;
use function array_unique;
use function array_values;
use function assert;
use function is_array;
use function is_string;
use function method_exists;
use function sprintf;
use function str_starts_with;

/**
 * Fills the ClassNames locators of the auto-discovery metadata drivers with the
 * document classes tagged during the container scan, excluding the classes
 * explicitly mapped by another document manager.
 *
 * @internal
 */
final class DocumentAutoDiscoveryPass implements CompilerPassInterface
{
    /** Tag on the ClassNames locator services created by the extension. */
    public const LOCATOR_TAG = 'doctrine_mongodb.odm.auto_discover_class_locator';

    /** Tag applied to document classes by the attribute autoconfiguration. */
    public const DOCUMENT_TAG = 'doctrine_mongodb.odm.document';

    public function process(ContainerBuilder $container): void
    {
        // findTaggedResourceIds() was added in symfony/dependency-injection 7.3.
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (! method_exists($container, 'findTaggedResourceIds')) {
            return;
        }

        $classes = [];
        // The second argument is ignored before Symfony 8.0, where abstract
        // resources are returned anyway.
        // The tag is always consumed, even without locator, so that UnusedTagsPass
        // does not report it when the auto-discovery option is not enabled.
        foreach ($container->findTaggedResourceIds(self::DOCUMENT_TAG, false) as $id => $tags) {
            $class = $container->getDefinition($id)->getClass();
            assert($class !== null);

            $classes[] = $class;
        }

        $prefixesByManager = $this->getExplicitMappingPrefixes($container);
        $locators          = [];
        foreach ($container->findTaggedServiceIds(self::LOCATOR_TAG) as $locatorId => $tags) {
            $attributes  = $tags[0] ?? [];
            $managerName = $attributes['document_manager'] ?? null;
            $driverId    = $attributes['driver'] ?? null;
            $included    = $attributes['prefixes'] ?? [];

            if (! is_string($managerName) || ! is_string($driverId) || ! $container->hasDefinition($driverId) || ! is_array($included)) {
                continue;
            }

            $included                        = array_values(array_filter($included, static fn (mixed $prefix): bool => is_string($prefix)));
            $locators[$locatorId]            = [
                'manager' => $managerName,
                'driver' => $driverId,
                'included' => $included,
            ];
            $prefixesByManager[$managerName] = array_values(array_unique([
                ...($prefixesByManager[$managerName] ?? []),
                ...$included,
            ]));
        }

        foreach ($locators as $locatorId => $locator) {
            $excludedPrefixes = [];
            foreach ($prefixesByManager as $otherManager => $prefixes) {
                if ($otherManager === $locator['manager']) {
                    continue;
                }

                $excludedPrefixes = [...$excludedPrefixes, ...$prefixes];
            }

            $excludedPrefixes = array_values(array_unique($excludedPrefixes));

            $container->getDefinition($locator['driver'])->replaceArgument(1, $excludedPrefixes);
            $container->getDefinition($locatorId)->replaceArgument(0, array_values(array_filter(
                $classes,
                static fn (string $class): bool => ($locator['included'] === [] || self::startsWithAny($class, $locator['included']))
                    && ! self::startsWithAny($class, $excludedPrefixes),
            )));
        }
    }

    /** @return array<string, list<string>> The explicit mapping prefixes of each document manager. */
    private function getExplicitMappingPrefixes(ContainerBuilder $container): array
    {
        if (! $container->hasParameter('doctrine_mongodb.odm.document_managers')) {
            return [];
        }

        /** @var array<string, string> $managers */
        $managers = $container->getParameter('doctrine_mongodb.odm.document_managers');

        $prefixesByManager = [];
        foreach (array_keys($managers) as $name) {
            $chainId = sprintf('doctrine_mongodb.odm.%s_metadata_driver', $name);
            if (! $container->hasDefinition($chainId)) {
                continue;
            }

            foreach ($container->getDefinition($chainId)->getMethodCalls() as [$method, $arguments]) {
                $prefix = $arguments[1] ?? null;
                if ($method !== 'addDriver' || ! is_string($prefix)) {
                    continue;
                }

                $prefix = $container->getParameterBag()->resolveValue($prefix);
                if (! is_string($prefix) || $prefix === '') {
                    continue;
                }

                $prefixesByManager[$name][] = $prefix;
            }
        }

        return $prefixesByManager;
    }

    /** @param list<string> $prefixes */
    private static function startsWithAny(string $class, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($class, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
