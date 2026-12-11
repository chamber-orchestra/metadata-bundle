<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Unit\Mapping;

use ChamberOrchestra\MetadataBundle\Mapping\AbstractExtensionMetadataFactory;
use ChamberOrchestra\MetadataBundle\Mapping\ExtensionMetadataInterface;
use ChamberOrchestra\MetadataBundle\Mapping\ORM\ExtensionMetadata;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata as OrmClassMetadata;
use Doctrine\ORM\Mapping\EmbeddedClassMapping;
use Doctrine\Persistence\Mapping\ClassMetadata;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Tests\Fixtures\Entity\EmbeddedValue;
use Tests\Fixtures\Entity\EntityWithEmbedded;

final class AbstractExtensionMetadataFactoryTest extends TestCase
{
    public function testCachesLoadedMetadataInMemory(): void
    {
        $factory = new TestExtensionMetadataFactory();

        $configuration = new Configuration();

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConfiguration')->willReturn($configuration);

        $metadata = new OrmClassMetadata(EntityWithEmbedded::class);

        $first = $factory->getMetadataFor($entityManager, $metadata);
        $second = $factory->getMetadataFor($entityManager, $metadata);

        self::assertSame($first, $second);
        self::assertSame(1, $factory->loadCalls);
    }

    public function testUsesMetadataCacheAndLoadsEmbeddedMetadata(): void
    {
        $cache = new ArrayAdapter();
        $configuration = new Configuration();
        $configuration->setMetadataCache($cache);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConfiguration')->willReturn($configuration);

        $metadata = new OrmClassMetadata(EntityWithEmbedded::class);
        $metadata->embeddedClasses = [
            'embedded' => new EmbeddedClassMapping(EmbeddedValue::class),
        ];

        $embeddedMetadata = new OrmClassMetadata(EmbeddedValue::class);

        $entityManager
            ->expects(self::exactly(2))
            ->method('getClassMetadata')
            ->with(EmbeddedValue::class)
            ->willReturn($embeddedMetadata);

        $factory = new TestExtensionMetadataFactory();

        $first = $factory->getMetadataFor($entityManager, $metadata);

        self::assertSame(2, $factory->loadCalls);
        self::assertSame(0, $factory->wakeupCalls);
        self::assertArrayHasKey('embedded', $first->getEmbeddedMetadata());

        $secondFactory = new TestExtensionMetadataFactory();

        $second = $secondFactory->getMetadataFor($entityManager, $metadata);

        self::assertSame(0, $secondFactory->loadCalls);
        self::assertSame(2, $secondFactory->wakeupCalls);
        self::assertArrayHasKey('embedded', $second->getEmbeddedMetadata());

        // Verify metadata is functionally usable after cache restoration
        self::assertSame(EntityWithEmbedded::class, $second->getName());
        self::assertSame(EntityWithEmbedded::class, $second->getOriginMetadata()->getName());
    }

    public function testClassNamesThatSanitizeAlikeGetIndependentCacheEntries(): void
    {
        $cache = new ArrayAdapter();
        $configuration = new Configuration();
        $configuration->setMetadataCache($cache);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConfiguration')->willReturn($configuration);

        $factory = new TestExtensionMetadataFactory();
        $a = $factory->getMetadataFor($entityManager, new OrmClassMetadata(\Tests\Fixtures\Entity\Pair\X_Y::class));
        $b = $factory->getMetadataFor($entityManager, new OrmClassMetadata(\Tests\Fixtures\Entity\Pair_X\Y::class));
        self::assertSame(2, $factory->loadCalls);

        // warm start: a fresh factory must restore each class from its own entry
        $warm = new TestExtensionMetadataFactory();
        $wa = $warm->getMetadataFor($entityManager, new OrmClassMetadata(\Tests\Fixtures\Entity\Pair\X_Y::class));
        $wb = $warm->getMetadataFor($entityManager, new OrmClassMetadata(\Tests\Fixtures\Entity\Pair_X\Y::class));
        self::assertSame(0, $warm->loadCalls);
        self::assertSame(\Tests\Fixtures\Entity\Pair\X_Y::class, $wa->getName());
        self::assertSame(\Tests\Fixtures\Entity\Pair_X\Y::class, $wb->getName());
        self::assertNotSame($a->getName(), $b->getName());
    }

