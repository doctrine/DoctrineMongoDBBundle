<?php

declare(strict_types=1);

namespace Doctrine\Bundle\MongoDBBundle\Mapping\Driver;

use Doctrine\ODM\MongoDB\Mapping\Annotations\EmbeddedDocument as EmbeddedDocumentAnnotation;
use Doctrine\ODM\MongoDB\Mapping\Annotations\MappedSuperclass as MappedSuperclassAnnotation;
use Doctrine\ODM\MongoDB\Mapping\Attribute\EmbeddedDocument as EmbeddedDocumentAttribute;
use Doctrine\ODM\MongoDB\Mapping\Attribute\MappedSuperclass as MappedSuperclassAttribute;
use Doctrine\ODM\MongoDB\Mapping\Driver\AttributeDriver;
use Doctrine\Persistence\Mapping\Driver\ClassNames;
use ReflectionClass;

use function array_fill_keys;
use function array_keys;
use function is_a;

/**
 * Attribute driver that only claims the classes listed in the locator, and
 * keeps embedded documents and mapped superclasses shareable.
 *
 * @internal
 */
final class DiscoveryAttributeDriver extends AttributeDriver
{
    /** @var array<class-string, true> */
    private readonly array $locatorClasses;

    public function __construct(ClassNames $locator)
    {
        parent::__construct([]);

        $this->locatorClasses = array_fill_keys($locator->getClassNames(), true);
    }

    /** @return list<class-string> */
    public function getAllClassNames(): array
    {
        return array_keys($this->locatorClasses);
    }

    /** @param class-string $className */
    public function isTransient(mixed $className): bool
    {
        if (isset($this->locatorClasses[$className])) {
            return false;
        }

        return ! $this->isShared($className);
    }

    /** @param class-string $className */
    private function isShared(string $className): bool
    {
        foreach ((new ReflectionClass($className))->getAttributes() as $attribute) {
            $name = $attribute->getName();

            if (
                is_a($name, EmbeddedDocumentAttribute::class, true)
                || is_a($name, MappedSuperclassAttribute::class, true)
                || is_a($name, EmbeddedDocumentAnnotation::class, true)
                || is_a($name, MappedSuperclassAnnotation::class, true)
            ) {
                return true;
            }
        }

        return false;
    }
}
