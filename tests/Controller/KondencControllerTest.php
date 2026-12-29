<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ApiToken;
use App\Entity\Badge;
use App\Entity\BadgeAward;
use App\Entity\Exercise;
use App\Entity\League;
use App\Entity\LeagueMembership;
use App\Entity\LoggedExercise;
use App\Entity\LoggedSet;
use App\Entity\PageVisit;
use App\Entity\ScheduledWorkout;
use App\Entity\TitleReign;
use App\Entity\User;
use App\Enum\ActivityType;
use App\Enum\BadgeFamily;
use App\Enum\BadgeRule;
use App\Enum\ScheduledStatus;
use App\Enum\SetType;
use App\Enum\TargetArea;
use App\Service\Kondenc\KondencBadges;
use App\Service\Kondenc\KondencEdition;
use App\Service\Kondenc\KondencFactsLoader;
use App\Service\Kondenc\KondencInvite;
use App\Service\Kondenc\KondencWindow;
use App\Service\StatsPeriod;
use App\Service\TrainingStats;
use App\Tests\PurgesDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Le KondenC (#142) de bout en bout : sa fenêtre, à qui sont les chiffres, et la
 * visite que comptent les badges.
 */
final class KondencControllerTest extends WebTestCase
{
    use PurgesDatabase;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $me;
    private Exercise $squat;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Le noyau reste le même d'une requête à l'autre : l'heure posée ici tient.
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->purgeDatabase($this->em);

        $this->me = $this->user('moi@example.com');
        $this->squat = (new Exercise())->setName('Squat')->setActivity(ActivityType::GYM)->setTargetAreas([TargetArea::QUADRICEPS]);
        $this->em->persist($this->squat);
        $this->em->flush();
    }

    public function testClosedOutsideItsWindow(): void
    {
        $this->at('2026-11-30 12:00');
        $this->client->loginUser($this->me);
        $this->client->request('GET', '/kondenc');

        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->em->getRepository(PageVisit::class)->count());
    }

    public function testAskingWithoutAnAccountLeadsToTheLogin(): void
    {
        $this->at('2026-12-20 12:00');
        $this->client->request('GET', '/kondenc');

        self::assertResponseRedirects('/login');
    }

    public function testEveryoneReadsTheirOwnYear(): void
    {
        $this->session($this->me, '2026-05-04', 100);
        $this->session($this->user('autre@example.com'), '2026-05-05', 777);
        $this->em->flush();

        $this->at('2026-12-20 12:00');
        $this->client->loginUser($this->me);
        $crawler = $this->client->request('GET', '/kondenc');

        self::assertResponseIsSuccessful();
        $tonnage = $crawler->filter('[data-kondenc-card="tonnage"]')->text();
        self::assertStringContainsString('500', $tonnage);
        self::assertStringNotContainsString('3 885', str_replace("\u{a0}", ' ', $tonnage));
    }

    /** Une année sans rien n'est pas une erreur, et une année d'une séance non plus. */
    public function testAThinYearStillOpens(): void
    {
        $this->at('2027-01-10 12:00');
        $this->client->loginUser($this->me);
        $this->client->request('GET', '/kondenc');
        self::assertResponseIsSuccessful();

        $this->session($this->me, '2026-05-04', 100);
        $this->em->flush();
        $crawler = $this->client->request('GET', '/kondenc');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-kondenc-card="recap"]'));
    }

    public function testOpeningThePageIsAVisitHoveringItsLinkIsNot(): void
    {
        $this->at('2026-12-20 12:00');
        $this->client->loginUser($this->me);

        $this->client->request('GET', '/kondenc', server: ['HTTP_X_SEC_PURPOSE' => 'prefetch']);
        self::assertSame(0, $this->em->getRepository(PageVisit::class)->count());

        $this->client->request('GET', '/kondenc');
        self::assertSame(1, $this->em->getRepository(PageVisit::class)->count(['page' => 'kondenc']));
    }

    /** Les badges sont déjà lancés dans l'environnement de test : sans gain, la vraie page tait la carte. */
    public function testTheDevPreviewCanAnnounceTheBadgesAndWritesNothing(): void
    {
        $this->session($this->me, '2026-05-04', 100);
        $this->em->flush();
        $this->at('2026-12-20 12:00');

        $this->client->request('GET', '/_dev/kondenc');
        self::assertResponseRedirects('/login');
        $this->client->loginUser($this->me);

        $preview = $this->client->request('GET', '/_dev/kondenc?card=badges&badges=soon&date=2026-12-20');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $preview->filter('[data-kondenc-card]'));
        self::assertCount(1, $preview->filter('[data-kondenc-card="badges"]'));
        self::assertSame(0, $this->em->getRepository(PageVisit::class)->count());

        $page = $this->client->request('GET', '/kondenc');
        self::assertCount(0, $page->filter('[data-kondenc-card="badges"]'));
    }

    /** L'année à l'heure de Paris, le plus haut niveau de cette année-là, et le titre tenu au 31 décembre. */
    public function testTheBadgesOfTheYear(): void
    {
        $other = $this->user('autre@example.com');
        $league = new League('Kadens Bêta', 'kadens-beta');
        $this->em->persist($league);
        foreach ([$this->me, $other, $this->user('tiers@example.com')] as $member) {
            $this->em->persist(new LeagueMembership($league, $member));
        }
        $badges = [];
        foreach (['palier' => BadgeFamily::TIER, 'veille' => BadgeFamily::FEAT, 'minuit' => BadgeFamily::FEAT, 'revoque' => BadgeFamily::FEAT, 'voisin' => BadgeFamily::FEAT, 'tenu' => BadgeFamily::TITLE, 'perdu' => BadgeFamily::TITLE] as $key => $family) {
            $this->em->persist($badges[$key] = new Badge($key, $family, BadgeRule::MEASURE, $key, ''));
        }
        $award = fn (User $user, string $key, int $level, string $utc): BadgeAward => new BadgeAward($user, $badges[$key], $level, new \DateTimeImmutable($utc.' UTC'), []);
        $reign = fn (string $key, string $since, string $until): TitleReign => (new TitleReign($league, $badges[$key], $this->me, 1.0, new \DateTimeImmutable($since), []))->setUntil(new \DateTimeImmutable($until));
        foreach ([
            $award($this->me, 'palier', 1, '2026-02-01 10:00'),
            $award($this->me, 'palier', 2, '2026-06-01 10:00'),
            $award($this->me, 'palier', 3, '2027-01-05 10:00'),
            $award($this->me, 'veille', 1, '2025-12-31 22:30'),
            $award($this->me, 'minuit', 1, '2025-12-31 23:30'),
            $award($this->me, 'revoque', 1, '2026-03-01 10:00')->setRevokedAt(new \DateTimeImmutable('2026-03-02')),
            $award($other, 'voisin', 1, '2026-03-01 10:00'),
            $reign('tenu', '2026-05-01', '2027-01-08'),
            $reign('perdu', '2026-05-01', '2026-11-01'),
        ] as $row) {
            $this->em->persist($row);
        }
        $this->em->flush();
        // La ligue compte ses membres : il faut la relire en base.
        $id = $this->me->getId();
        $this->em->clear();

        $won = [];
        $me = $this->em->find(User::class, $id);
        self::assertNotNull($me);
        foreach (static::getContainer()->get(KondencBadges::class)->during($me, 2026) as $fact) {
            $won[$fact['badge']->getBadgeKey()] = $fact['level'];
        }
        ksort($won);

        self::assertSame(['minuit' => 1, 'palier' => 2, 'tenu' => 1], $won);
    }

    /** Lue, la bannière s'efface ; les chiffres définitifs de janvier la ramènent. */
    public function testTheInviteLastsUntilThePageIsOpenedInEachPhase(): void
    {
        self::assertNull($this->invite('2026-12-20 12:00'), 'Rien à raconter sans séance faite.');

        $this->session($this->me, '2026-05-04', 100);
        $this->em->flush();
        self::assertNull($this->invite('2026-12-14 12:00'));
        self::assertSame(2026, $this->invite('2026-12-20 12:00')?->year);

        $this->em->persist(new PageVisit($this->me, KondencInvite::PAGE, new \DateTimeImmutable('2026-12-20'), new \DateTimeImmutable('2026-12-20 12:00')));
        $this->em->flush();
        self::assertNull($this->invite('2026-12-31 12:00'));
        self::assertSame(2026, $this->invite('2027-01-02 12:00')?->year);
    }

    public function testTheHomePageLeadsToItWhileItIsOpen(): void
    {
        $this->session($this->me, '2026-05-04', 100);
        $this->em->flush();
        $this->at('2026-12-20 12:00');
        $this->client->loginUser($this->me);

        $home = $this->client->request('GET', '/');
        self::assertCount(2, $home->filter('a[href="/kondenc"]'), 'La bannière et le menu.');

        $this->client->request('GET', '/kondenc');
        $home = $this->client->request('GET', '/');
        self::assertCount(1, $home->filter('a[href="/kondenc"]'), 'Lu : il reste le menu.');
    }

    public function testThePhoneGetsTheSameInvite(): void
    {
        $secret = ApiToken::generateSecret();
        $this->em->persist(new ApiToken($this->me, 'Pixel de test', $secret));
        $this->session($this->me, '2026-05-04', 100);
        $this->em->flush();
        $this->at('2026-12-20 12:00');

        self::assertSame(
            ['year' => 2026, 'ongoing' => true, 'beta' => true, 'until' => '2027-01-31', 'url' => 'http://localhost/kondenc'],
            $this->bootstrap($secret)['kondenc'],
        );

        $this->em->persist(new PageVisit($this->me, KondencInvite::PAGE, new \DateTimeImmutable('2026-12-20'), new \DateTimeImmutable('2026-12-20 12:00')));
        $this->em->flush();
        self::assertNull($this->bootstrap($secret)['kondenc']);
    }

    /** Les bornes de l'année, le record contre l'année d'avant, et l'accord avec les statistiques. */
    public function testTheYearIsReadFromTheSameSourcesAsTheStatistics(): void
    {
        $this->session($this->me, '2025-12-30', 90);
        $this->session($this->me, '2026-05-04', 100, minutes: 45);
        // Cochée d'un coup, en deux minutes : pas une durée.
        $this->session($this->me, '2026-05-11', 95, minutes: 2, skippedToo: true);
        $this->em->flush();

        $edition = (new KondencWindow(new \DateTimeImmutable('2027-01-10 12:00')))->current();
        self::assertNotNull($edition);
        $facts = static::getContainer()->get(KondencFactsLoader::class)->load($this->me, $edition);
        $stats = static::getContainer()->get(TrainingStats::class)->over($this->me, StatsPeriod::year(2026));

        self::assertCount(2, $facts->sessions);
        self::assertSame($stats['volume']['gym']['tonnageKg'], $facts->tonnageKg);
        self::assertSame($facts->tonnageKg, (float) array_sum($facts->tonnageBySession()));
        self::assertSame(['2026-05-04'], array_map(static fn (array $r): string => $r['date']->format('Y-m-d'), $facts->records), '100 kg bat les 90 de 2025, 95 ne bat rien.');
        self::assertSame([45 * 60], array_values($facts->gymSeconds));
        self::assertSame(['Squat' => 1], $facts->skipped);
        self::assertSame(['quadriceps' => 2.0], $facts->setsByArea);
        self::assertSame(0, $facts->plan['sessions'], 'Une séance sans programme n\'a rien tenu ni dépassé.');
    }

    private function invite(string $moment): ?KondencEdition
    {
        return (new KondencInvite(
            new KondencWindow(new \DateTimeImmutable($moment)),
            $this->em->getRepository(ScheduledWorkout::class),
            $this->em->getRepository(PageVisit::class),
        ))->for($this->me);
    }

    /** @return array<string, mixed> */
    private function bootstrap(string $secret): array
    {
        $this->client->request('GET', '/api/bootstrap', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret]);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function at(string $moment): void
    {
        static::getContainer()->set(KondencWindow::class, new KondencWindow(new \DateTimeImmutable($moment)));
    }

    private function user(string $email): User
    {
        $user = (new User())->setEmail($email)->setPassword('x');
        $this->em->persist($user);

        return $user;
    }

    /** Une série de 5 au squat, sans programme. */
    private function session(User $owner, string $date, float $kg, ?int $minutes = null, bool $skippedToo = false): void
    {
        $session = (new ScheduledWorkout())
            ->setOwner($owner)
            ->setTitle('Jambes')
            ->setScheduledDate(new \DateTimeImmutable($date))
            ->setStatus(ScheduledStatus::DONE);
        if (null !== $minutes) {
            $start = new \DateTimeImmutable($date.' 10:00');
            $session->setStartedAt($start)->setEndedAt($start->modify("+$minutes minutes"));
        }

        $session->addLoggedExercise((new LoggedExercise())
            ->setExercise($this->squat)->setExerciseName('Squat')->setPosition(0)
            ->addLoggedSet((new LoggedSet())->setPosition(0)->setSetType(SetType::NORMAL)->setReps(5)->setWeightKg($kg)));
        if ($skippedToo) {
            $session->addLoggedExercise((new LoggedExercise())->setExercise($this->squat)->setExerciseName('Squat')->setPosition(1)->setSkipped(true));
        }
        $this->em->persist($session);
    }
}
