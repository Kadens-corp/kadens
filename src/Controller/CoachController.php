<?php

namespace App\Controller;

use App\Entity\Coaching;
use App\Entity\Exercise;
use App\Entity\PlanTemplate;
use App\Entity\ScheduledWorkout;
use App\Entity\User;
use App\Entity\Workout;
use App\Enum\AthleteTab;
use App\Enum\CoachingStatus;
use App\Enum\MuscleGroup;
use App\Enum\ScheduledStatus;
use App\Enum\StatsRange;
use App\Enum\StatsTab;
use App\Http\BackTarget;
use App\Http\NoLongerCoachException;
use App\Repository\CoachingRepository;
use App\Repository\GoalRepository;
use App\Repository\PlanTemplateRepository;
use App\Repository\ScheduledWorkoutRepository;
use App\Repository\WorkoutRepository;
use App\Security\Voter\ExerciseVoter;
use App\Service\AthleteHeadline;
use App\Service\CalendarWeek;
use App\Service\CoachingResolver;
use App\Service\ExerciseBodyMap;
use App\Service\ExerciseProgress;
use App\Service\ExerciseTrajectory;
use App\Service\HeartRateZones;
use App\Service\PlanScheduler;
use App\Service\ProfileStats;
use App\Service\RecentSessions;
use App\Service\SessionNature;
use App\Service\SessionRecaps;
use App\Service\SharedPlanCopier;
use App\Service\SharedWorkoutCopier;
use App\Service\SlugGenerator;
use App\Service\StatsPeriod;
use App\Service\TrainingHistory;
use App\Service\TrainingLog;
use App\Service\TrainingStats;
use App\Service\WorkoutMetrics;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\UX\Turbo\TurboBundle;

/**
 * Espace de travail du coach (ROLE_COACH, cf. access_control).
 *
 * Il n'y a **pas de tableau de bord ici** : la liste des athlètes et la gestion
 * des relations vivent sur `/coaching`, page unique pour les deux sens de la
 * relation. `/coach` ne porte que la fiche de travail d'un athlète donné.
 *
 * Principe directeur : **le contenu créé ici est possédé par l'athlète**
 * (`setOwner($athlete)`). Ces actions sont volontairement minces — elles créent
 * la coquille puis renvoient vers les éditeurs habituels (compositeur de séance,
 * éditeur de plan), qui fonctionnent tels quels pour le coach une fois les voters
 * étendus à la relation acceptée. On ne duplique aucun éditeur.
 *
 * Conséquence : tout apparaît d'office chez l'athlète (bibliothèque, calendrier),
 * et `PlanScheduler::resync()` reste cohérent puisque son repli sur
 * `$template->getOwner()` désigne bien l'athlète.
 *
 * @phpstan-import-type PlanRun from AthleteHeadline
 */
#[Route('/coach')]
final class CoachController extends AbstractController
{
    /** Les sections de la fiche où l'on reste après le geste : leur ancre (#125). */
    private const SECTION_SCHEDULE = 'poser-une-seance';
    private const SECTION_PLACE = 'placer-un-plan';
    private const SECTION_PLAN_COPY = 'un-de-mes-plans';
    private const SECTION_WORKOUT_COPY = 'une-de-mes-seances';

