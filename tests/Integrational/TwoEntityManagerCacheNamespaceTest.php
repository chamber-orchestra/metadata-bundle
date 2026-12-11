<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use ChamberOrchestra\MetadataBundle\Mapping\ExtensionMetadataInterface;
use ChamberOrchestra\MetadataBundle\Mapping\ORM\ExtensionMetadataFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Tests\Fixtures\Doctrine\Article;

/**
 * The README recipe: two real EMs sharing one metadata pool, the namespace is the EM name resolved through ManagerRegistry.
 */
final class TwoEntityManagerCacheNamespaceTest extends KernelTestCase
{
    protected static function getKernelClass(): string
    {
        return TwoEntityManagerKernel::class;
    }

    public function testEntityManagersSharingAPoolAreIsolatedByTheNameResolvedThroughTheRegistry(): void
    {
        self::bootKernel();
        $registry = self::getContainer()->get('doctrine');
        $pool = new ArrayAdapter();
        $ems = [];
        foreach (['default', 'other'] as $name) {
            $ems[$name] = $registry->getManager($name);
            $ems[$name]->getConfiguration()->setMetadataCache($pool);
        }
        self::assertNotSame($ems['default'], $ems['other']);

        $named = static fn () => new class($registry) extends ExtensionMetadataFactory {
            public int $loads = 0;

            public function __construct(private readonly ManagerRegistry $registry)
            {
                parent::__construct([]);
            }

            protected function doLoadMetadata(ExtensionMetadataInterface $class): void
            {
                ++$this->loads;
            }

            protected function getCacheNamespaceFor(EntityManagerInterface $em): string
            {
                foreach ($this->registry->getManagers() as $name => $manager) {
                    if ($manager === $em) {
                        return (string) $name;
                    }
                }

                throw new \LogicException('Unknown entity manager.');
            }
        };

        $cold = $named();
        foreach ($ems as $em) {
            $cold->getMetadataFor($em, $em->getClassMetadata(Article::class));
        }
        self::assertSame(2, $cold->loads, 'each EM gets its own persistent entry');

        $warm = $named();
        foreach ($ems as $em) {
            $warm->getMetadataFor($em, $em->getClassMetadata(Article::class));
        }
        self::assertSame(0, $warm->loads, 'the names are stable, so a fresh factory reads both entries');
    }
}
