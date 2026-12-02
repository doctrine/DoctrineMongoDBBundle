<?php

declare(strict_types=1);

namespace Doctrine\Bundle\MongoDBBundle\Mapping\Driver;

use Doctrine\ODM\MongoDB\Mapping\Driver\AttributeDriver;
use Doctrine\Persistence\Mapping\Driver\ClassLocator;

use function str_starts_with;

/**
 * Attribute driver that only discovers the classes covered by the prefixes
 * declared by its document manager, and ignores the classes explicitly mapped
 * by another document manager.
 *
 * @internal
 */
final class DiscoveryAttributeDriver extends AttributeDriver
{
    /**
     * @param list<string> $excludedPrefixes
     * @param list<string> $includedPrefixes
     */
    public function __construct(
        ClassLocator $locator,
        private readonly array $excludedPrefixes = [],
        private readonly array $includedPrefixes = [],
    ) {
        parent::__construct($locator);
    }

    /** @param class-string $className */
    public function isTransient(mixed $className): bool
    {
        if ($this->includedPrefixes !== [] && ! self::startsWithAny($className, $this->includedPrefixes)) {
            return true;
        }

        if (self::startsWithAny($className, $this->excludedPrefixes)) {
            return true;
        }

        return parent::isTransient($className);
    }

    /** @param list<string> $prefixes */
    private static function startsWithAny(string $className, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($className, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
