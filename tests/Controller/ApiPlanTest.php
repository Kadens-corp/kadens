<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Block;
use App\Entity\Exercise;
use App\Entity\Goal;
use App\Entity\LoggedExercise;
use App\Entity\LoggedSet;
use App\Entity\PlanItem;
use App\Entity\PlanTemplate;
use App\Entity\PrescribedExercise;
use App\Entity\ScheduledWorkout;
use App\Entity\User;
use App\Entity\Workout;
use App\Enum\ScheduledStatus;
use App\Enum\SetType;
use App\Tests\BuildsJpeg;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/** Écrire un plan, une séance ou un exercice depuis Kadens Plan. */
final class ApiPlanTest extends WebTestCase
{
    use BuildsJpeg;
    use PlanningApi;

    private const string PLAN = '01980000-0000-7000-8000-000000000001';
    private const string PUSH = '01980000-0000-7000-8000-000000000011';
    private const string COPY = '01980000-0000-7000-8000-000000000012';

    public function testAPlanComesBackAsItWasSent(): void
    {
        $user = $this->user('athlete@example.com');
        $bench = $this->exercise('Développé couché')->setRefKey('bench');
        $row = $this->exercise('Rowing');
        $this->em->flush();

        $push = self::session(self::PUSH, 'Push', [
            ['exercise' => 'bench', 'sets' => 4, 'reps' => 6, 'weightKg' => 82.5, 'rpe' => 8, 'restSeconds' => 180],
            ['exercise' => $row->getKey(), 'sets' => 3, 'reps' => 10, 'linked' => true, 'detailed' => [
                ['type' => 'warmup', 'reps' => 10, 'weightKg' => 40], ['reps' => 8, 'weightKg' => 60], ['reps' => 8, 'weightKg' => 65],
            ]],
        ]);
        $sent = $this->put($user, ['name' => 'Force', 'notes' => 'Doucement', 'weeks' => [self::week([0 => [$push]]), []]]);

        self::assertSame('Force', $sent['name']);
        self::assertSame('Doucement', $sent['notes']);
        self::assertCount(2, $sent['weeks']);
        $steps = $sent['weeks'][0]['days'][0][0]['blocks'][0]['exercises'];
        self::assertSame(['bench', $row->getKey()], array_column($steps, 'exercise'));
        self::assertSame([false, true], array_column($steps, 'linked'));
        self::assertSame(82.5, $steps[0]['weightKg']);
        self::assertSame(2, $steps[1]['sets']);
        self::assertCount(3, $steps[1]['detailed']);

        // La séance composée dans le plan entre dans la bibliothèque, comme sur le site.
        $library = $this->planning($user)['sessions'];
        self::assertSame([self::PUSH], array_column(array_column($library, 'session'), 'id'));
    }

    public function testAnEditReplayedAfterALostAnswerIsNotAConflict(): void
    {
        $user = $this->user('athlete@example.com');
        $this->em->flush();
        $first = $this->put($user, ['name' => 'Force', 'weeks' => [[]]]);

        $second = $this->put($user, ['name' => 'Force 2', 'weeks' => [[]]], $first['server']['revision']);
        $replayed = $this->put($user, ['name' => 'Force 2', 'weeks' => [[]]], $first['server']['revision']);
        self::assertSame($second['server']['revision'], $replayed['server']['revision']);

        $this->put($user, ['name' => 'Vieille version', 'weeks' => [[]]], $first['server']['revision'], 409);
        self::assertSame('Force 2', $this->api($user, 'GET', '/api/plans/'.self::PLAN)['name']);
    }

