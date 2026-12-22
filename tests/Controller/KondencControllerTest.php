<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Exercise;
use App\Entity\LoggedExercise;
use App\Entity\LoggedSet;
use App\Entity\PageVisit;
use App\Entity\ScheduledWorkout;
use App\Entity\User;
use App\Enum\ActivityType;
use App\Enum\ScheduledStatus;
use App\Enum\SetType;
use App\Enum\TargetArea;
use App\Service\Kondenc\KondencFactsLoader;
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
        self::assertSame(['quadriceps' => 2], $facts->setsByArea);
        self::assertSame(0, $facts->plan['sessions'], 'Une séance sans programme n\'a rien tenu ni dépassé.');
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
