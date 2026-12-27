<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\PlanItem;
use App\Entity\PlanTemplate;
use App\Entity\PrescribedSet;
use App\Entity\ScheduledWorkout;
use App\Entity\User;
use App\Enum\ActivityType;
use App\Enum\ExerciseLanguage;
use App\Enum\ScheduledStatus;
use App\Enum\SetType;
use App\Enum\TargetArea;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\Profiler\Profile;

final class ApiPlanningTest extends WebTestCase
{
    use PlanningApi;

    public function testItNeedsAToken(): void
    {
        $this->client->request('GET', '/api/planning');

        self::assertResponseStatusCodeSame(401);
    }

    public function testExercisesCarryTheReadersOwnPast(): void
    {
        $user = $this->user('athlete@example.com')->setExerciseLanguage(ExerciseLanguage::EN);
        $other = $this->user('autre@example.com');
        $squat = $this->exercise('Squat')
            ->setRefKey('squat')
            ->setNameEn('Barbell squat')
            ->setTargetAreas([TargetArea::QUADRICEPS, TargetArea::GLUTES])
            ->setPrimaryAreas([TargetArea::QUADRICEPS]);
        $this->exercise('Dips');
        $this->exercise('Exercice privé', $other);

        $workout = $this->workout($user, 'Lower', [$this->line($squat)]);
        $this->log($user, $workout, $squat, '2026-11-02', 100.0);
        $this->log($user, $workout, $squat, '2026-11-09', 105.0);
        $this->log($other, $this->workout($other, 'Lower', [$this->line($squat)]), $squat, '2026-11-20', 180.0);

        $planning = $this->planning($user);

        self::assertSame('en', $planning['exerciseLanguage']);
        self::assertSame('male', $planning['bodySilhouette']);

        $exercises = array_column($planning['exercises'], null, 'name');
        self::assertArrayNotHasKey('Exercice privé', $exercises);
        self::assertSame('squat', $exercises['Squat']['key']);
        self::assertSame('Barbell squat', $exercises['Squat']['nameEn']);
        self::assertSame(['quadriceps'], $exercises['Squat']['primaryAreas']);
        self::assertSame(2, $exercises['Squat']['timesDone']);
        self::assertSame('2026-11-09', $exercises['Squat']['last']['date']);
        self::assertEquals(105, $exercises['Squat']['last']['topWeightKg']);
        self::assertSame(0, $exercises['Dips']['timesDone']);
        self::assertNull($exercises['Dips']['last']);
    }

    public function testASessionCopiedInAPlanAppearsOnce(): void
    {
        $user = $this->user('athlete@example.com');
        $run = $this->exercise('Course', activity: ActivityType::RUNNING);

        $this->workout($user, 'Sortie longue', [$this->effort($run, 60)]);
        $this->workout($user, 'Sortie longue', [$this->effort($run, 70)], planLocal: true);
        $this->workout($user, 'Micro dose', [$this->effort($run, 20)], planLocal: true);
        $latest = $this->workout($user, 'micro dose ', [$this->effort($run, 25)], planLocal: true);
        $this->workout($this->user('autre@example.com'), 'Pas à moi', [$this->effort($run, 30)]);
        $this->em->persist((new ScheduledWorkout())->setOwner($user)->setWorkout($latest)
            ->setScheduledDate(new \DateTimeImmutable('2026-11-02'))->setStatus(ScheduledStatus::DONE));
        $this->em->flush();

        $planning = $this->planning($user);

        self::assertSame(['Sortie longue'], array_column(array_column($planning['sessions'], 'session'), 'title'));
        self::assertSame(['micro dose '], array_column(array_column($planning['planSessions'], 'session'), 'title'));
        self::assertSame(0, $planning['sessions'][0]['timesDone']);
        self::assertSame(1, $planning['planSessions'][0]['timesDone']);
        self::assertSame(1500, $planning['planSessions'][0]['session']['blocks'][0]['exercises'][0]['durationSeconds']);
    }

