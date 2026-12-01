<?php

declare(strict_types=1);

namespace Doctrine\Bundle\MongoDBBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function array_keys;
use function assert;
use function method_exists;

/**
 * Fills the ClassNames locators of the auto-discovery metadata drivers with the
 * document classes tagged during the container scan.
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

            $classes[$class] = true;
        }

        foreach (array_keys($container->findTaggedServiceIds(self::LOCATOR_TAG)) as $locatorId) {
            $container->getDefinition($locatorId)->replaceArgument(0, array_keys($classes));
        }
    }
}
