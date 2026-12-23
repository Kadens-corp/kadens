<?php

declare(strict_types=1);

namespace App\Tests\Service\Badge;

use App\Entity\Badge;
use App\Entity\Exercise;
use App\Entity\League;
use App\Entity\LeagueMembership;
use App\Entity\LoggedExercise;
use App\Entity\LoggedSet;
use App\Entity\ScheduledWorkout;
use App\Entity\TitleReign;
use App\Entity\User;
use App\Enum\ActivityType;
use App\Enum\BadgeFamily;
use App\Enum\BadgeRule;
use App\Enum\ScheduledStatus;
use App\Service\Badge\BadgeRefresh;
use App\Tests\PurgesDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Les titres d'une ligue (#145) : un seul détenteur, la trace des anciens, et
 * le titre qui change de main quand un record disparaît ou qu'on quitte.
 */
final class TitleKeeperTest extends KernelTestCase
{
    use PurgesDatabase;

    private EntityManagerInterface $em;
    private BadgeRefresh $refresh;
    private League $league;
    private Exercise $squat;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->refresh = static::getContainer()->get(BadgeRefresh::class);
        $this->purgeDatabase($this->em);

        $this->squat = (new Exercise())->setName('Squat')->setRefKey('barbell-squat')->setActivity(ActivityType::GYM);
        $this->league = new League('Kadens Bêta', 'kadens-beta');
        $title = (new Badge('squatteur', BadgeFamily::TITLE, BadgeRule::TITLE, 'Squatteur', 'Le squat le plus lourd'))
            ->setParams(['metric' => 'set_load', 'refKeys' => ['barbell-squat']]);
        $this->em->persist($this->squat);
        $this->em->persist($this->league);
        $this->em->persist($title);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->purgeDatabase($this->em);

        parent::tearDown();
    }

    public function testTheHeaviestMemberHoldsTheTitleAndAFormerHolderKeepsATrace(): void
    {
        $lea = $this->member('lea@example.com');
        $tom = $this->member('tom@example.com');
        $this->member('sam@example.com');

        $this->squatSession($lea, '2026-05-04 17:00:00', 140);
        $this->squatSession($tom, '2026-05-05 17:00:00', 120);
        $this->refresh->refresh([$lea]);

        self::assertSame('lea@example.com', $this->current()?->getHolder()->getEmail());

        $this->squatSession($tom, '2026-06-10 17:00:00', 150);
        $this->refresh->refresh([$tom]);

        $current = $this->current();
        self::assertNotNull($current);
        self::assertSame('tom@example.com', $current->getHolder()->getEmail());
        self::assertSame(150.0, $current->getValue());

        $former = $this->em->getRepository(TitleReign::class)->findOneBy(['holder' => $lea]);
        self::assertNotNull($former?->getUntil(), 'L\'ancienne détentrice garde la trace de son règne.');
        self::assertSame('2026-06-10', $former->getUntil()->format('Y-m-d'), 'Il s\'arrête au record qui l\'a battu.');
    }

    public function testOnlyAReignEndedByABetterRecordCountsAsBeaten(): void
    {
        $lea = $this->member('lea@example.com');
        $tom = $this->member('tom@example.com');
        $this->member('sam@example.com');
        $reigns = $this->em->getRepository(TitleReign::class);

        $this->squatSession($lea, '2026-05-04 17:00:00', 140);
        $this->refresh->refresh([$lea]);
        $first = $this->current();
        self::assertNotNull($first);
        self::assertNull($reigns->beatenBy($first), 'Le titre était vacant.');

        $record = $this->squatSession($tom, '2026-06-10 17:00:00', 150);
        $this->refresh->refresh([$tom]);
        $second = $this->current();
        self::assertNotNull($second);
        self::assertSame(140.0, $reigns->beatenBy($second)?->getValue());

        $this->em->remove($record);
        $this->em->flush();
        $this->refresh->refresh([$tom]);
        $third = $this->current();
        self::assertNotNull($third);
        self::assertNull($reigns->beatenBy($third), 'Repris après une suppression : personne n\'a été battu.');
    }

    public function testTheTitleGoesBackWhenTheRecordDisappears(): void
    {
        $lea = $this->member('lea@example.com');
        $tom = $this->member('tom@example.com');
        $this->member('sam@example.com');

        $this->squatSession($lea, '2026-05-04 17:00:00', 140);
        $record = $this->squatSession($tom, '2026-06-10 17:00:00', 150);
        $this->refresh->refresh([$tom]);
        self::assertSame('tom@example.com', $this->current()?->getHolder()->getEmail());

        $this->em->remove($record);
        $this->em->flush();
        $this->refresh->refresh([$tom]);

        self::assertSame('lea@example.com', $this->current()?->getHolder()->getEmail());
    }

    public function testNoTitleBelowThreeMembers(): void
    {
        $lea = $this->member('lea@example.com');
        $this->member('tom@example.com');
        $this->squatSession($lea, '2026-05-04 17:00:00', 140);

        $this->refresh->refresh([$lea]);

        self::assertNull($this->current());
    }

    public function testLeavingTheLeagueLosesTheTitle(): void
    {
        $lea = $this->member('lea@example.com');
        $tom = $this->member('tom@example.com');
        $this->member('sam@example.com');
        $this->member('max@example.com');
        $this->squatSession($lea, '2026-05-04 17:00:00', 140);
        $this->squatSession($tom, '2026-05-05 17:00:00', 120);
        $this->refresh->refresh([$lea]);

        $membership = $this->em->getRepository(LeagueMembership::class)->findOneBy(['user' => $lea]);
        $membership?->setLeftAt(new \DateTimeImmutable());
        $this->em->flush();
        $this->refresh->refresh([$tom]);

        self::assertSame('tom@example.com', $this->current()?->getHolder()->getEmail());
    }

    private function member(string $email): User
    {
        $user = (new User())->setEmail($email)->setPassword('x');
        $this->em->persist($user);
        $this->em->persist(new LeagueMembership($this->league, $user));
        $this->em->flush();

        return $user;
    }

    private function squatSession(User $user, string $startUtc, float $kg): ScheduledWorkout
    {
        $start = new \DateTimeImmutable($startUtc, new \DateTimeZone('UTC'));
        $session = (new ScheduledWorkout())
            ->setOwner($user)
            ->setTitle('Jambes')
            ->setScheduledDate(new \DateTimeImmutable($start->format('Y-m-d')))
            ->setStatus(ScheduledStatus::DONE);
        $logged = (new LoggedExercise())->setExercise($this->squat)->setExerciseName('Squat')->setPosition(0);
        for ($i = 0; $i < 5; ++$i) {
            $logged->addLoggedSet((new LoggedSet())->setPosition($i)->setReps(1)->setWeightKg($kg)->setCompletedAt($start->modify(sprintf('+%d minutes', $i * 4))));
        }
        $session->addLoggedExercise($logged);
        $this->em->persist($session);
        $this->em->flush();

        return $session;
    }

    /** @phpstan-impure relit la base */
    private function current(): ?TitleReign
    {
        return $this->em->getRepository(TitleReign::class)->findOneBy(['league' => $this->league, 'until' => null]);
    }
}
