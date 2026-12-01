<?php

declare(strict_types=1);

namespace Doctrine\Bundle\MongoDBBundle\Tests\DependencyInjection\Compiler;

use Doctrine\Bundle\MongoDBBundle\DependencyInjection\Compiler\DocumentAutoDiscoveryPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

use function method_exists;

class DocumentAutoDiscoveryPassTest extends TestCase
{
    public function testPopulatesAutoDiscoverLocatorsWithTaggedDocumentClasses(): void
    {
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (! method_exists(ContainerBuilder::class, 'findTaggedResourceIds')) {
            self::markTestSkipped('symfony/dependency-injection 7.3 is required.');
        }

        $container = new ContainerBuilder();

        $locator = new Definition('ClassNames', [[]]);
        $locator->addTag(DocumentAutoDiscoveryPass::LOCATOR_TAG);
        $container->setDefinition('doctrine_mongodb.odm.default_auto_discover_class_locator', $locator);

        $stub = new Definition('App\Document\Book');
        $stub->addTag('container.excluded');
        $stub->addTag(DocumentAutoDiscoveryPass::DOCUMENT_TAG);
        $container->setDefinition('App\Document\Book', $stub);

        $stub = new Definition('App\Document\AbstractContent');
        $stub->setAbstract(true);
        $stub->addTag('container.excluded');
        $stub->addTag(DocumentAutoDiscoveryPass::DOCUMENT_TAG);
        $container->setDefinition('.abstract.App\Document\AbstractContent', $stub);

        (new DocumentAutoDiscoveryPass())->process($container);

        self::assertSame(
            ['App\Document\Book', 'App\Document\AbstractContent'],
            $container->getDefinition('doctrine_mongodb.odm.default_auto_discover_class_locator')->getArgument(0),
        );
    }

    public function testIgnoresExcludedClassesWithoutTheDocumentTag(): void
    {
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (! method_exists(ContainerBuilder::class, 'findTaggedResourceIds')) {
            self::markTestSkipped('symfony/dependency-injection 7.3 is required.');
        }

        $container = new ContainerBuilder();

        $locator = new Definition('ClassNames', [[]]);
        $locator->addTag(DocumentAutoDiscoveryPass::LOCATOR_TAG);
        $container->setDefinition('doctrine_mongodb.odm.default_auto_discover_class_locator', $locator);

        $stub = new Definition('App\Document\Legacy');
        $stub->setAbstract(true);
        $stub->addTag('container.excluded');
        $container->setDefinition('App\Document\Legacy', $stub);

        (new DocumentAutoDiscoveryPass())->process($container);

        self::assertSame(
            [],
            $container->getDefinition('doctrine_mongodb.odm.default_auto_discover_class_locator')->getArgument(0),
        );
    }

    public function testNoOpWithoutAutoDiscoverLocators(): void
    {
        $container = new ContainerBuilder();

        $stub = new Definition('App\Document\Book');
        $stub->setAbstract(true);
        $stub->addTag('container.excluded');
        $stub->addTag(DocumentAutoDiscoveryPass::DOCUMENT_TAG);
        $container->setDefinition('App\Document\Book', $stub);

        (new DocumentAutoDiscoveryPass())->process($container);

        self::assertTrue($container->hasDefinition('App\Document\Book'));
    }
}
