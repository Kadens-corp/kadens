<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ApiToken;
use App\Entity\Block;
use App\Entity\Coaching;
use App\Entity\Exercise;
use App\Entity\LoggedExercise;
use App\Entity\LoggedSet;
use App\Entity\PrescribedExercise;
use App\Entity\ScheduledWorkout;
use App\Entity\User;
use App\Entity\Workout;
use App\Enum\ActivityType;
use App\Enum\BlockRole;
use App\Enum\CoachingStatus;
use App\Enum\PrescriptionType;
use App\Enum\ScheduledStatus;
use App\Enum\SetType;
use App\Tests\PurgesDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** De quoi appeler les routes de Kadens Plan sur une base vide. */
trait PlanningApi
{
    use PurgesDatabase;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = $this->freshEm();
        $this->purgeDatabase($this->em);
    }

    protected function tearDown(): void
    {
        $this->em = $this->freshEm();
        $this->purgeDatabase($this->em);

        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function planning(User $user, string $query = ''): array
    {
        return $this->api($user, 'GET', '/api/planning'.$query);
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function api(User $user, string $method, string $uri, ?array $body = null, int $status = 200): array
    {
        $this->client->request($method, $uri, server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token($user),
            'CONTENT_TYPE' => 'application/json',
        ], content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
        $raw = (string) $this->client->getResponse()->getContent();
        self::assertResponseStatusCodeSame($status, $raw);

        return '' === $raw ? [] : (array) json_decode($raw, true);
    }

    private function token(User $user): string
    {
        // Le noyau redémarre entre deux requêtes : l'utilisateur peut venir d'avant.
        $this->em = $this->freshEm();
        $secret = ApiToken::generateSecret();
        $owner = $this->em->contains($user) ? $user : $this->em->find(User::class, $user->getId());
        $this->em->persist(new ApiToken($owner ?? $user, 'Téléphone de test', $secret));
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

    /** Une écriture refusée ferme le gestionnaire de la requête : on en rouvre un. */
    private function freshEm(): EntityManagerInterface
    {
        $doctrine = static::getContainer()->get('doctrine');
        $em = $doctrine->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        if (!$em->isOpen()) {
            $em = $doctrine->resetManager();
            self::assertInstanceOf(EntityManagerInterface::class, $em);
        }

        return $em;
    }

    private function coach(User $coach, User $athlete): void
    {
        $this->em->persist((new Coaching())->setCoach($coach)->setAthlete($athlete)->setRequestedBy($coach)->setStatus(CoachingStatus::ACCEPTED));
        $this->em->flush();
    }
}