    public function testEditingKeepsTheLinesAlreadyTrained(): void
    {
        $user = $this->user('athlete@example.com');
        $bench = $this->exercise('Développé couché')->setRefKey('bench');
        $this->exercise('Dips')->setRefKey('dips');
        $this->em->flush();
        $sent = $this->put($user, ['name' => 'Force', 'weeks' => [self::week([0 => [self::session(self::PUSH, 'Push', [['exercise' => 'bench', 'sets' => 3]])]])]]);
        $block = $this->freshEm()->getRepository(PlanItem::class)->findOneBy(['uuid' => Uuid::fromString(self::PUSH)])?->getWorkout()?->getBlocks()->first();
        self::assertInstanceOf(Block::class, $block);
        $id = ($block->getPrescribedExercises()->first() ?: self::fail('Ligne introuvable.'))->getId();

        // On ajoute un exercice devant.
        $this->put($user, ['name' => 'Force', 'weeks' => [self::week([0 => [self::session(self::PUSH, 'Push', [['exercise' => 'dips', 'sets' => 2], ['exercise' => 'bench', 'sets' => 5]])]])]], $sent['server']['revision']);

        $kept = $this->freshEm()->find(PrescribedExercise::class, $id);
        self::assertInstanceOf(PrescribedExercise::class, $kept);
        self::assertSame($bench->getId(), $kept->getExercise()?->getId());
        self::assertSame(5, $kept->getSets());
        self::assertSame(1, $kept->getPosition());
    }

    public function testMovingAndRemovingCellsFollowsTheCalendar(): void
    {
        $user = $this->user('athlete@example.com');
        $this->exercise('Développé couché')->setRefKey('bench');
        $this->em->flush();
        $push = self::session(self::PUSH, 'Push', [['exercise' => 'bench', 'sets' => 3]]);
        $copy = self::session(self::COPY, 'Push', [['exercise' => 'bench', 'sets' => 4]], self::PUSH);
        $this->put($user, ['name' => 'Force', 'weeks' => [self::week([0 => [$push], 2 => [$copy]])]]);

        $placed = $this->api($user, 'POST', '/api/plans/'.self::PLAN.'/calendar', ['startsOn' => '2027-01-04']);
        self::assertSame('2027-01-04', $placed['server']['startsOn']);
        self::assertSame('2027-01-04', $placed['weeks'][0]['days'][0][0]['calendar']['date']);

        // La première est faite, la seconde passe du mercredi au vendredi.
        $done = $this->scheduledFor(self::PUSH);
        $done->setStatus(ScheduledStatus::DONE);
        $this->freshEm()->flush();
        $moved = $this->put($user, ['name' => 'Force', 'weeks' => [self::week([0 => [$push], 4 => [$copy]])]], $placed['server']['revision']);
        self::assertSame('2027-01-08', $moved['weeks'][0]['days'][4][0]['calendar']['date']);
        self::assertNotSame($placed['server']['calendarStamp'], $moved['server']['calendarStamp']);

        // Retirées du plan toutes les deux : le fait reste, le prévu s'en va.
        $this->put($user, ['name' => 'Force', 'weeks' => [[]]], $moved['server']['revision']);
        $left = $this->freshEm()->getRepository(ScheduledWorkout::class)->findAll();
        self::assertSame([ScheduledStatus::DONE], array_map(static fn (ScheduledWorkout $one): ScheduledStatus => $one->getStatus(), $left));

        // Une seule séance en bibliothèque pour les deux cases.
        self::assertCount(1, $this->planning($user)['sessions']);
    }

