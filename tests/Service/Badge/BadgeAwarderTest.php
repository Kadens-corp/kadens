<?php

declare(strict_types=1);

namespace App\Tests\Service\Badge;

use App\Entity\Badge;
use App\Entity\BadgeAward;
use App\Entity\Exercise;
use App\Entity\LoggedExercise;
use App\Entity\LoggedSet;
use App\Entity\PageVisit;
use App\Entity\ScheduledWorkout;
use App\Entity\User;
use App\Enum\ActivityType;
use App\Enum\BadgeFamily;
use App\Enum\BadgeRule;
use App\Enum\BlockRole;
use App\Enum\ScheduledStatus;
use App\Service\Badge\BadgeAwarder;
use App\Service\Badge\BadgeClock;
use App\Service\Badge\BadgeTriggers;
use App\Service\Badge\PageVisits;
use App\Tests\PurgesDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Le chemin complet d'un badge (#145) : réalisé en base, faits chargés, règles,
 * table mise d'accord. Ce qu'un test de règle ne voit pas est ici : la séance
 * qualifiante, l'heure de Paris, l'absence de rétroactivité (lancement au
 * 01/01/2026 dans `.env.test`), la partie de séance, et la révocation quand la
 * preuve disparaît.
 */
final class BadgeAwarderTest extends KernelTestCase
{
    use PurgesDatabase;

    private EntityManagerInterface $em;
    private BadgeAwarder $awarder;
    private User $user;
    private Exercise $squat;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->awarder = static::getContainer()->get(BadgeAwarder::class);
        $this->purgeDatabase($this->em);

        $this->user = (new User())->setEmail('badges@example.com')->setPassword('x');
        $this->squat = (new Exercise())->setName('Squat')->setRefKey('barbell-squat')->setActivity(ActivityType::GYM);
        $this->em->persist($this->user);
        $this->em->persist($this->squat);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->purgeDatabase($this->em);