    public function testDetailedSetsAreSentOneByOne(): void
    {
        $user = $this->user('athlete@example.com');
        $line = $this->line($this->exercise('Développé couché'));
        foreach ([[SetType::WARMUP, 12, 40.0], [SetType::NORMAL, 8, 80.0], [SetType::NORMAL, 5, 90.0]] as $i => [$type, $reps, $kg]) {
            $line->addDetailedSet((new PrescribedSet())->setPosition($i)->setSetType($type)->setReps($reps)->setWeightKg($kg));
        }
        $this->workout($user, 'Upper', [$line], rounds: 2);

        $block = $this->planning($user)['sessions'][0]['session']['blocks'][0];

        self::assertSame(2, $block['rounds']);
        self::assertSame(2, $block['exercises'][0]['sets']);
        self::assertSame(['warmup', 'normal', 'normal'], array_column($block['exercises'][0]['detailed'], 'type'));
        self::assertEquals([40, 80, 90], array_column($block['exercises'][0]['detailed'], 'weightKg'));
    }

    public function testPrivateNotesOnlyReachTheirOwner(): void
    {
        $athlete = $this->user('athlete@example.com');
        $coach = $this->user('coach@example.com');
        $this->workout($athlete, 'Upper', [$this->line($this->exercise('Dips'))])->setNotes('Bloc-notes privé');
        $this->coach($coach, $athlete);

        self::assertSame('Bloc-notes privé', $this->planning($athlete)['sessions'][0]['session']['notes']);

        $seen = $this->planning($coach, '?athlete='.$athlete->getId());
        self::assertSame($athlete->getId(), $seen['sessions'][0]['athlete']);
        self::assertStringNotContainsString('Bloc-notes', json_encode($seen, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }

    public function testACoachReadsTheirAthletesPastAndNobodyElses(): void
    {
        $athlete = $this->user('athlete@example.com');
        $coach = $this->user('coach@example.com');
        $stranger = $this->user('autre@example.com');
        $squat = $this->exercise('Squat');
        $this->log($athlete, $this->workout($athlete, 'Lower', [$this->line($squat)]), $squat, '2026-11-09', 105.0);
        $this->coach($coach, $athlete);

        self::assertNull($this->planning($coach)['exercises'][0]['last']);
        self::assertSame('2026-11-09', $this->planning($coach, '?athlete='.$athlete->getId())['exercises'][0]['last']['date']);
        $this->api($coach, 'GET', '/api/planning?athlete='.$stranger->getId(), status: 404);
    }

    public function testTheNumberOfQueriesDoesNotFollowTheAmountOfTraining(): void
    {
        $user = $this->user('athlete@example.com');
        $grow = function (int $from, int $to) use ($user): void {
            $owner = $this->em->find(User::class, $user->getId()) ?? $user;
            for ($i = $from; $i < $to; ++$i) {
                $session = $this->workout($owner, 'Séance '.$i, [$this->line($this->exercise('Exercice '.$i)), $this->line($this->exercise('Autre '.$i))]);
                $copy = $this->workout($owner, 'Copie '.$i, [$this->line($this->exercise('Encore '.$i))], planLocal: true)->setOrigin($session);
                $plan = (new PlanTemplate())->setOwner($owner)->setTitle('Plan '.$i)->setSlug('plan-'.$i)->setDurationWeeks(1)
                    ->addPlanItem((new PlanItem())->setWorkout($copy)->setWeekNumber(1)->setDayOfWeek(1));
                $this->em->persist($plan);
            }
            $this->em->flush();
        };
        $this->em->flush();

        $grow(0, 2);
        $few = $this->queries($user);
        $grow(2, 10);

        self::assertSame($few, $this->queries($user));
        self::assertLessThan(30, $few);
    }

    private function queries(User $user): int
    {
        // La première requête partage le conteneur des fixtures, et leur journal SQL.
        $secret = $this->token($user);
        $this->client->request('GET', '/api/ping', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret]);
        $this->client->enableProfiler();
        $this->client->request('GET', '/api/planning', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$secret]);

        self::assertResponseIsSuccessful();
        $profile = $this->client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);
        $this->em = $this->freshEm();

        return $collector->getQueryCount();
    }
}