    public function testWhatWasDoneComesBackSetBySet(): void
    {
        $user = $this->user('athlete@example.com');
        $bench = $this->exercise('Développé couché')->setRefKey('bench');
        $this->exercise('Dips')->setRefKey('dips');
        $curl = $this->exercise('Curl')->setRefKey('curl');
        $this->em->flush();
        // Le même exercice deux fois : le rang dit laquelle des deux lignes a été faite.
        $steps = [['exercise' => 'bench', 'sets' => 4, 'reps' => 8, 'weightKg' => 80], ['exercise' => 'dips', 'sets' => 3, 'reps' => 10], ['exercise' => 'bench', 'sets' => 1, 'reps' => 15, 'weightKg' => 60]];
        $this->put($user, ['name' => 'Force', 'weeks' => [self::week([0 => [self::session(self::PUSH, 'Push', $steps)]])]]);
        $placed = $this->api($user, 'POST', '/api/plans/'.self::PLAN.'/calendar', ['startsOn' => '2027-01-04']);

        $scheduled = $this->scheduledFor(self::PUSH);
        $lines = $scheduled->getWorkout()?->getBlocks()->first() ?: self::fail('Séance vide.');
        [$first, , $last] = $lines->getPrescribedExercises()->toArray();
        $scheduled->setStatus(ScheduledStatus::DONE)
            ->addLoggedExercise(self::logged($first->getExercise(), 0, [8, 8, 6, 5], 80, $first))
            ->addLoggedExercise(self::logged($last->getExercise(), 1, [15], 60, $last))
            ->addLoggedExercise(self::logged($this->freshEm()->find(Exercise::class, $curl->getId()), 2, [12, 12], 14));
        $this->freshEm()->flush();

        $plan = $this->api($user, 'GET', '/api/plans/'.self::PLAN);
        $done = $plan['weeks'][0]['days'][0][0]['calendar']['done'];
        self::assertSame([['bench', 0], ['bench', 1], ['curl', null]], array_map(static fn (array $one): array => [$one['exercise'], $one['rank']], $done));
        // L'échauffement ne compte pas, les répétitions manquées se voient.
        self::assertSame([8, 8, 6, 5], array_column($done[0]['lines'], 'reps'));
        self::assertSame(4, $done[0]['sets']);
        self::assertNotSame($placed['server']['calendarStamp'], $plan['server']['calendarStamp']);

        // Un réalisé corrigé après coup se voit, même si la séance datée n'a pas bougé.
        $scheduled = $this->scheduledFor(self::PUSH);
        $extra = $scheduled->getLoggedExercises()->last() ?: self::fail('Rien de fait.');
        $scheduled->removeLoggedExercise($extra);
        $scheduled->addLoggedExercise(self::logged($extra->getExercise(), 2, [12, 10], 14));
        $this->freshEm()->flush();
        self::assertNotSame($plan['server']['calendarStamp'], $this->api($user, 'GET', '/api/plans/'.self::PLAN)['server']['calendarStamp']);
    }

    public function testEmptyingTheCalendarKeepsThePlan(): void
    {
        $user = $this->user('athlete@example.com');
        $this->exercise('Développé couché')->setRefKey('bench');
        $this->em->flush();
        $this->put($user, ['name' => 'Force', 'weeks' => [self::week([0 => [self::session(self::PUSH, 'Push', [['exercise' => 'bench', 'sets' => 3]])]])]]);
        $this->api($user, 'POST', '/api/plans/'.self::PLAN.'/calendar', ['startsOn' => '2027-01-04']);

        $plan = $this->api($user, 'DELETE', '/api/plans/'.self::PLAN.'/calendar');

        self::assertNull($plan['server']['startsOn']);
        self::assertNull($plan['weeks'][0]['days'][0][0]['calendar']);
        self::assertCount(0, $this->freshEm()->getRepository(ScheduledWorkout::class)->findAll());
    }

    public function testACoachWritesTheirAthletesPlanWithoutErasingTheNotes(): void
    {
        $athlete = $this->user('athlete@example.com');
        $coach = $this->user('coach@example.com');
        $this->coach($coach, $athlete);
        $this->put($athlete, ['name' => 'Force', 'notes' => 'Mal au genou', 'weeks' => [[]]]);

        $seen = $this->api($coach, 'GET', '/api/plans/'.self::PLAN);
        self::assertSame('', $seen['notes']);
        self::assertSame($athlete->getId(), $seen['athlete']);

        $this->put($coach, ['name' => 'Force et vitesse', 'weeks' => [[]]], $seen['server']['revision']);
        $mine = $this->api($athlete, 'GET', '/api/plans/'.self::PLAN);
        self::assertSame(['Force et vitesse', 'Mal au genou'], [$mine['name'], $mine['notes']]);

        // Le réalisé, le lien et le plan lui-même restent à l'athlète.
        $this->api($coach, 'DELETE', '/api/plans/'.self::PLAN.'/calendar', status: 403);
        $this->api($coach, 'POST', '/api/plans/'.self::PLAN.'/share', status: 403);
    }

    public function testACoachCreatesAPlanAtTheirAthletes(): void
    {
        $athlete = $this->user('athlete@example.com');
        $coach = $this->user('coach@example.com');
        $stranger = $this->user('autre@example.com');
        $this->coach($coach, $athlete);

        $this->put($coach, ['name' => 'Force', 'weeks' => [[]], 'athlete' => $stranger->getId()], status: 422);
        $this->put($coach, ['name' => 'Force', 'weeks' => [[]], 'athlete' => $athlete->getId()]);

        self::assertSame([null], array_column($this->planning($athlete)['plans'], 'athlete'));
        self::assertSame([$athlete->getId()], array_column($this->planning($coach)['plans'], 'athlete'));
    }

