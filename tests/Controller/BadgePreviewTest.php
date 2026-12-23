<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Badge;
use App\Entity\BadgeAward;
use App\Service\Badge\BadgePreview;
use App\Tests\PurgesDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * La page de test des badges (#145) : elle joue tout le catalogue avec un
 * dessin par niveau, et n'écrit rien.
 */
final class BadgePreviewTest extends WebTestCase
{
    use PurgesDatabase;

    public function testEveryBadgeOfTheCatalogueHasItsDrawing(): void
    {
        self::bootKernel();

        // Le catalogue public seul : les secrets de test n'ont pas tous un dessin.
        $public = array_filter(static::getContainer()->get(BadgePreview::class)->all(), static fn (array $item): bool => !$item['secret']);
        $missing = array_filter($public, static fn (array $item): bool => null === $item['svg']);

        self::assertNotEmpty($public);
        self::assertSame([], array_column($missing, 'name'));
    }

    public function testPlayingTheWholeCatalogueStoresNothing(): void
    {
        $client = static::createClient();
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->purgeDatabase($em);

        $crawler = $client->request('GET', '/_dev/badges?from=0&still=1');
        self::assertResponseIsSuccessful();

        // « Continuer » à la dernière scène : retour à la grille, jamais un POST.
        $client->submit($crawler->filter('dialog form')->form());
        self::assertResponseIsSuccessful();
        self::assertSame('GET', $client->getRequest()->getMethod());
        self::assertSame(0, $em->getRepository(Badge::class)->count());
        self::assertSame(0, $em->getRepository(BadgeAward::class)->count());
    }
}