    public function testCacheKeyIsPsrValidAndSeparatesFactoryNamespaces(): void
    {
        $cache = new ArrayAdapter();
        $configuration = new Configuration();
        $configuration->setMetadataCache($cache);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConfiguration')->willReturn($configuration);

        $metadata = new OrmClassMetadata(EntityWithEmbedded::class);
        (new TestExtensionMetadataFactory())->getMetadataFor($entityManager, $metadata);
        $other = new TestExtensionMetadataFactory('Other');
        $other->getMetadataFor($entityManager, $metadata);

        self::assertSame(1, $other->loadCalls, 'a different factory namespace does not reuse the entry');
        $keys = \array_keys((fn () => $this->values)->call($cache));
        self::assertCount(2, $keys);
        foreach ($keys as $key) {
            self::assertMatchesRegularExpression('/^[A-Za-z0-9_.]{1,64}$/', $key);
        }
    }

    public function testEntityManagersSharingAPoolAreIsolatedByExplicitNamespace(): void
    {
        $cache = new ArrayAdapter();
        $ems = [];
        foreach (['a', 'b'] as $name) {
            $configuration = new Configuration();
            $configuration->setMetadataCache($cache);
            $ems[$name] = $this->createStub(EntityManagerInterface::class);
            $ems[$name]->method('getConfiguration')->willReturn($configuration);
        }
        $metadata = new OrmClassMetadata(EntityWithEmbedded::class);
        $names = new \SplObjectStorage();
        $names[$ems['a']] = 'a';
        $names[$ems['b']] = 'b';

        $isolated = new PerEmFactory($names);
        $isolated->getMetadataFor($ems['a'], $metadata);
        $isolated->getMetadataFor($ems['b'], $metadata);
        self::assertSame(2, $isolated->loadCalls, 'each EM gets its own persistent entry');
        $warm = new PerEmFactory($names);
        $warm->getMetadataFor($ems['a'], $metadata);
        $warm->getMetadataFor($ems['b'], $metadata);
        self::assertSame(0, $warm->loadCalls);
        self::assertCount(2, (fn () => $this->values)->call($cache));

        // default namespace: documented shared entry, so a second EM reuses the first one's metadata
        $shared = new TestExtensionMetadataFactory('Shared');
        $shared->getMetadataFor($ems['a'], $metadata);
        $shared->getMetadataFor($ems['b'], $metadata);
        self::assertSame(1, $shared->loadCalls);
    }
}

final class PerEmFactory extends AbstractExtensionMetadataFactory
{
    public int $loadCalls = 0;

    /** @param \SplObjectStorage<EntityManagerInterface, string> $names */
    public function __construct(private readonly \SplObjectStorage $names)
    {
    }

    protected function doLoadMetadata(ExtensionMetadataInterface $class): void
    {
        ++$this->loadCalls;
    }

    protected function newClassMetadataInstance(ClassMetadata $metadata): ExtensionMetadataInterface
    {
        return new ExtensionMetadata($metadata);
    }

    protected function getCacheNamespaceFor(EntityManagerInterface $em): string
    {
        return $this->names[$em];
    }
}

final class TestExtensionMetadataFactory extends AbstractExtensionMetadataFactory
{
    public int $loadCalls = 0;
    public int $wakeupCalls = 0;

    public function __construct(private readonly string $namespace = 'TestFactory')
    {
    }

    protected function doLoadMetadata(ExtensionMetadataInterface $class): void
    {
        ++$this->loadCalls;
    }

    protected function newClassMetadataInstance(ClassMetadata $metadata): ExtensionMetadataInterface
    {
        return new ExtensionMetadata($metadata);
    }

    protected function getCacheNamespace(): string
    {
        return $this->namespace;
    }

    protected function wakeup(EntityManagerInterface $em, ClassMetadata $classMetadata, ExtensionMetadataInterface $extensionMetadata): void
    {
        ++$this->wakeupCalls;

        parent::wakeup($em, $classMetadata, $extensionMetadata);
    }
}
