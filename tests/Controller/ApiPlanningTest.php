<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ApiToken;
use App\Entity\Block;
use App\Entity\Exercise;
use App\Entity\LoggedExercise;
use App\Entity\LoggedSet;
use App\Entity\PrescribedExercise;
use App\Entity\PrescribedSet;
use App\Entity\ScheduledWorkout;
use App\Entity\User;
use App\Entity\Workout;
use App\Enum\ActivityType;
use App\Enum\BlockRole;
use App\Enum\ExerciseLanguage;
use App\Enum\PrescriptionType;
use App\Enum\ScheduledStatus;
use App\Enum\SetType;
use App\Enum\TargetArea;
use App\Tests\PurgesDatabase;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\Profiler\Profile;

final class ApiPlanningTest extends WebTestCase
{
    use PurgesDatabase;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->purgeDatabase($this->em);
    }

    protected function tearDown(): void
    {
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->purgeDatabase($this->em);

        parent::tearDown();
    }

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

        $workouts = $this->planning($user)['workouts'];

        self::assertSame(['micro dose ', 'Sortie longue'], array_column($workouts, 'title'));
        self::assertSame([1, 0], array_column($workouts, 'timesDone'));
        self::assertSame([false, true], array_column($workouts, 'inLibrary'));
        self::assertSame(1500, $workouts[0]['blocks'][0]['steps'][0]['durationSeconds']);
    }

    public function testDetailedSetsComeBackAsOneLineAndNotesStayPrivate(): void
    {
        $user = $this->user('athlete@example.com');
        $line = $this->line($this->exercise('Développé couché'));
        foreach ([[SetType::WARMUP, 12, 40.0], [SetType::NORMAL, 8, 80.0], [SetType::NORMAL, 5, 90.0]] as $i => [$type, $reps, $kg]) {
            $line->addDetailedSet((new PrescribedSet())->setPosition($i)->setSetType($type)->setReps($reps)->setWeightKg($kg));
        }
        $this->workout($user, 'Upper', [$line], rounds: 2)->setNotes('Bloc-notes privé');
        $this->em->flush();

        $workouts = $this->planning($user)['workouts'];

        self::assertStringNotContainsString('Bloc-notes', (string) $this->client->getResponse()->getContent());
        self::assertSame(2, $workouts[0]['blocks'][0]['rounds']);
        $step = $workouts[0]['blocks'][0]['steps'][0];
        self::assertSame(2, $step['sets']);
        self::assertSame(5, $step['reps']);
        self::assertEquals(90, $step['weightKg']);
    }

    public function testTheNumberOfQueriesDoesNotFollowTheNumberOfSessions(): void
    {
        $user = $this->user('athlete@example.com');
        for ($i = 0; $i < 12; ++$i) {
            $this->workout($user, 'Séance '.$i, [$this->line($this->exercise('Exercice '.$i)), $this->line($this->exercise('Autre '.$i))], planLocal: 0 === $i % 2);
        }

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
        self::assertLessThan(18, $collector->getQueryCount());
    }

    /**
     * @return array<string, mixed>
     */
    private function planning(User $user): array
    {
        $this->client->request('GET', '/api/planning', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token($user)]);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function token(User $user): string
    {
        $secret = ApiToken::generateSecret();
        $this->em->persist(new ApiToken($user, 'Téléphone de test', $secret));
        $this->em->flush();

        return $secret;
    }

    private function user(string $email): User
    {
        $user = (new User())->setEmail($email)->setPassword('x');
        $this->em->persist($user);

        return $user;
    }

    private function exercise(string $name, ?User $owner = null, ActivityType $activity = ActivityType::GYM): Exercise
    {
        $exercise = (new Exercise())->setName($name)->setOwner($owner)->setActivity($activity);
        $this->em->persist($exercise);

        return $exercise;
    }

    private function line(Exercise $exercise): PrescribedExercise
    {
        return (new PrescribedExercise())->setExercise($exercise)
            ->setPrescriptionType(PrescriptionType::SETS_REPS)->setSets(3)->setReps(8)->setWeightKg(80.0);
    }

    private function effort(Exercise $exercise, int $minutes): PrescribedExercise
    {
        return (new PrescribedExercise())->setExercise($exercise)
            ->setPrescriptionType(PrescriptionType::DURATION)->setDurationSeconds($minutes * 60);
    }

    /**
     * @param list<PrescribedExercise> $lines
     */
    private function workout(User $owner, string $title, array $lines, bool $planLocal = false, int $rounds = 1): Workout
    {
        $block = (new Block())->setRole(BlockRole::MAIN)->setRounds($rounds)->setPosition(0);
        foreach ($lines as $position => $line) {
            $block->addPrescribedExercise($line->setPosition($position));
        }
        $workout = (new Workout())->setOwner($owner)->setTitle($title)->setPlanLocal($planLocal)
            ->setSlug('seance-'.bin2hex(random_bytes(6)))->addBlock($block);
        $this->em->persist($workout);
        $this->em->flush();

        return $workout;
    }

    private function log(User $owner, Workout $workout, Exercise $exercise, string $date, float $kg): void
    {
        $logged = (new LoggedExercise())->setExercise($exercise)->setExerciseName((string) $exercise->getName())->setPosition(0)
            ->addLoggedSet((new LoggedSet())->setPosition(0)->setSetType(SetType::NORMAL)->setReps(5)->setWeightKg($kg));
        $this->em->persist((new ScheduledWorkout())->setOwner($owner)->setWorkout($workout)
            ->setScheduledDate(new \DateTimeImmutable($date))->setStatus(ScheduledStatus::DONE)->addLoggedExercise($logged));
        $this->em->flush();
    }
}
