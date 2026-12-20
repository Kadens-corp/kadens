<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Badge;
use App\Entity\BadgeAward;
use App\Entity\League;
use App\Entity\LeagueMembership;
use App\Entity\TitleReign;
use App\Entity\User;
use App\Enum\BadgeFamily;
use App\Enum\BadgeRule;
use App\Tests\PurgesDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Les badges sur le web (#145) : l'onglet du profil, le secret qui ne quitte
 * pas le serveur, et l'écran de déblocage qui ne revient pas une fois montré.
 */
final class ProfileBadgesTest extends WebTestCase
{
    use PurgesDatabase;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $user;
    private Badge $assidu;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->purgeDatabase($this->em);

        $this->user = (new User())->setEmail('vitrine@example.com')->setPassword('x')->setUsername('vitrine');
        $this->assidu = (new Badge('assidu', BadgeFamily::TIER, BadgeRule::MEASURE, 'Assidu', 'Séances'))
            ->setParams(['measure' => 'sessions'])->setTiers([25, 50, 100, 250])->setUnit('séances');
        $this->em->persist($this->user);
        $this->em->persist($this->assidu);
        $this->em->persist((new Badge('cache', BadgeFamily::EVENT, BadgeRule::MOMENT, 'Nom très secret', 'Chut'))
            ->setParams(['date' => '02-29'])->setSecret(true));
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->purgeDatabase(static::getContainer()->get('doctrine.orm.entity_manager'));

        parent::tearDown();
    }

    public function testTheBadgesTabShowsWhatWasWonAndOnlyASealForASecret(): void
    {
        $this->award($this->assidu, 1, celebrated: true);
        $this->client->loginUser($this->user);

        $this->client->request('GET', '/profile?tab=badges');

        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Assidu', $html);
        self::assertStringNotContainsString('Nom très secret', $html, 'Un secret ne quitte pas le serveur avant déblocage.');
        self::assertSelectorExists('.kd-badges__secret');
    }

    public function testPublicBadgesNotWonYetShowWithTheirProgressButNeverASecret(): void
    {
        $this->em->persist((new Badge('rentree', BadgeFamily::EVENT, BadgeRule::MOMENT, 'Rentrée', 'Séance le 1er septembre'))->setParams(['date' => '09-01']));
        $this->em->flush();
        $this->client->loginUser($this->user);

        $crawler = $this->client->request('GET', '/profile?tab=badges');

        self::assertResponseIsSuccessful();
        $locked = $crawler->filter('.kd-badges__item.is-locked');
        self::assertCount(2, $locked, 'Assidu et Rentrée, pas encore gagnés ; le secret reste un cachet.');
        self::assertStringNotContainsString('Nom très secret', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Séance le 1er septembre', $crawler->filter('template#badge-detail-rentree')->html(), 'Sa fiche dit ce qu\'il faut faire.');
    }

    public function testTheDetailOfAWonTierDatesEachLevel(): void
    {
        $this->award($this->assidu, 1, celebrated: true);
        $this->award($this->assidu, 2, celebrated: true);
        $this->client->loginUser($this->user);

        $crawler = $this->client->request('GET', '/profile?tab=badges');

        $detail = $crawler->filter('template#badge-detail-assidu')->html();
        self::assertSame(2, substr_count($detail, 'class="is-won"'), 'Deux niveaux gagnés, chacun daté.');
        self::assertSame(4, substr_count($detail, '<li'), 'Les quatre niveaux du palier sont listés.');
    }

    public function testATitleToBeatNamesItsHolderInTheLeague(): void
    {
        $title = (new Badge('squatteur', BadgeFamily::TITLE, BadgeRule::TITLE, 'Squatteur', 'Le squat le plus lourd'))
            ->setParams(['metric' => 'set_load', 'refKeys' => ['barbell-squat']])->setUnit('kg');
        $league = new League('Kadens Bêta', 'kadens-beta');
        $lea = (new User())->setEmail('lea@example.com')->setPassword('x')->setUsername('lea');
        $tom = (new User())->setEmail('tom@example.com')->setPassword('x');
        foreach ([$title, $league, $lea, $tom] as $entity) {
            $this->em->persist($entity);
        }
        foreach ([$this->user, $lea, $tom] as $member) {
            $this->em->persist(new LeagueMembership($league, $member));
        }
        $this->em->persist((new TitleReign($league, $title, $lea, 140.0, new \DateTimeImmutable('2026-05-04'), []))->setCelebratedAt(new \DateTimeImmutable()));
        $this->em->flush();

        $this->client->loginUser($this->user);
        $this->client->request('GET', '/profile?tab=badges');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.kd-badges__title-row.is-locked', 'lea');
    }

    public function testTheUnlockScreenShowsOnceThenNeverAgain(): void
    {
        $award = $this->award($this->assidu, 1, celebrated: false);
        $this->client->loginUser($this->user);

        $crawler = $this->client->request('GET', '/profile');
        self::assertSelectorExists('dialog.kd-unlock');

        $this->client->submit($crawler->filter('dialog.kd-unlock form')->form());
        self::assertResponseRedirects('/profile');

        self::assertNotNull($this->reload($award)->getCelebratedAt());

        $this->client->request('GET', '/profile');
        self::assertSelectorNotExists('dialog.kd-unlock');
    }

    public function testNobodyCanMarkSomeoneElsesBadgeAsShown(): void
    {
        $other = (new User())->setEmail('autre@example.com')->setPassword('x');
        $this->em->persist($other);
        $this->em->flush();
        $theirs = new BadgeAward($other, $this->assidu, 1, new \DateTimeImmutable('2026-05-04'), []);
        $this->em->persist($theirs);
        $mine = $this->award($this->assidu, 1, celebrated: false);
        $this->client->loginUser($this->user);

        $crawler = $this->client->request('GET', '/profile');
        $form = $crawler->filter('dialog.kd-unlock form')->form();
        $values = $form->getPhpValues();
        $values['awards'] = [(string) $theirs->getId(), (string) $mine->getId()];
        $this->client->request('POST', $form->getUri(), $values);

        self::assertNull($this->reload($theirs)->getCelebratedAt());
        self::assertNotNull($this->reload($mine)->getCelebratedAt());
    }

    /** La requête a redémarré le noyau : on relit dans le gestionnaire du nouveau. */
    private function reload(BadgeAward $award): BadgeAward
    {
        $fresh = static::getContainer()->get('doctrine.orm.entity_manager')->find(BadgeAward::class, $award->getId());
        self::assertInstanceOf(BadgeAward::class, $fresh);

        return $fresh;
    }

    private function award(Badge $badge, int $level, bool $celebrated): BadgeAward
    {
        $award = new BadgeAward($this->user, $badge, $level, new \DateTimeImmutable('2026-05-04 18:00'), []);
        if ($celebrated) {
            $award->setCelebratedAt(new \DateTimeImmutable());
        }
        $this->em->persist($award);
        $this->em->flush();

        return $award;
    }
}