    public function testAStrangerReachesNothing(): void
    {
        $user = $this->user('athlete@example.com');
        $stranger = $this->user('autre@example.com');
        $private = $this->exercise('Exercice privé', $user);
        $this->em->flush();
        $this->put($user, ['name' => 'Force', 'weeks' => [[]]]);

        foreach (['GET' => '', 'DELETE' => '', 'POST' => '/share'] as $method => $path) {
            $this->api($stranger, $method, '/api/plans/'.self::PLAN.$path, status: 403);
        }
        $this->put($stranger, ['name' => 'Volé', 'weeks' => [[]]], status: 403);
        $this->api($stranger, 'PUT', '/api/exercises/'.$private->getUuid(), ['name' => 'Volé', 'activity' => 'mobility'], 403);

        // L'exercice privé d'un autre ne se prescrit pas non plus.
        $this->api($stranger, 'PUT', '/api/workouts/'.self::PUSH, ['session' => self::session(self::PUSH, 'Push', [['exercise' => $private->getKey(), 'sets' => 1]])], 422);
        self::assertSame([], $this->planning($stranger)['sessions']);
    }

    public function testACellOfAnotherPlanIsNotTaken(): void
    {
        $user = $this->user('athlete@example.com');
        $this->exercise('Développé couché')->setRefKey('bench');
        $this->em->flush();
        $week = self::week([0 => [self::session(self::PUSH, 'Push', [['exercise' => 'bench', 'sets' => 3]])]]);
        $this->put($user, ['name' => 'Force', 'weeks' => [$week]]);

        $this->api($user, 'PUT', '/api/plans/01980000-0000-7000-8000-000000000002', ['plan' => ['name' => 'Autre', 'weeks' => [$week]]], 422);
        self::assertCount(1, $this->planning($user)['plans']);
    }

    public function testADeletedPlanIsNotCreatedAgainByALateEdit(): void
    {
        $user = $this->user('athlete@example.com');
        $this->em->flush();
        $sent = $this->put($user, ['name' => 'Force', 'weeks' => [[]]]);
        $this->api($user, 'DELETE', '/api/plans/'.self::PLAN, status: 204);

        $this->put($user, ['name' => 'Force 2', 'weeks' => [[]]], $sent['server']['revision'], 404);
    }

    public function testOnlyTheOwnersGoalsAreLinked(): void
    {
        $user = $this->user('athlete@example.com');
        $other = $this->user('autre@example.com');
        $goals = [];
        foreach ([$user, $other] as $i => $owner) {
            $goals[] = $goal = (new Goal())->setOwner($owner)->setTitle('Semi')->setTargetDate(new \DateTimeImmutable('+90 days'))->setSlug('semi-'.$i);
            $this->em->persist($goal);
        }
        $this->em->flush();

        $sent = $this->put($user, ['name' => 'Force', 'weeks' => [[]], 'goals' => [$goals[0]->getId(), $goals[1]->getId()]]);

        self::assertSame([$goals[0]->getId()], $sent['goals']);
    }