    /** Prochaines séances listées sur la fiche ; la suite se lit dans l'agenda. */
    private const UPCOMING = 5;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CoachingResolver $coachingResolver,
        private readonly CoachingRepository $coachingRepository,
        private readonly ScheduledWorkoutRepository $scheduledWorkouts,
        private readonly WorkoutRepository $workouts,
        private readonly PlanTemplateRepository $planTemplates,
        private readonly GoalRepository $goals,
        private readonly SessionRecaps $sessionRecaps,
        private readonly RecentSessions $recentSessions,
        private readonly SessionNature $sessionNature,
        private readonly TrainingLog $trainingLog,
        private readonly CalendarWeek $calendarWeek,
        private readonly PlanScheduler $planScheduler,
        private readonly WorkoutMetrics $workoutMetrics,
    ) {
    }

    /**
     * La fiche d'un athlète suivi, en onglets (`AthleteTab`). Le suivi d'abord :
     * ce qu'il a fait, sa semaine, la suite. C'est aussi le point de départ de
     * toutes les actions « pour lui ».
     *
     * Tout se scope sur `$athlete`, jamais sur `$this->getUser()` — c'est la règle
     * de toute vue ouverte au coach, et c'est ici qu'elle est la plus visible : la
     * page ne parle que de quelqu'un d'autre.
     *
     * Le réalisé est en **lecture seule**, sans rien à ajouter pour ça : la page
     * de séance datée où mène chaque carte n'ouvre son bloc de suppression qu'à
     * l'attribut `LOG`, réservé au propriétaire (KL-06). Le coach programme, il ne
     * consigne pas.
     *
     * Chaque onglet ne charge que ce qu'il montre. `?plan=` (« Placer dans son
     * agenda », sur la page d'un plan) ouvre la Programmation sur ce plan.
     */
    #[Route('/athlete/{id}', name: 'app_coach_athlete', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function athlete(
        #[MapEntity(id: 'id')] User $athlete,
        AthleteHeadline $athleteHeadline,
        ProfileStats $profileStats,
        HeartRateZones $heartRateZones,
        Request $request,
    ): Response {
        $this->denyUnlessCoachOf($athlete);

        /** @var User $coach */
        $coach = $this->getUser();
        $today = new \DateTimeImmutable('today');
        $preselectPlanId = $request->query->getInt('plan');
        $tab = $preselectPlanId > 0 ? AthleteTab::PROGRAM : AthleteTab::resolve($request->query->getString('tab'));
        $headline = $athleteHeadline->for($athlete, $today);

        return $this->render('coach/athlete.html.twig', [
            'athlete' => $athlete,
            // La relation porte les notes privées du coach (#65).
            'coaching' => $this->acceptedRelation($coach, $athlete),
            'tab' => $tab,
            'tabs' => AthleteTab::cases(),
            'headline' => $headline,
        ] + match ($tab) {
            AthleteTab::OVERVIEW => $this->overviewContext($athlete, $today, $request->query->getString('week'), $headline['run']),
            AthleteTab::PROGRAM => $this->programContext($athlete, $coach, $preselectPlanId, $headline['run']),
            // Mêmes services que la page profil : ils prennent n'importe quel User.
            // Le coach a besoin des 1RM, records et zones cardio pour programmer.
            AthleteTab::SHEET => ['stats' => $profileStats->for($athlete), 'hrZones' => $heartRateZones->forUser($athlete)],
            AthleteTab::STATS => ['stats' => $profileStats->for($athlete)],
        });
    }

    /**
     * L'onglet Suivi : cartes des dernières séances faites, séances échues des
     * dernières semaines, semaine de calendrier, prochaines séances et échéances.
     *
     * @param PlanRun|null $run le plan en cours, situé dans la semaine affichée
     *
     * @return array<string, mixed>
     */
    private function overviewContext(User $athlete, \DateTimeImmutable $today, string $week, ?array $run): array
    {
        $recaps = $this->sessionRecaps->latest($athlete, $today);
        $shown = array_flip(array_column($recaps, 'id'));

        // Ce qui a sa carte n'est pas répété en ligne. Le reste mêle faites,
        // manquées et pas cochées (C-10, C-11).
        $recent = array_values(array_filter(
            $this->recentSessions->for($athlete, $today),
            static fn (array $row): bool => !isset($shown[$row['id']]),
        ));

        // « Prochaines séances » garde ce qui est encore à venir, « Dernières
        // séances » ce qui est échu : une séance d'aujourd'hui déjà cochée passe
        // de l'un à l'autre, jamais dans les deux (#76).
        $window = $this->scheduledWorkouts->findByOwnerBetween($athlete, RecentSessions::since($today), $today->modify('+8 weeks'));
        $upcoming = \array_slice(array_values(array_filter(
            $window,
            static fn (ScheduledWorkout $scheduled): bool => !RecentSessions::isPast($scheduled, $today)
                && ScheduledStatus::PLANNED === $scheduled->getStatus(),
        )), 0, self::UPCOMING);

        $ref = \DateTimeImmutable::createFromFormat('!Y-m-d', $week) ?: $today;
        $calendar = $this->calendarWeek->for($athlete, $ref);

        // Le plan en cours, vu de la semaine affichée ; hors de ses bornes, rien.
        $planWeek = null === $run ? 0 : AthleteHeadline::weekOf($run['anchor'], $ref);

        return [
            'recaps' => $recaps,
            'recent' => $recent,
            'recentWeeks' => RecentSessions::WEEKS,
            'unchecked' => \count(array_filter($recent, static fn (array $row): bool => ScheduledStatus::PLANNED === $row['status'])),
            'natures' => $this->sessionNature->forSessions($athlete, $window),
            'loggedTotal' => $this->trainingLog->total($athlete),
            'unloggedStrength' => $this->trainingLog->unloggedStrength($athlete),
            'upcoming' => $upcoming,
            'goals' => $this->goals->findUpcomingForOwner($athlete, 3),
            'week' => $calendar,
            'planWeek' => null !== $run && $planWeek >= 1 && $planWeek <= $run['weeks'] ? $planWeek : null,
            'statuses' => ScheduledStatus::cases(),
        ];
    }

    /**
     * L'onglet Programmation : ses plans et ses séances, l'action sur la ligne.
     *
     * @param PlanRun|null $run le plan en cours, en tête de liste
     *
     * @return array<string, mixed>
     */
    private function programContext(User $athlete, User $coach, int $preselectPlanId, ?array $run): array
    {
        $plans = $this->planTemplates->findBy(['owner' => $athlete], ['title' => 'ASC']);
        $currentId = null === $run ? null : $run['template']->getId();
        usort($plans, static fn (PlanTemplate $a, PlanTemplate $b): int => ($b->getId() === $currentId) <=> ($a->getId() === $currentId));
        $coachWorkouts = $this->workouts->findLibraryForOwner($coach);
        $lastDone = $this->scheduledWorkouts->lastDoneDateByLineage($athlete);

        // La dernière faite d'abord : c'est celle qu'on repose. Tri stable, le
        // titre (ordre de la requête) départage.
        $workouts = $this->workouts->findLibraryForOwnerWithContent($athlete);
        usort($workouts, static fn (Workout $a, Workout $b): int => ($lastDone[(int) $b->getId()] ?? null) <=> ($lastDone[(int) $a->getId()] ?? null));

        $natures = [];
        foreach ($workouts as $workout) {
            $natures[(int) $workout->getId()] = $this->workoutMetrics->distinctActivities($workout)[0] ?? null;
        }

        return [
            'plans' => $plans,
            'workouts' => $workouts,
            'workoutNatures' => $natures,
            'lastDone' => $lastDone,
            // Ce que le coach peut donner, et le doublon annoncé avant (#82).
            'coachWorkouts' => $coachWorkouts,
            'coachPlans' => $this->planTemplates->findBy(['owner' => $coach], ['title' => 'ASC']),
            'existingCopies' => $this->existingCopies($workouts, $coachWorkouts, $athlete),
            // Aperçu des dates avant de placer un plan (#68), et présélection
            // depuis « Placer dans son agenda » sur la page du plan.
            'planPlacement' => $this->planScheduler->placementPreviews($plans, $athlete),
            'preselectPlanId' => $preselectPlanId,
        ];
    }

    /**
     * La trajectoire d'un exercice **chez l'athlète** : même page que
     * `/exercise/{id}`, lue au nom de quelqu'un d'autre.
     *
     * Elle existe parce que `ExerciseController::show()` scope volontairement sur
     * `$this->getUser()` — « est-ce que MOI je progresse » sur un exercice de la
     * bibliothèque globale, que tout le monde pratique. Cette question-là garde sa
     * page ; celle du coach en a désormais une autre, au lieu de basculer en
     * silence d'un athlète à soi au clic depuis le compositeur.
     *
     * Deux gardes, pas une : coach accepté de l'athlète (l'historique lu), **et**
     * `ExerciseVoter::VIEW` sur l'exercice (un exercice perso d'un tiers reste
     * fermé — la relation de coaching ne l'ouvre que dans son propre sens).
     */
    #[Route('/athlete/{id}/exercise/{exerciseId}', name: 'app_coach_athlete_exercise', methods: ['GET'], requirements: ['id' => '\d+', 'exerciseId' => '\d+'])]
    public function athleteExercise(
        Request $request,
        #[MapEntity(id: 'id')] User $athlete,
        #[MapEntity(id: 'exerciseId')] Exercise $exercise,
        ExerciseTrajectory $trajectory,
        ExerciseProgress $progress,
        ExerciseBodyMap $bodyMap,
    ): Response {
        $this->denyUnlessCoachOf($athlete);
        $this->denyAccessUnlessGranted(ExerciseVoter::VIEW, $exercise);

        $path = $trajectory->for($athlete, $exercise);
        $viewer = $this->getUser();

        return $this->render('exercise/show.html.twig', [
            'exercise' => $exercise,
            // La silhouette reste celle du coach (réglage d'affichage), les
            // courbes et le plan en cours sont ceux de l'athlète.
            'bodyMap' => $bodyMap->for($exercise, $viewer instanceof User ? $viewer : null),
            'trajectory' => $path,
            'progress' => null === $path ? null : $progress->for($athlete, $exercise, $request->query->getString('range')),
            'subject' => $athlete,
        ]);
    }

    /**
     * Les statistiques de l'athlète sur une fenêtre de temps — `/profile/stats`
     * lu au nom de quelqu'un d'autre, même template et même moteur
     * (`TrainingStats` prend n'importe quel `User`).
     *
     * La fenêtre reste un paramètre d'URL : « les stats de juillet de X » se
     * partage et se met en favori, comme les siennes.
     */
    #[Route('/athlete/{id}/stats', name: 'app_coach_athlete_stats', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function athleteStats(
        Request $request,
        #[MapEntity(id: 'id')] User $athlete,
        TrainingStats $training,
    ): Response {
        $this->denyUnlessCoachOf($athlete);

        $period = StatsPeriod::resolve($request->query->getString('range'));

        return $this->render('profile/stats.html.twig', [
            'stats' => $training->over($athlete, $period),
            'period' => $period,
            'ranges' => StatsRange::pickable(),
            'months' => $training->availableMonths($athlete),
            'years' => $training->availableYears($athlete),
            'tab' => StatsTab::resolve($request->query->getString('tab')),
            'tabs' => StatsTab::cases(),
            'subject' => $athlete,
        ]);
    }

    /**
     * L'historique en calendrier de l'athlète — `/profile/history` lu au nom de
     * quelqu'un d'autre. Sans paramètre de fenêtre, comme l'original : la réponse
     * EST l'étendue complète.
     */
    #[Route('/athlete/{id}/history', name: 'app_coach_athlete_history', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function athleteHistory(
        #[MapEntity(id: 'id')] User $athlete,
        TrainingHistory $history,
    ): Response {
        $this->denyUnlessCoachOf($athlete);

        return $this->render('profile/history.html.twig', [
            'history' => $history->calendar($athlete),
            'groups' => MuscleGroup::cases(),
            'subject' => $athlete,
        ]);
    }

    /**
     * L'agenda de l'athlète, semaine par semaine — `/calendar/week` lu au nom de
     * quelqu'un d'autre, même template et même service (`CalendarWeek` prend
     * n'importe quel `User`) (#77, C-14).
     *
     * La fiche ne listait ses huit prochaines semaines qu'en texte : le coach ne
     * pouvait ni ouvrir, ni déplacer, ni retirer une séance prévue. Ici chaque
     * pastille porte les gestes du calendrier (statut, déplacer, retirer), tous
     * gardés par `ScheduledWorkoutVoter::EDIT`, qui a déjà sa branche coach. Le
     * réalisé et le ressenti restent à l'athlète (`LOG`) : la modale ne les
     * propose pas.
     *
     * Ce qui ne s'y trouve PAS, volontairement : la barre d'ajout, l'export et
     * l'abonnement ICS. La première pose depuis la bibliothèque du lecteur, les
     * deux autres livrent le calendrier du lecteur. Poser pour l'athlète reste
     * sur sa fiche, qui sait déjà le faire avec SA bibliothèque.
     */
    #[Route('/athlete/{id}/calendar/{date}', name: 'app_coach_athlete_calendar', methods: ['GET'], requirements: ['id' => '\d+', 'date' => '\d{4}-\d{2}-\d{2}'], defaults: ['date' => null])]
    public function athleteCalendar(
        #[MapEntity(id: 'id')] User $athlete,
        CalendarWeek $calendarWeek,
        ?string $date = null,
    ): Response {
        $this->denyUnlessCoachOf($athlete);

        $ref = null === $date ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (false === $ref) {
            $ref = new \DateTimeImmutable('today');
        }

        return $this->render('calendar/week.html.twig', [
            ...$calendarWeek->for($athlete, $ref),
            'statuses' => ScheduledStatus::cases(),
            'subject' => $athlete,
        ]);
    }

    /**
     * Le journal du réalisé de l'athlète — `/profile/log` lu au nom de quelqu'un
     * d'autre, même template et même service (`TrainingLog` prend n'importe quel
     * `User`).
     *
     * C'est la sortie de la fiche, qui ne montre que ses dernières semaines :
     * au-delà, ce n'était plus une fiche, mais il fallait bien un endroit où lire
     * la suite. La fenêtre est un paramètre d'URL, comme pour les statistiques.
     */
    #[Route('/athlete/{id}/log', name: 'app_coach_athlete_log', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function athleteLog(
        Request $request,
        #[MapEntity(id: 'id')] User $athlete,
        TrainingLog $log,
        TrainingStats $training,
    ): Response {
        $this->denyUnlessCoachOf($athlete);

        $period = StatsPeriod::resolve($request->query->getString('range'));

        $groups = $log->monthly($athlete, $period);

        return $this->render('profile/log.html.twig', [
            'groups' => $groups,
            'sessions' => array_sum(array_column($groups, 'sessions')),
            'total' => $log->total($athlete),
            'unloggedStrength' => $log->unloggedStrength($athlete, $period),
            'period' => $period,
            'ranges' => StatsRange::pickable(),
            'months' => $training->availableMonths($athlete),
            'years' => $training->availableYears($athlete),
            'subject' => $athlete,
        ]);
    }

    /**
     * Crée une séance vide **pour** l'athlète et bascule sur le compositeur normal.
     * Le coach y a accès parce que WorkoutVoter accorde EDIT au coach accepté du
     * propriétaire.
     */
    #[Route('/athlete/{id}/workout/new', name: 'app_coach_workout_new', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function newWorkout(
        Request $request,
        #[MapEntity(id: 'id')] User $athlete,
        SlugGenerator $slugGenerator,
    ): Response {
        $this->denyUnlessCoachOf($athlete);
        $this->denyUnlessCsrf($request, 'coach_workout_new'.$athlete->getId());

        $title = trim($request->getPayload()->getString('title')) ?: Workout::DRAFT_TITLE;

        $workout = (new Workout())
            ->setOwner($athlete)
            ->setTitle($title)
            ->setSlug($slugGenerator->generate($title, Workout::class));

        $this->entityManager->persist($workout);
        $this->entityManager->flush();

        $this->addFlash('success', sprintf('Séance créée pour %s. Compose-la maintenant.', $athlete->getDisplayName()));

        return $this->redirectToEditor('app_workout_edit', (int) $workout->getId(), $athlete, Workout::DRAFT_TITLE === $title);
    }

    /**
     * Ajoute à la bibliothèque de l'athlète une copie d'une séance **du coach**
     * (#58). La copie appartient à l'athlète, comme tout ce que le coach crée ici,
     * et l'original reste intact chez le coach : l'adapter à l'athlète ne touche
     * pas sa séance modèle.
     *
     * Seule une séance de la bibliothèque du coach est acceptée (pas une copie
     * locale de plan, pas le contenu d'un tiers). Les exercices perso du coach
     * restent référencés, la relation acceptée les ouvre à l'athlète
     * (cf. `SharedWorkoutCopier`).
     *
     * Bascule ensuite sur le compositeur, avec la fiche athlète comme retour.
     */
    #[Route('/athlete/{id}/workout/copy', name: 'app_coach_workout_copy', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function copyWorkout(
        Request $request,
        #[MapEntity(id: 'id')] User $athlete,
        WorkoutRepository $workoutRepository,
        SharedWorkoutCopier $copier,
    ): Response {
        $this->denyUnlessCoachOf($athlete);
        $this->denyUnlessCsrf($request, 'coach_workout_copy'.$athlete->getId());

        /** @var User $coach */
        $coach = $this->getUser();
        $source = $workoutRepository->find($request->getPayload()->getInt('workout'));

        if (!$source instanceof Workout || $source->getOwner()?->getId() !== $coach->getId() || $source->isPlanLocal()) {
            return $this->backToSection($request, $athlete, self::SECTION_WORKOUT_COPY, 'error', 'Choisis une séance de ta bibliothèque.');
        }

        $copy = $copier->copyFor($source, $athlete)->workout;
        $this->entityManager->flush();

        // On reste sur la fiche (#125), comme pour la copie de plan : la séance
        // apparaît dans « Ses séances », d'où elle s'ouvre, et le formulaire
        // annonce désormais la copie existante (#82).
        return $this->backToSection($request, $athlete, self::SECTION_WORKOUT_COPY, 'success', sprintf(
            'Copie de « %s » donnée à %s. Ajuste-la à son niveau si besoin.', $copy->getTitle(), $athlete->getDisplayName(),
        ));
    }

    /**
     * Les copies que l'athlète a déjà des séances du coach (#82), par id de séance
     * source : combien, et la plus récemment modifiée, celle qu'on lui propose
     * d'ouvrir plutôt que d'en créer une de plus. Toute copie de bibliothèque
     * compte, qu'elle vienne de « Ajouter à sa bibliothèque » ou d'une séance
     * posée dans son plan (`SharedWorkoutCopier::libraryCopyFor`).
     *
     * Filtré sur les ids des séances du coach, sans remonter `copiedFrom` : lire
     * l'id d'un proxy ne le charge pas, lire son propriétaire si.
     *
     * @param list<Workout> $athleteWorkouts
     * @param list<Workout> $coachWorkouts
     *
     * @return array<int, array{count: int, title: string, modifiedAt: string, url: string}>
     */
    private function existingCopies(array $athleteWorkouts, array $coachWorkouts, User $athlete): array
    {
        $sourceIds = array_flip(array_map(static fn (Workout $workout): int => (int) $workout->getId(), $coachWorkouts));

        /** @var array<int, list<Workout>> $bySource */
        $bySource = [];
        foreach ($athleteWorkouts as $workout) {
            $sourceId = $workout->getCopiedFrom()?->getId();
            if (null !== $sourceId && isset($sourceIds[$sourceId])) {
                $bySource[$sourceId][] = $workout;
            }
        }

        $copies = [];
        foreach ($bySource as $sourceId => $workouts) {
            usort($workouts, static fn (Workout $a, Workout $b): int => self::modifiedAt($b) <=> self::modifiedAt($a));
            $latest = $workouts[0];

            $copies[$sourceId] = [
                'count' => count($workouts),
                'title' => (string) $latest->getTitle(),
                'modifiedAt' => self::modifiedAt($latest)->format('d/m/Y'),
                'url' => $this->generateUrl('app_workout_edit', [
                    'id' => $latest->getId(),
                    'from' => BackTarget::token(BackTarget::ATHLETE_PROGRAM, (int) $athlete->getId()),
                ]),
            ];
        }

        return $copies;
    }

    private static function modifiedAt(Workout $workout): \DateTimeImmutable
    {
        return $workout->getUpdatedAt() ?? $workout->getCreatedAt() ?? new \DateTimeImmutable();
    }

    /**
     * Donne à l'athlète une copie d'un plan **du coach** (#58), comme `copyWorkout`
     * pour une séance. Le plan modèle reste chez le coach ; la copie, ses cases et
     * leurs séances racines appartiennent à l'athlète (`SharedPlanCopier`).
     *
     * Pour donner le plan lui-même plutôt qu'une copie, c'est l'éditeur de plan
     * (« Donner ce plan à », `PlanTemplateController::assign`).
     */
    #[Route('/athlete/{id}/plan/copy', name: 'app_coach_plan_copy', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function copyPlan(
        Request $request,
        #[MapEntity(id: 'id')] User $athlete,
        PlanTemplateRepository $planTemplateRepository,
        SharedPlanCopier $copier,
    ): Response {
        $this->denyUnlessCoachOf($athlete);
        $this->denyUnlessCsrf($request, 'coach_plan_copy'.$athlete->getId());

        /** @var User $coach */
        $coach = $this->getUser();
        $source = $planTemplateRepository->find($request->getPayload()->getInt('plan'));

        if (!$source instanceof PlanTemplate || $source->getOwner()?->getId() !== $coach->getId()) {
            return $this->backToSection($request, $athlete, self::SECTION_PLAN_COPY, 'error', 'Choisis un plan de ta bibliothèque.');
        }

        $copy = $copier->copyFor($source, $athlete);
        $this->entityManager->flush();

        // On reste sur la fiche (#125) : le plan apparaît dans « Ses plans », d'où
        // il s'ouvre. L'éditeur s'ouvrait d'office et faisait perdre la fiche.
        return $this->backToSection($request, $athlete, self::SECTION_PLAN_COPY, 'success', sprintf(
            '« %s » ajouté aux plans de %s, avec ses séances.', $copy->getTitle(), $athlete->getDisplayName(),
        ));
    }

    /**
     * Crée un plan vide pour l'athlète et bascule sur l'éditeur de plan normal.
     */
    #[Route('/athlete/{id}/plan/new', name: 'app_coach_plan_new', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function newPlan(
        Request $request,
        #[MapEntity(id: 'id')] User $athlete,
        SlugGenerator $slugGenerator,
    ): Response {
        $this->denyUnlessCoachOf($athlete);
        $this->denyUnlessCsrf($request, 'coach_plan_new'.$athlete->getId());

        $payload = $request->getPayload();
        $title = trim($payload->getString('title')) ?: PlanTemplate::DRAFT_TITLE;
        $weeks = max(1, min(52, $payload->getInt('durationWeeks', 4)));

        $template = (new PlanTemplate())
            ->setOwner($athlete)
            ->setTitle($title)
            ->setDurationWeeks($weeks)
            ->setSlug($slugGenerator->generate($title, PlanTemplate::class));

        $this->entityManager->persist($template);
        $this->entityManager->flush();

        $this->addFlash('success', sprintf('Plan créé pour %s. Ajoute maintenant ses séances dans la grille.', $athlete->getDisplayName()));

        return $this->redirectToEditor('app_plan_template_edit', (int) $template->getId(), $athlete, PlanTemplate::DRAFT_TITLE === $title);
    }

    /**
     * Pose une séance de la bibliothèque de l'athlète sur une date de SON
     * calendrier. Calqué sur `ScheduledWorkoutController::place`, à ceci près que
     * l'owner posé est l'athlète, pas l'utilisateur courant.
     */
    #[Route('/athlete/{id}/schedule', name: 'app_coach_schedule', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function scheduleWorkout(
        Request $request,
        #[MapEntity(id: 'id')] User $athlete,
        WorkoutRepository $workoutRepository,
    ): Response {
        $this->denyUnlessCoachOf($athlete);
        $this->denyUnlessCsrf($request, 'coach_schedule'.$athlete->getId());

        $payload = $request->getPayload();

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $payload->getString('date')) ?: null;
        $workout = $workoutRepository->find($payload->getInt('workoutId'));

        // Même garde-fou que la pose côté athlète : une copie privée de plan
        // (planLocal) n'est jamais posable seule. On exige en plus que la séance
        // appartienne bien à cet athlète : sans ça, un coach poserait sa propre
        // séance (ou celle d'un autre athlète) sur ce calendrier.
        if (null === $date || null === $workout || $workout->isPlanLocal() || $workout->getOwner() !== $athlete) {
            return $this->backToSection($request, $athlete, self::SECTION_SCHEDULE, 'error', 'Impossible de planifier cette séance.');
        }

        $scheduled = (new ScheduledWorkout())
            ->setWorkout($workout)
            ->setScheduledDate($date)
            ->setOwner($athlete)
            ->setStatus(ScheduledStatus::PLANNED);

        $this->entityManager->persist($scheduled);
        $this->entityManager->flush();

        return $this->backToSection($request, $athlete, self::SECTION_SCHEDULE, 'success', sprintf(
            'Séance posée au %s sur le calendrier de %s.', $date->format('d/m/Y'), $athlete->getDisplayName(),
        ));
    }

    /**
     * Place un plan de l'athlète dans son agenda. `PlanScheduler` prend un owner
     * explicite : on lui passe l'athlète, donc la pose et les resync ultérieurs
     * restent les siens.
     */
    #[Route('/athlete/{id}/instantiate', name: 'app_coach_instantiate', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function instantiatePlan(
        Request $request,
        #[MapEntity(id: 'id')] User $athlete,
        PlanTemplateRepository $planTemplateRepository,
        PlanScheduler $planScheduler,
    ): Response {
        $this->denyUnlessCoachOf($athlete);
        $this->denyUnlessCsrf($request, 'coach_instantiate'.$athlete->getId());

        $payload = $request->getPayload();

        $template = $planTemplateRepository->find($payload->getInt('planId'));
        $startDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $payload->getString('startDate')) ?: null;

        if (null === $template || null === $startDate || $template->getOwner() !== $athlete) {
            return $this->backToSection($request, $athlete, self::SECTION_PLACE, 'error', 'Impossible de placer ce plan dans l\'agenda.');
        }

        $alreadyOnCalendar = $planScheduler->isInstantiated($template, $athlete);
        $created = $planScheduler->instantiate($template, $athlete, $startDate);

        $count = \count($created);
        $plural = $count > 1 ? 's' : '';
        return $this->backToSection($request, $athlete, self::SECTION_PLACE, 'success', $alreadyOnCalendar
            ? sprintf(
                'Le plan « %s » était déjà dans l\'agenda de %s : %d nouvelle%s séance%s ajoutée%s, les autres n\'ont pas bougé.',
                $template->getTitle(), $athlete->getDisplayName(), $count, $plural, $plural, $plural,
            )
            : sprintf(
                'Plan « %s » placé dans l\'agenda de %s : %d séance%s.',
                $template->getTitle(), $athlete->getDisplayName(), $count, $plural,
            ));
    }

    /**
     * La fin d'un geste fait depuis la fiche (#125) : poser une séance, placer un
     * plan, lui donner une de ses séances ou un de ses plans. On reste où l'on a
     * cliqué.
     *
     * Ces gestes redirigeaient vers la fiche, qui se rouvrait en haut : le coach
     * perdait le formulaire qu'il venait de remplir. Désormais :
     *  - avec Turbo, la fiche se relit en arrière-plan et se morphe, défilement
     *    gardé (même motif que le calendrier, #120) : ce que le geste change
     *    ailleurs sur la fiche (prochaines séances, « Ses plans », aperçu « déjà
     *    placé ») suit ;
     *  - sans JS, la redirection vise l'ancre de la section, que le navigateur
     *    sait suivre seul (Turbo, lui, perd le fragment d'une redirection).
     * Le message reste un flash ordinaire, rendu en toast en bas à droite comme
     * sur toute page (`base.html.twig`, #129) : en tête, il ne se lirait pas.
     *
     * @param 'success'|'error' $tone
     */
    private function backToSection(Request $request, User $athlete, string $section, string $tone, string $message): Response
    {
        $this->addFlash($tone, $message);

        if (TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('coach/stream/refresh.stream.html.twig');
        }

        return $this->redirect($this->generateUrl('app_coach_athlete', [
            'id' => $athlete->getId(),
            'tab' => AthleteTab::PROGRAM->value,
            '_fragment' => $section,
        ]));
    }

    /**
     * Notes privées du coach sur son athlète (#65), en édition en ligne. Même
     * contrat que les métadonnées (`inline-edit`) : champ `notes`, réponse = la
     * valeur persistée en texte brut.
     *
     * La garde est celle de la fiche, et elle suffit : la relation lue est celle
     * où l'utilisateur courant est le COACH. L'athlète n'a aucun chemin vers ce
     * champ, ni en lecture ni en écriture.
     */
    #[Route('/athlete/{id}/notes', name: 'app_coach_athlete_notes', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function notes(Request $request, #[MapEntity(id: 'id')] User $athlete): Response
    {
        $this->denyUnlessCoachOf($athlete);

        /** @var User $coach */
        $coach = $this->getUser();
        $payload = $request->getPayload();

        if (!$this->isCsrfTokenValid('coach_notes'.$athlete->getId(), $payload->getString('_token'))) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }
        if ('notes' !== $payload->getString('field')) {
            return new Response('', Response::HTTP_BAD_REQUEST);
        }

        $value = trim($payload->getString('value'));
        $this->acceptedRelation($coach, $athlete)->setCoachNotes('' === $value ? null : $value);
        $this->entityManager->flush();

        return new Response($value);
    }

    /**
     * Vers l'éditeur d'un contenu qu'on vient de créer pour l'athlète, sa fiche
     * comme retour. Sans titre saisi, l'éditeur ouvre le sien tout de suite
     * (`rename`), comme « Nouvelle séance » chez soi.
     */
    private function redirectToEditor(string $route, int $id, User $athlete, bool $rename): Response
    {
        return $this->redirectToRoute($route, [
            'id' => $id,
            'from' => BackTarget::token(BackTarget::ATHLETE_PROGRAM, (int) $athlete->getId()),
        ] + ($rename ? ['rename' => 1] : []));
    }

    /**
     * La relation acceptée coach → athlète. À n'appeler qu'après
     * `denyUnlessCoachOf()`, qui garantit qu'elle existe.
     */
    private function acceptedRelation(User $coach, User $athlete): Coaching
    {
        $coaching = $this->coachingRepository->findAcceptedRelation($coach, $athlete);
        if (null === $coaching) {
            throw $this->createAccessDeniedException('Tu n\'es pas le coach de cet athlète.');
        }

        return $coaching;
    }

    /**
     * Garde-fou commun : l'utilisateur courant doit être coach **accepté** de cet
     * athlète. ROLE_COACH seul ne donne accès à personne — il ouvre la porte de
     * /coach, pas celle d'un athlète donné.
     */
    private function denyUnlessCoachOf(User $athlete): void
    {
        /** @var User $user */
        $user = $this->getUser();

        if ($this->coachingResolver->isAcceptedCoachOf($user, $athlete)) {
            return;
        }

        // Ancien lien vers un athlète qu'il ne suit plus (#81) : la page d'erreur
        // le lui dit, au lieu de « ce contenu ne t'appartient pas ».
        if (CoachingStatus::ENDED === $this->coachingRepository->findRelation($user, $athlete)?->getStatus()) {
            throw new NoLongerCoachException();
        }

        throw $this->createAccessDeniedException('Tu n\'es pas le coach de cet athlète.');
    }

    private function denyUnlessCsrf(Request $request, string $tokenId): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }
    }
}
