<?php

declare(strict_types=1);

namespace Doctrine\Bundle\MongoDBBundle\Tests\DependencyInjection\Compiler;

use Doctrine\Bundle\MongoDBBundle\DependencyInjection\Compiler\DocumentAutoDiscoveryPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;

use function method_exists;
use function sprintf;

class DocumentAutoDiscoveryPassTest extends TestCase
{
    public function testPopulatesAutoDiscoverLocatorsWithTaggedDocumentClasses(): void
    {
        $this->requireResourceTags();

        $container = $this->createContainerWithLocator('default');
        $this->addDocument($container, 'App\Document\Book');
        $this->addDocument($container, 'App\Document\AbstractContent');

        (new DocumentAutoDiscoveryPass())->process($container);

        self::assertSame(
            ['App\Document\Book', 'App\Document\AbstractContent'],
            $container->getDefinition('doctrine_mongodb.odm.default_auto_discover_class_locator')->getArgument(0),
        );
    }

    public function testIgnoresExcludedClassesWithoutTheDocumentTag(): void
    {
        $this->requireResourceTags();

        $container = $this->createContainerWithLocator('default');

        $stub = new Definition('App\Document\Legacy');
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
        $this->requireResourceTags();

        $container = $this->createContainerWithLocator('default');
        $container->setParameter('doctrine_mongodb.odm.document_managers', [
            'default' => 'doctrine_mongodb.odm.default_document_manager',
            'reporting' => 'doctrine_mongodb.odm.reporting_document_manager',
        ]);

        $reportingChain = new Definition();
        $reportingChain->addMethodCall('addDriver', [new Definition(), 'App\\Reporting\\']);
        $container->setDefinition('doctrine_mongodb.odm.reporting_metadata_driver', $reportingChain);
        $container->setDefinition('doctrine_mongodb.odm.default_metadata_driver', new Definition());

        $this->addDocument($container, 'App\Document\Book');
        $this->addDocument($container, 'App\Reporting\Report');

        (new DocumentAutoDiscoveryPass())->process($container);

        self::assertSame(
            ['App\Document\Book'],
            $container->getDefinition('doctrine_mongodb.odm.default_auto_discover_class_locator')->getArgument(0),
        );
    }

    public function testFiltersClassesWithTheDiscoveryMappingPrefixes(): void
    {
        $this->requireResourceTags();

        $container = $this->createContainerWithLocator('legacy', ['App\\Legacy\\']);
        $this->addDocument($container, 'App\Legacy\Book');
        $this->addDocument($container, 'App\Other\Thing');

        (new DocumentAutoDiscoveryPass())->process($container);

        self::assertSame(
            ['App\Legacy\Book'],
            $container->getDefinition('doctrine_mongodb.odm.legacy_auto_discover_class_locator')->getArgument(0),
        );
    }

    public function testRejectsIdenticalDiscoveryPrefixes(): void
    {
        $this->requireResourceTags();

        $container = $this->createContainerWithLocator('legacy', ['App\\Legacy\\']);
        $this->addLocator($container, 'reporting', ['App\\Legacy\\']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/already mapped by the "legacy" document manager/');

        (new DocumentAutoDiscoveryPass())->process($container);
    }

    public function testRejectsDiscoveryPrefixNestedInForeignExplicitPrefix(): void
    {
        $this->requireResourceTags();

        $container = $this->createContainerWithLocator('legacy', ['App\\Legacy\\']);
        $container->setParameter('doctrine_mongodb.odm.document_managers', [
            'legacy' => 'doctrine_mongodb.odm.legacy_document_manager',
            'main' => 'doctrine_mongodb.odm.main_document_manager',
        ]);

        $mainChain = new Definition();
        $mainChain->addMethodCall('addDriver', [new Definition(), 'App\\']);
        $container->setDefinition('doctrine_mongodb.odm.main_metadata_driver', $mainChain);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/is nested in the "App\\\\" prefix of the "main" document manager/');

        (new DocumentAutoDiscoveryPass())->process($container);
    }

    public function testRejectsSeveralCatchAllManagers(): void
    {
        $this->requireResourceTags();

        $container = $this->createContainerWithLocator('dm1');
        $this->addLocator($container, 'dm2');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('without a discovery prefix on more than one manager (found in "dm1", "dm2")');

        (new DocumentAutoDiscoveryPass())->process($container);
    }

    public function testNoOpWithoutAutoDiscoverLocators(): void
    {
        $container = new ContainerBuilder();
        $this->addDocument($container, 'App\Document\Book');

        (new DocumentAutoDiscoveryPass())->process($container);

        self::assertTrue($container->hasDefinition('App\Document\Book'));
    }

    /** @param list<string> $prefixes */
    private function addLocator(ContainerBuilder $container, string $managerName, array $prefixes = []): void
    {
        $locator = new Definition('ClassNames', [[]]);
        $locator->addTag(DocumentAutoDiscoveryPass::LOCATOR_TAG, [
            'document_manager' => $managerName,
            'prefixes' => $prefixes,
        ]);
        $container->setDefinition(sprintf('doctrine_mongodb.odm.%s_auto_discover_class_locator', $managerName), $locator);
    }

    /** @param list<string> $prefixes */
    private function createContainerWithLocator(string $managerName, array $prefixes = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $this->addLocator($container, $managerName, $prefixes);

        return $container;
    }

    private function addDocument(ContainerBuilder $container, string $class): void
    {
        $stub = new Definition($class);
        $stub->addTag('container.excluded');
        $stub->addTag(DocumentAutoDiscoveryPass::DOCUMENT_TAG);
        $container->setDefinition($class, $stub);
    }

    private function requireResourceTags(): void
    {
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (! method_exists(ContainerBuilder::class, 'findTaggedResourceIds')) {
            self::markTestSkipped('symfony/dependency-injection 7.3 is required.');
        }
    }
}
