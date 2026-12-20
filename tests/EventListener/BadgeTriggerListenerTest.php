<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\Entity\Badge;
use App\Entity\BadgeAward;
use App\Entity\ScheduledWorkout;
use App\Entity\User;
use App\Enum\BadgeFamily;
use App\Enum\BadgeRule;
use App\Enum\ScheduledStatus;
use App\EventListener\BadgeTriggerListener;
use App\Tests\PurgesDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Quel que soit le chemin de l'écriture, une séance faite ou défaite passe par
 * le recalcul des badges (#145) : ici une écriture sans contrôleur, comme le
 * ferait une commande, rattrapée à la fin.
 */
final class BadgeTriggerListenerTest extends KernelTestCase
{
    use PurgesDatabase;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->purgeDatabase($this->em);
    }

    protected function tearDown(): void
    {
        $this->purgeDatabase($this->em);

        parent::tearDown();
    }

    public function testAnyFlushedSessionIsRecomputedAtTheEnd(): void
    {
        $user = (new User())->setEmail('trigger@example.com')->setPassword('x');
        $this->em->persist($user);
        $this->em->persist((new Badge('assidu', BadgeFamily::TIER, BadgeRule::MEASURE, 'Assidu', 'Séances'))->setParams(['measure' => 'sessions'])->setTiers([1, 2]));
        $this->em->flush();

        $start = new \DateTimeImmutable('2026-05-04 16:00:00', new \DateTimeZone('UTC'));
        $session = (new ScheduledWorkout())->setOwner($user)->setTitle('Libre')->setScheduledDate(new \DateTimeImmutable('2026-05-04'))
            ->setStatus(ScheduledStatus::DONE)->setStartedAt($start)->setEndedAt($start->modify('+40 minutes'));
        $this->em->persist($session);
        $this->em->flush();

        static::getContainer()->get(BadgeTriggerListener::class)->onConsoleTerminate();

        $award = $this->em->getRepository(BadgeAward::class)->findOneBy(['user' => $user]);
        self::assertNotNull($award);

        $this->em->remove($session);
        $this->em->flush();
        static::getContainer()->get(BadgeTriggerListener::class)->onConsoleTerminate();

        $this->em->refresh($award);
        self::assertTrue($award->isRevoked(), 'Séance supprimée, badge révoqué.');
    }
}
