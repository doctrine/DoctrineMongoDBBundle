<?php

declare(strict_types=1);

namespace Doctrine\Bundle\MongoDBBundle\Tests\DependencyInjection\Compiler;

use Doctrine\Bundle\MongoDBBundle\DependencyInjection\Compiler\DocumentAutoDiscoveryPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

use function method_exists;
use function sprintf;

class DocumentAutoDiscoveryPassTest extends TestCase
{
    public function testPopulatesAutoDiscoverLocatorsWithTaggedDocumentClasses(): void
    {
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (! method_exists(ContainerBuilder::class, 'findTaggedResourceIds')) {
            self::markTestSkipped('symfony/dependency-injection 7.3 is required.');
        }

        $container = $this->createContainerWithLocator('default');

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
        self::assertSame(
            [],
            $container->getDefinition('doctrine_mongodb.odm.default_auto_discover_metadata_driver')->getArgument(1),
        );
    }

    public function testIgnoresExcludedClassesWithoutTheDocumentTag(): void
    {
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (! method_exists(ContainerBuilder::class, 'findTaggedResourceIds')) {
            self::markTestSkipped('symfony/dependency-injection 7.3 is required.');
        }

        $container = $this->createContainerWithLocator('default');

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

    public function testExcludesClassesMappedByAnotherDocumentManager(): void
    {
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (! method_exists(ContainerBuilder::class, 'findTaggedResourceIds')) {
            self::markTestSkipped('symfony/dependency-injection 7.3 is required.');
        }

        $container = $this->createContainerWithLocator('default');
        $container->setParameter('doctrine_mongodb.odm.document_managers', [
            'default' => 'doctrine_mongodb.odm.default_document_manager',
            'reporting' => 'doctrine_mongodb.odm.reporting_document_manager',
        ]);

        $reportingChain = new Definition();
        $reportingChain->addMethodCall('addDriver', [new Definition(), 'App\\Reporting\\']);
        $container->setDefinition('doctrine_mongodb.odm.reporting_metadata_driver', $reportingChain);
        $container->setDefinition('doctrine_mongodb.odm.default_metadata_driver', new Definition());

        $stub = new Definition('App\Document\Book');
        $stub->addTag('container.excluded');
        $stub->addTag(DocumentAutoDiscoveryPass::DOCUMENT_TAG);
        $container->setDefinition('App\Document\Book', $stub);

        $stub = new Definition('App\Reporting\Report');
        $stub->addTag('container.excluded');
        $stub->addTag(DocumentAutoDiscoveryPass::DOCUMENT_TAG);
        $container->setDefinition('App\Reporting\Report', $stub);

        (new DocumentAutoDiscoveryPass())->process($container);

        self::assertSame(
            ['App\\Reporting\\'],
            $container->getDefinition('doctrine_mongodb.odm.default_auto_discover_metadata_driver')->getArgument(1),
        );
        self::assertSame(
            ['App\Document\Book'],
            $container->getDefinition('doctrine_mongodb.odm.default_auto_discover_class_locator')->getArgument(0),
        );
    }

    public function testFiltersClassesWithTheDiscoveryMappingPrefixes(): void
    {
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (! method_exists(ContainerBuilder::class, 'findTaggedResourceIds')) {
            self::markTestSkipped('symfony/dependency-injection 7.3 is required.');
        }

        $container = $this->createContainerWithLocator('legacy', ['App\\Legacy\\']);

        foreach (['App\Legacy\Book', 'App\Other\Thing'] as $class) {
            $stub = new Definition($class);
            $stub->addTag('container.excluded');
            $stub->addTag(DocumentAutoDiscoveryPass::DOCUMENT_TAG);
            $container->setDefinition($class, $stub);
        }

        (new DocumentAutoDiscoveryPass())->process($container);

        self::assertSame(
            ['App\Legacy\Book'],
            $container->getDefinition('doctrine_mongodb.odm.legacy_auto_discover_class_locator')->getArgument(0),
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

    /** @param list<string> $prefixes */
    private function createContainerWithLocator(string $managerName, array $prefixes = []): ContainerBuilder
    {
        $container = new ContainerBuilder();

        $locator = new Definition('ClassNames', [[]]);
        $locator->addTag(DocumentAutoDiscoveryPass::LOCATOR_TAG, [
            'document_manager' => $managerName,
            'driver' => sprintf('doctrine_mongodb.odm.%s_auto_discover_metadata_driver', $managerName),
            'prefixes' => $prefixes,
        ]);
        $container->setDefinition(sprintf('doctrine_mongodb.odm.%s_auto_discover_class_locator', $managerName), $locator);

        $container->setDefinition(
            sprintf('doctrine_mongodb.odm.%s_auto_discover_metadata_driver', $managerName),
            new Definition('DiscoveryAttributeDriver', [null, [], $prefixes]),
        );

        return $container;
    }
}