        parent::tearDown();
    }

    public function testOpeningAPageOnItsDayWinsItsBadgeOnce(): void
    {
        $this->badge('ouverture', BadgeRule::VISIT, ['page' => 'journal', 'date' => (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris')))->format('m-d')]);
        // Construit à la main : tant qu'aucune page ne l'appelle, le conteneur le retire.
        $container = static::getContainer();
        $visits = new PageVisits($this->em->getConnection(), $container->get(BadgeClock::class), $container->get(BadgeTriggers::class));

        $visits->record($this->user, 'journal');
        $visits->record($this->user, 'journal');

        self::assertCount(1, $this->awarder->sync($this->user));
        self::assertSame(1, $this->em->getRepository(PageVisit::class)->count(['user' => $this->user]), 'Une ligne par jour.');
    }

    public function testAQualifyingSessionWinsTheBadgeOnceAndOnlyOnce(): void
    {
        $this->badge('assidu', BadgeRule::MEASURE, ['measure' => 'sessions'], [1, 2]);
        $this->session('2026-05-04 17:00:00', sets: 5);

        $first = $this->awarder->sync($this->user);
        $again = $this->awarder->sync($this->user);

        self::assertCount(1, $first);
        self::assertSame(1, $first[0]->getLevel());
        self::assertSame([], $again, 'Recalculer ne fait rien gagner deux fois.');
    }

    public function testASessionThatDoesNotQualifyCountsForNothing(): void
    {
        $this->badge('assidu', BadgeRule::MEASURE, ['measure' => 'sessions'], [1]);
        $this->session('2026-05-04 17:00:00', sets: 4);

        self::assertSame([], $this->awarder->sync($this->user), 'Quatre séries, sans suivi en direct : pas qualifiante.');

        $this->session('2026-05-05 17:00:00', sets: 0, liveMinutes: 25);

        self::assertCount(1, $this->awarder->sync($this->user), 'Vingt-cinq minutes suivies en direct : qualifiante.');
    }

    public function testNothingDoneBeforeTheLaunchCounts(): void
    {
        $this->badge('assidu', BadgeRule::MEASURE, ['measure' => 'sessions'], [1]);
        $this->session('2025-12-15 17:00:00', sets: 10);

        self::assertSame([], $this->awarder->sync($this->user));
    }

    public function testOnlyTheTrainingPartOfTheSessionCounts(): void
    {
        $this->badge('costaud', BadgeRule::MEASURE, ['measure' => 'tonnage'], [1000]);
        $this->session('2026-05-04 17:00:00', sets: 10, kg: 100, role: BlockRole::WARMUP);

        self::assertSame([], $this->awarder->sync($this->user), 'Mille kilos d\'échauffement ne font pas un badge.');
    }

    public function testADateBadgeIsJudgedAtParisTime(): void
    {
        $this->badge('poisson', BadgeRule::MOMENT, ['date' => '04-01']);
        // 31 mars, 22 h 30 UTC = 1er avril, 0 h 30 à Paris (heure d'été).
        $this->session('2026-03-31 22:30:00', sets: 5, scheduled: '2026-03-31');

        $won = $this->awarder->sync($this->user);

        self::assertCount(1, $won);
        self::assertSame('2026-04-01', $won[0]->getAwardedAt()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
    }

    public function testABadgeIsRevokedWhenItsProofDisappearsAndComesBackWithIt(): void
    {
        $this->badge('assidu', BadgeRule::MEASURE, ['measure' => 'sessions'], [1, 2]);
        $this->session('2026-05-04 17:00:00', sets: 5);
        $second = $this->session('2026-05-06 17:00:00', sets: 5);
        self::assertCount(2, $this->awarder->sync($this->user));

        $this->em->remove($second);
        $this->em->flush();
        $this->awarder->sync($this->user);

        $awards = $this->awards();
        self::assertCount(2, $awards, 'Une attribution ne se supprime jamais.');
        self::assertFalse($awards[1]->isRevoked(), 'Le niveau 1 tient encore.');
        self::assertTrue($awards[2]->isRevoked(), 'Le niveau 2 tombe avec sa séance.');

        $this->session('2026-05-08 17:00:00', sets: 5);
        self::assertSame([], $this->awarder->sync($this->user), 'Regagner un niveau révoqué ne refait pas la fête.');
        self::assertFalse($this->awards()[2]->isRevoked());
    }

    /**
     * @param array<string, mixed> $params
     * @param list<float>|null     $tiers
     */
    private function badge(string $key, BadgeRule $rule, array $params, ?array $tiers = null): Badge
    {
        $family = null !== $tiers && $rule === BadgeRule::MEASURE ? BadgeFamily::TIER : BadgeFamily::EVENT;
        $badge = (new Badge($key, $family, $rule, $key, $key))->setParams($params)->setTiers($tiers);
        $this->em->persist($badge);
        $this->em->flush();

        return $badge;
    }

    private function session(string $startUtc, int $sets, float $kg = 0, ?int $liveMinutes = null, ?string $scheduled = null, ?BlockRole $role = null): ScheduledWorkout
    {
        $start = new \DateTimeImmutable($startUtc, new \DateTimeZone('UTC'));
        $session = (new ScheduledWorkout())
            ->setOwner($this->user)
            ->setTitle('Séance')
            ->setScheduledDate(new \DateTimeImmutable($scheduled ?? $start->format('Y-m-d')))
            ->setStatus(ScheduledStatus::DONE);

        if (null !== $liveMinutes) {
            $session->setStartedAt($start)->setEndedAt($start->modify(sprintf('+%d minutes', $liveMinutes)));
        }

        $logged = (new LoggedExercise())->setExercise($this->squat)->setExerciseName('Squat')->setPosition(0)->setBlockRole($role);
        for ($i = 0; $i < $sets; ++$i) {
            $logged->addLoggedSet((new LoggedSet())->setPosition($i)->setReps(10)->setWeightKg($kg > 0 ? $kg : null)->setCompletedAt($start->modify(sprintf('+%d minutes', $i * 3))));
        }
        $session->addLoggedExercise($logged);

        $this->em->persist($session);
        $this->em->flush();

        return $session;
    }

    /** @return array<int, BadgeAward> par niveau */
    private function awards(): array
    {
        $awards = [];
        foreach ($this->em->getRepository(BadgeAward::class)->findAll() as $award) {
            $this->em->refresh($award);
            $awards[$award->getLevel()] = $award;
        }

        return $awards;
    }
}