    public function testASessionLivesOnItsOwn(): void
    {
        $user = $this->user('athlete@example.com');
        $athlete = $this->user('eleve@example.com');
        $this->exercise('Développé couché')->setRefKey('bench');
        $this->coach($user, $athlete);
        $uri = '/api/workouts/'.self::PUSH;

        $saved = $this->api($user, 'PUT', $uri, ['session' => self::session(self::PUSH, 'Push', [['exercise' => 'bench', 'sets' => 3]])]);
        self::assertSame('Push', $saved['session']['title']);
        $this->api($user, 'PUT', $uri, ['session' => self::session(self::PUSH, 'Autre', []), 'baseRevision' => 'ancienne'], 409);

        self::assertStringContainsString('/s/', $this->api($user, 'POST', $uri.'/share')['shareUrl']);
        self::assertNull($this->api($user, 'DELETE', $uri.'/share')['shareUrl']);

        // Déjà faite hier : faite. Annoncée faite demain : prévue.
        $this->api($user, 'POST', $uri.'/calendar', ['date' => date('Y-m-d', strtotime('-1 day')), 'done' => true], 204);
        $this->api($user, 'POST', $uri.'/calendar', ['date' => date('Y-m-d', strtotime('+1 day')), 'done' => true], 204);
        $statuses = array_map(static fn (ScheduledWorkout $one): string => $one->getStatus()->value, $this->freshEm()->getRepository(ScheduledWorkout::class)->findBy([], ['scheduledDate' => 'ASC']));
        self::assertSame(['done', 'planned'], $statuses);

        $this->api($user, 'POST', $uri.'/give', ['athlete' => $athlete->getId()], 204);
        self::assertSame(['Push'], array_column(array_column($this->planning($athlete)['sessions'], 'session'), 'title'));

        $this->api($user, 'DELETE', $uri, status: 204);
        $this->api($user, 'GET', $uri, status: 404);
    }

    public function testACoachPlacesASessionButNeverLogsIt(): void
    {
        $athlete = $this->user('athlete@example.com');
        $coach = $this->user('coach@example.com');
        $this->coach($coach, $athlete);
        $this->api($athlete, 'PUT', '/api/workouts/'.self::PUSH, ['session' => self::session(self::PUSH, 'Push', [])]);

        $this->api($coach, 'POST', '/api/workouts/'.self::PUSH.'/calendar', ['date' => date('Y-m-d', strtotime('-1 day')), 'done' => true], 204);

        $scheduled = $this->freshEm()->getRepository(ScheduledWorkout::class)->findAll();
        self::assertCount(1, $scheduled);
        self::assertSame($athlete->getId(), $scheduled[0]->getOwner()?->getId());
        self::assertSame(ScheduledStatus::PLANNED, $scheduled[0]->getStatus());
    }

    public function testAPlanIsGivenAsACopyOrForGood(): void
    {
        $user = $this->user('coach@example.com');
        $athlete = $this->user('eleve@example.com');
        $stranger = $this->user('autre@example.com');
        $this->coach($user, $athlete);
        $this->put($user, ['name' => 'Force', 'weeks' => [[]]]);
        $uri = '/api/plans/'.self::PLAN.'/give';

        $this->api($user, 'POST', $uri, ['athlete' => $stranger->getId()], 422);
        $this->api($user, 'POST', $uri, ['athlete' => $athlete->getId(), 'keep' => true], 204);
        self::assertCount(1, $this->planning($athlete)['plans']);

        $this->api($user, 'POST', $uri, ['athlete' => $athlete->getId(), 'keep' => false], 204);
        self::assertCount(2, $this->planning($athlete)['plans']);
        self::assertSame([$athlete->getId(), $athlete->getId()], array_column($this->planning($user)['plans'], 'athlete'));
    }

