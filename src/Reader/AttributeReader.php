<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChamberOrchestra\MetadataBundle\Reader;

use Doctrine\ORM\Mapping\MappingAttribute;

class AttributeReader
{
    /**
     * @param \ReflectionClass<covariant object> $class
     *
     * @return array<class-string, MappingAttribute>
     */
    public function getClassAttributes(\ReflectionClass $class): array
    {
        return $this->convertAttributes($class->getAttributes(MappingAttribute::class, \ReflectionAttribute::IS_INSTANCEOF));
    }

    /**
     * @param \ReflectionClass<covariant object> $class
     */
    public function getClassAttribute(\ReflectionClass $class, string $attributeName): ?MappingAttribute
    {
        return $this->findAttribute($class, $attributeName);
    }

    /**
     * @return array<class-string, MappingAttribute>
     */
    public function getMethodAttributes(\ReflectionMethod $method): array
    {
        return $this->convertAttributes($method->getAttributes(MappingAttribute::class, \ReflectionAttribute::IS_INSTANCEOF));
    }

    public function getMethodAttribute(\ReflectionMethod $method, string $attributeName): ?MappingAttribute
    {
        return $this->findAttribute($method, $attributeName);
    }

    /**
     * @return array<class-string, MappingAttribute>
     */
    public function getPropertyAttributes(\ReflectionProperty $property): array
    {
        return $this->convertAttributes($property->getAttributes(MappingAttribute::class, \ReflectionAttribute::IS_INSTANCEOF));
    }

    public function getPropertyAttribute(\ReflectionProperty $property, string $attributeName): ?MappingAttribute
    {
        return $this->findAttribute($property, $attributeName);
    }

    /**
     * An attribute that may be repeated on one target (`#[ORM\Index]`, `#[ORM\UniqueConstraint]`) is read once: the first instance is returned. The attributes
     * the extensions look for are single, and the repeated ones belong to Doctrine, which reads them itself; a class that carries a repeatable attribute twice
     * must still go through the extension drivers. (PHP itself refuses a repeated attribute that is not repeatable.).
     *
     * @param \ReflectionAttribute<MappingAttribute>[] $reflectionAttributes
     *
     * @return array<class-string, MappingAttribute>
     */
    private function convertAttributes(array $reflectionAttributes): array
    {
        $result = [];
        foreach ($reflectionAttributes as $attr) {
            $result[$attr->getName()] ??= $attr->newInstance();
        }

        return $result;
    }

    /**
     * Instantiates only the requested attribute (the first of a repeated one), not every mapping attribute of the target.
     *
     * @param \ReflectionClass<covariant object>|\ReflectionMethod|\ReflectionProperty $target
     */
    private function findAttribute(\ReflectionClass|\ReflectionMethod|\ReflectionProperty $target, string $attributeName): ?MappingAttribute
    {
        if (!\is_a($attributeName, MappingAttribute::class, true)) {
            return null;
        }

        foreach ($target->getAttributes($attributeName) as $attribute) {
            if ($attribute->getName() === $attributeName) {
                return $attribute->newInstance();
            }
        }

        return null;
    }
}
