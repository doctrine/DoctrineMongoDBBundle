<?php

declare(strict_types=1);

namespace Doctrine\Bundle\MongoDBBundle\Tests\Mapping\Driver;

use Doctrine\Bundle\MongoDBBundle\Mapping\Driver\DiscoveryAttributeDriver;
use Doctrine\Bundle\MongoDBBundle\Tests\DependencyInjection\Fixtures\Bundles\AttributesBundle\Document\TestDocument as AttributesBundleDocument;
use Doctrine\Bundle\MongoDBBundle\Tests\DependencyInjection\Fixtures\Bundles\DocumentListenerBundle\Document\TestDocument as DocumentListenerBundleDocument;
use Doctrine\Bundle\MongoDBBundle\Tests\Mapping\Driver\Fixtures\EmbeddedDocumentFixture;
use Doctrine\Bundle\MongoDBBundle\Tests\Mapping\Driver\Fixtures\MappedSuperclassFixture;
use Doctrine\Persistence\Mapping\Driver\ClassNames;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

use function class_exists;

class DiscoveryAttributeDriverTest extends TestCase
{
    protected function setUp(): void
    {
        if (! class_exists(ClassNames::class)) {
            self::markTestSkipped('doctrine/persistence 4.1 is required.');
        }
    }

    public function testReturnsFalseForClassesInTheLocator(): void
    {
        $driver = new DiscoveryAttributeDriver(new ClassNames([AttributesBundleDocument::class]));

        self::assertFalse($driver->isTransient(AttributesBundleDocument::class));
    }

    public function testReturnsTrueForUnlistedRootClasses(): void
    {
        $driver = new DiscoveryAttributeDriver(new ClassNames([AttributesBundleDocument::class]));

        self::assertTrue($driver->isTransient(DocumentListenerBundleDocument::class));
    }

    /** @param class-string $className */
    #[TestWith([EmbeddedDocumentFixture::class])]
    #[TestWith([MappedSuperclassFixture::class])]
    public function testReturnsFalseForSharedClassesOutsideTheLocator(string $className): void
    {
        $driver = new DiscoveryAttributeDriver(new ClassNames([AttributesBundleDocument::class]));

        self::assertFalse($driver->isTransient($className));
    }

    public function testReturnsTheLocatorClasses(): void
    {
        $driver = new DiscoveryAttributeDriver(new ClassNames([AttributesBundleDocument::class]));

        self::assertSame([AttributesBundleDocument::class], $driver->getAllClassNames());
    }
}