    public function testExportsAreWorkbooks(): void
    {
        $user = $this->user('athlete@example.com');
        $this->exercise('Développé couché')->setRefKey('bench');
        $this->em->flush();
        $this->put($user, ['name' => 'Force', 'weeks' => [self::week([0 => [self::session(self::PUSH, 'Push', [['exercise' => 'bench', 'sets' => 3]])]])]]);

        foreach (['/api/plans/'.self::PLAN, '/api/workouts/'.self::PUSH] as $uri) {
            $this->client->request('GET', $uri.'/export', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token($user)]);
            self::assertResponseIsSuccessful();
            self::assertStringStartsWith('PK', $this->client->getInternalResponse()->getContent());
        }
    }

    public function testAnExerciseIsCreatedCorrectedAndPhotographed(): void
    {
        $user = $this->user('athlete@example.com');
        $this->em->flush();
        $uri = '/api/exercises/'.self::PUSH;
        $body = ['name' => 'Tirage maison', 'activity' => 'gym', 'targetAreas' => ['back', 'biceps'], 'primaryAreas' => ['back']];

        $this->api($user, 'PUT', $uri, [...$body, 'primaryAreas' => ['quadriceps']], 422);
        $this->api($user, 'PUT', $uri, $body, 204);
        $this->api($user, 'PUT', $uri, [...$body, 'name' => 'Tirage à l\'élastique'], 204);
        $this->api($user, 'PUT', $uri.'/image', ['jpeg' => base64_encode('pas une image')], 422);
        $this->api($user, 'PUT', $uri.'/image', ['jpeg' => base64_encode($this->jpeg(1080, 1080))], 204);

        $exercise = $this->planning($user)['exercises'][0];
        self::assertSame([self::PUSH, 'Tirage à l\'élastique', true], [$exercise['key'], $exercise['name'], $exercise['mine']]);
        self::assertNotNull($exercise['imageUrl']);
    }

    public function testAnInvalidPlanIsRefused(): void
    {
        $user = $this->user('athlete@example.com');
        $this->exercise('Développé couché')->setRefKey('bench');
        $this->em->flush();

        $this->put($user, ['name' => '', 'weeks' => [[]]], status: 422);
        $this->put($user, ['name' => 'Vide', 'weeks' => []], status: 422);
        $this->put($user, ['name' => 'Trop lourd', 'weeks' => [self::week([0 => [self::session(self::PUSH, 'Push', [['exercise' => 'bench', 'weightKg' => 5000]])]])]], status: 422);
        $this->put($user, ['name' => 'Inconnu', 'weeks' => [self::week([0 => [self::session(self::PUSH, 'Push', [['exercise' => 'disparu']])]])]], status: 422);

        self::assertCount(0, $this->freshEm()->getRepository(PlanTemplate::class)->findAll());
        self::assertCount(0, $this->freshEm()->getRepository(Workout::class)->findAll());
    }

    public function testTheCalendarFeedLinkIsReplaced(): void
    {
        $user = $this->user('athlete@example.com');
        $this->em->flush();

        self::assertNull($this->planning($user)['feedUrl']);
        $first = $this->api($user, 'POST', '/api/calendar/feed')['feedUrl'];
        $second = $this->api($user, 'POST', '/api/calendar/feed')['feedUrl'];

        self::assertNotSame($first, $second);
        self::assertSame($second, $this->planning($user)['feedUrl']);
    }

    /**
     * @param array<string, mixed> $plan
     *
     * @return array<string, mixed>
     */
    private function put(User $user, array $plan, ?string $base = null, int $status = 200): array
    {
        return $this->api($user, 'PUT', '/api/plans/'.self::PLAN, ['plan' => $plan, 'baseRevision' => $base], $status);
    }

    /**
     * @param array<int, list<array<string, mixed>>> $days
     *
     * @return array{days: list<list<array<string, mixed>>>}
     */
    private static function week(array $days): array
    {
        return ['days' => array_values(array_replace(array_fill(0, 7, []), $days))];
    }

    /**
     * @param list<array<string, mixed>> $steps
     *
     * @return array<string, mixed>
     */
    private static function session(string $id, string $title, array $steps, ?string $lineage = null): array
    {
        return array_filter(['id' => $id, 'title' => $title, 'blocks' => [['exercises' => $steps]], 'lineage' => $lineage]);
    }

    private function scheduledFor(string $cell): ScheduledWorkout
    {
        $item = $this->freshEm()->getRepository(PlanItem::class)->findOneBy(['uuid' => Uuid::fromString($cell)]);

        return $this->freshEm()->getRepository(ScheduledWorkout::class)->findOneBy(['sourcePlanItem' => $item]) ?? self::fail('Séance datée introuvable.');
    }

    /**
     * Un échauffement, puis une série de travail par nombre de répétitions.
     *
     * @param list<int> $reps
     */
    private static function logged(?Exercise $exercise, int $position, array $reps, float $kg, ?PrescribedExercise $source = null): LoggedExercise
    {
        $logged = (new LoggedExercise())->setExercise($exercise)->setExerciseName((string) $exercise?->getName())->setPosition($position)->setSourcePrescribedExercise($source)
            ->addLoggedSet((new LoggedSet())->setPosition(0)->setSetType(SetType::WARMUP)->setReps(10)->setWeightKg(20));
        foreach ($reps as $i => $count) {
            $logged->addLoggedSet((new LoggedSet())->setPosition($i + 1)->setSetType(SetType::NORMAL)->setReps($count)->setWeightKg($kg));
        }

        return $logged;
    }
}
