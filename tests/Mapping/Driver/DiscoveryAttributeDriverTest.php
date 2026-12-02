<?php

declare(strict_types=1);

namespace Doctrine\Bundle\MongoDBBundle\Tests\Mapping\Driver;

use Doctrine\Bundle\MongoDBBundle\Mapping\Driver\DiscoveryAttributeDriver;
use Doctrine\Bundle\MongoDBBundle\Tests\DependencyInjection\Fixtures\Bundles\AttributesBundle\Document\TestDocument as AttributesBundleDocument;
use Doctrine\Bundle\MongoDBBundle\Tests\DependencyInjection\Fixtures\Bundles\DocumentListenerBundle\Document\TestDocument as DocumentListenerBundleDocument;
use Doctrine\Persistence\Mapping\Driver\ClassNames;
use PHPUnit\Framework\TestCase;

class DiscoveryAttributeDriverTest extends TestCase
{
    private const EXCLUDED_PREFIX = 'Doctrine\Bundle\MongoDBBundle\Tests\DependencyInjection\Fixtures\Bundles\DocumentListenerBundle\\';

    public function testReturnsTransientForClassesMappedByAnotherManager(): void
    {
        $driver = new DiscoveryAttributeDriver(new ClassNames([]), [self::EXCLUDED_PREFIX]);

        self::assertTrue($driver->isTransient(DocumentListenerBundleDocument::class));
        self::assertFalse($driver->isTransient(AttributesBundleDocument::class));
    }

    public function testIncludedPrefixesLimitTheMappedClasses(): void
    {
        $driver = new DiscoveryAttributeDriver(
            new ClassNames([AttributesBundleDocument::class, DocumentListenerBundleDocument::class]),
            [],
            ['Doctrine\Bundle\MongoDBBundle\Tests\DependencyInjection\Fixtures\Bundles\AttributesBundle\\'],
        );

        self::assertFalse($driver->isTransient(AttributesBundleDocument::class));
        self::assertTrue($driver->isTransient(DocumentListenerBundleDocument::class));
        self::assertSame([AttributesBundleDocument::class], $driver->getAllClassNames());
    }

    public function testExcludedClassesAreLeftOutOfTheClassList(): void
    {
        $driver = new DiscoveryAttributeDriver(
            new ClassNames([AttributesBundleDocument::class, DocumentListenerBundleDocument::class]),
            [self::EXCLUDED_PREFIX],
        );

        self::assertSame([AttributesBundleDocument::class], $driver->getAllClassNames());
    }
}
