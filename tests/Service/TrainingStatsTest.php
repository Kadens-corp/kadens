<?php

namespace App\Tests\Service;

use App\Entity\Block;
use App\Entity\Exercise;
use App\Entity\ImportedActivity;
use App\Entity\LoggedExercise;
use App\Entity\LoggedSet;
use App\Entity\PlanTemplate;
use App\Entity\PrescribedExercise;
use App\Entity\ScheduledWorkout;
use App\Entity\User;
use App\Entity\Workout;
use App\Enum\ActivitySource;
use App\Enum\ActivityType;
use App\Enum\BlockRole;
use App\Enum\PrescriptionType;
use App\Enum\ScheduledStatus;
use App\Enum\SetType;
use App\Enum\TargetArea;
use App\Enum\TargetRegion;
use App\Service\StatsPeriod;
use App\Service\TrainingHistory;
use App\Service\TrainingStats;
use App\Tests\PurgesDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Le moteur des statistiques d'entraînement.
 *
 * **Ce que ces tests protègent avant tout : la règle de provenance.** Le
 * tonnage vient du RÉALISÉ (séries loguées), les distances du PRESCRIT des
 * séances faites. Les deux sont volontairement distincts dans les fixtures — le
 * prescrit de salle est chargé plus lourd que le réalisé — pour qu'un jour où
 * quelqu'un rebrancherait le volume de salle sur `WorkoutMetrics`, le chiffre
 * change et le test tombe. C'est la seule façon de vérifier qu'on lit bien ce
 * qu'on prétend lire.
 *
 * Le reste vérifie que la fenêtre BORNE réellement : une séance hors fenêtre ne
 * doit apparaître dans aucun agrégat, et le passé antérieur doit rester
 * visible pour juger un record.
 */
final class TrainingStatsTest extends KernelTestCase
{
    use PurgesDatabase;

    private EntityManagerInterface $em;
    private TrainingStats $stats;
    private User $user;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->stats = static::getContainer()->get(TrainingStats::class);

        $this->purgeDatabase($this->em);
        $this->user = (new User())->setEmail('athlete@example.com')->setPassword('x');
        $this->em->persist($this->user);
        $this->em->flush();

        $this->seed();
    }

    /**
     * Le cœur de la règle : le tonnage de salle est celui qui a été SOULEVÉ, pas
     * celui qui avait été écrit. Le prescrit vaut 3×8×80 = 1920 kg, le réalisé
     * 2×8×100 = 1600 kg (l'échauffement est hors volume). C'est 1600 qu'on doit
     * lire, sinon on affiche une intention pour un fait.
     */
    public function testGymVolumeComesFromTheLogNotFromThePrescription(): void
    {
        $gym = $this->stats->over($this->user, StatsPeriod::month(2026, 7))['volume']['gym'];

        self::assertSame(1600.0, $gym['tonnageKg']);
        self::assertSame(2, $gym['workingSets'], "L'échauffement n'est pas du volume de travail.");
        self::assertSame(1, $gym['sessions']);
    }

    /**
     * Le pendant : sans activité importée, l'endurance se lit sur le prescrit,
     * parce qu'elle ne se saisit jamais (règle du projet). Lui appliquer la règle
     * du réalisé la ferait simplement disparaître de la page.
     */
    public function testEnduranceVolumeComesFromThePrescriptionOfDoneSessions(): void
    {
        $volume = $this->stats->over($this->user, StatsPeriod::month(2026, 7))['volume'];

        self::assertSame(5000, $volume['running']['meters']);
        self::assertSame(1500, $volume['running']['seconds']);
        self::assertSame(1, $volume['running']['sessions']);
        self::assertSame('5 km', $volume['running']['distanceLabel']);
    }

    /**
     * Avec une activité importée rattachée, c'est le RÉEL qui compte : 6,23 km en
     * 30 min courus, pas les 5 km en 25 min prescrits. Distance et durée sont
     * remplacées ensemble, jamais l'une sans l'autre.
     */
    public function testImportedActivityReplacesThePrescribedEnduranceOfItsSession(): void
    {
        $outing = $this->em->getRepository(ScheduledWorkout::class)->findOneBy(['scheduledDate' => new \DateTimeImmutable('2026-07-20')]);

        $activity = (new ImportedActivity($this->user, ActivitySource::INTERVALS, 'i1001', 'Run', new \DateTimeImmutable('2026-07-20 07:00'), new \DateTimeImmutable('2026-07-20')))
            ->setActivity(ActivityType::RUNNING)
            ->setDistanceMeters(6230)
            ->setMovingSeconds(1800)
            ->setScheduledWorkout($outing);
        $this->em->persist($activity);
        $this->em->flush();

        $running = $this->stats->over($this->user, StatsPeriod::month(2026, 7))['volume']['running'];

        self::assertSame(6230, $running['meters']);
        self::assertSame(1800, $running['seconds']);
        self::assertSame(1, $running['sessions'], 'Le réel remplace le prescrit, il ne s\'y ajoute pas.');
    }

    /**
     * Une sortie prescrite en DURÉE n'a pas de distance saisie. Avec une allure,
     * la distance s'en déduit (45 min à 5:00/km = 9 km) et entre au total, dite
     * estimée ; avant, elle pesait zéro et la sortie disparaissait des kilomètres.
     */
    public function testDurationPrescribedOutingCountsItsDistanceDerivedFromPace(): void
    {
        $this->scheduleOuting('2026-07-27', PrescriptionType::DURATION, null, 2700, 300);

        $running = $this->stats->over($this->user, StatsPeriod::month(2026, 7))['volume']['running'];

        self::assertSame(14000, $running['meters']);
        self::assertSame(9000, $running['derivedMeters']);
        self::assertSame(4200, $running['seconds']);
        self::assertSame(2, $running['sessions']);
        self::assertSame('≈ 14 km', $running['distanceLabel']);
    }

    /**
     * Sans allure, rien ne se déduit : la sortie garde sa durée et n'a pas de
     * distance — pas de « 0 m », qui se lirait « rien couru ».
     */
    public function testDurationWithoutPaceKeepsTheDurationAndNoDistance(): void
    {
        $this->scheduleOuting('2026-08-03', PrescriptionType::DURATION, null, 2700, null);

        $running = $this->stats->over($this->user, StatsPeriod::month(2026, 8))['volume']['running'];

        self::assertSame(0, $running['meters']);
        self::assertNull($running['distanceLabel']);
        self::assertSame(2700, $running['seconds']);
        self::assertNotNull($running['durationLabel']);
        self::assertSame(1, $running['sessions']);
    }

    /**
     * Le pendant : une sortie prescrite en distance avec allure a une durée
     * déduite, elle aussi marquée estimée.
     */
    public function testDistancePrescribedOutingCountsItsDurationDerivedFromPace(): void
    {
        $this->scheduleOuting('2026-08-05', PrescriptionType::DISTANCE_PACE, 10000, null, 300);

        $running = $this->stats->over($this->user, StatsPeriod::month(2026, 8))['volume']['running'];

        self::assertSame(3000, $running['seconds']);
        self::assertSame(3000, $running['derivedSeconds']);
        self::assertSame('10 km', $running['distanceLabel']);
        self::assertStringStartsWith('≈ ', (string) $running['durationLabel']);
    }

    /**
     * Le réel importé ne déduit rien : il porte distance et durée mesurées, et
     * remplace la part estimée du prescrit au lieu de s'y ajouter.
     */
    public function testImportedActivityReplacesTheDerivedPrescription(): void
    {
        $outing = $this->scheduleOuting('2026-08-10', PrescriptionType::DURATION, null, 2700, 300);
        $activity = (new ImportedActivity($this->user, ActivitySource::INTERVALS, 'i1003', 'Run', new \DateTimeImmutable('2026-08-10 07:00'), new \DateTimeImmutable('2026-08-10')))
            ->setActivity(ActivityType::RUNNING)
            ->setDistanceMeters(8700)
            ->setMovingSeconds(2650)
            ->setScheduledWorkout($outing);
        $this->em->persist($activity);
        $this->em->flush();

        $running = $this->stats->over($this->user, StatsPeriod::month(2026, 8))['volume']['running'];

        self::assertSame(8700, $running['meters']);
        self::assertSame(0, $running['derivedMeters']);
        self::assertSame('8,7 km', $running['distanceLabel']);
    }

    /**
     * Une activité importée mais NON rattachée ne compte nulle part : sans séance,
     * elle n'a ni statut ni place dans la fenêtre des séances faites.
     */
    public function testUnattachedImportedActivityCountsNowhere(): void
    {
        $activity = (new ImportedActivity($this->user, ActivitySource::INTERVALS, 'i1002', 'Run', new \DateTimeImmutable('2026-07-21 07:00'), new \DateTimeImmutable('2026-07-21')))
            ->setActivity(ActivityType::RUNNING)
            ->setDistanceMeters(10000)
            ->setMovingSeconds(3000);
        $this->em->persist($activity);
        $this->em->flush();

        $running = $this->stats->over($this->user, StatsPeriod::month(2026, 7))['volume']['running'];

        self::assertSame(5000, $running['meters']);
    }

    /**
     * Une séance SANS prescrit (historique importé, source supprimée) se range
     * dans la répartition par son réalisé : sans ça, des centaines de séances de
     * salle importées ne comptaient nulle part. Le réalisé ne fait que combler :
     * la sortie course où l'on aurait logué du développé couché reste une course.
     */
    public function testSessionWithoutPrescriptionIsCountedByItsLog(): void
    {
        $bench = $this->em->getRepository(Exercise::class)->findOneBy(['name' => 'Développé couché']);
        $outing = $this->em->getRepository(ScheduledWorkout::class)->findOneBy(['scheduledDate' => new \DateTimeImmutable('2026-07-20')]);
        self::assertNotNull($outing);

        $free = (new ScheduledWorkout())
            ->setOwner($this->user)
            ->setTitle('Séance importée')
            ->setScheduledDate(new \DateTimeImmutable('2026-07-18'))
            ->setStatus(ScheduledStatus::DONE);
        $free->addLoggedExercise(
            (new LoggedExercise())->setExerciseName('Développé couché')->setExercise($bench)->setPosition(0)
                ->addLoggedSet((new LoggedSet())->setPosition(0)->setSetType(SetType::NORMAL)->setReps(5)->setWeightKg(90.0)),
        );
        $this->em->persist($free);

        $outing->addLoggedExercise(
            (new LoggedExercise())->setExerciseName('Développé couché')->setExercise($bench)->setPosition(0),
        );
        $this->em->flush();

        $counts = [];
        foreach ($this->stats->over($this->user, StatsPeriod::month(2026, 7))['activityCounts'] as $row) {
            $counts[$row['activity']->value] = $row['sessions'];
        }

        self::assertSame(['gym' => 2, 'running' => 1], $counts);
    }

    /**
     * Le cas du ticket #62 : une séance de salle avec un échauffement au rameur
     * porte deux activités, et elle comptait dans chacune. L'accueil annonçait
     * « 2 séances faites » pour une seule. Elle compte UNE fois, sous son
     * activité dominante — celle de son aplat de couleur.
     */
    public function testASessionWithTwoActivitiesCountsOnceUnderItsDominantOne(): void
    {
        $bench = $this->em->getRepository(Exercise::class)->findOneBy(['name' => 'Développé couché']);
        self::assertNotNull($bench);
        $rower = (new Exercise())->setOwner($this->user)->setName('Rameur')->setActivity(ActivityType::OTHER);
        $this->em->persist($rower);

        $workout = $this->gymWorkout($bench, 'Haut du corps + rameur');
        $block = $workout->getBlocks()->first();
        self::assertNotFalse($block);
        $block->addPrescribedExercise(
            (new PrescribedExercise())->setExercise($rower)->setPosition(1)
                ->setPrescriptionType(PrescriptionType::DURATION)->setDurationSeconds(600),
        );
        $block->addPrescribedExercise(
            (new PrescribedExercise())->setExercise($bench)->setPosition(2)
                ->setPrescriptionType(PrescriptionType::SETS_REPS)->setSets(3)->setReps(10)->setWeightKg(60.0),
        );
        $this->schedule($workout, '2026-09-08', ScheduledStatus::DONE);
        $this->em->flush();

        $stats = $this->stats->over($this->user, StatsPeriod::month(2026, 9));

        self::assertSame(
            [['activity' => ActivityType::GYM, 'sessions' => 1]],
            $stats['activityCounts'],
            'Deux exercices de salle contre un de rameur : une séance de salle, une seule.',
        );
        self::assertSame(1, array_sum(array_column($stats['activityCounts'], 'sessions')));
        self::assertSame(1, $stats['adherence']['done']);
    }

    /**
     * Toute séance faite entre dans la répartition, même celle dont rien ne dit
     * la nature (séance libre restée vide) : elle tombe sous `activity: null`.
     * Sans elle, le total « par activité » de l'accueil ne vaudrait plus le
     * nombre de séances faites de la carte d'observance juste à côté.
     */
    public function testTheBreakdownAddsUpToTheDoneSessions(): void
    {
        $empty = (new ScheduledWorkout())
            ->setOwner($this->user)
            ->setTitle('Séance libre')
            ->setScheduledDate(new \DateTimeImmutable('2026-07-28'))
            ->setStatus(ScheduledStatus::DONE);
        $this->em->persist($empty);
        $this->em->flush();

        $stats = $this->stats->over($this->user, StatsPeriod::month(2026, 7));

        self::assertSame(
            [
                ['activity' => ActivityType::GYM, 'sessions' => 1],
                ['activity' => ActivityType::RUNNING, 'sessions' => 1],
                ['activity' => null, 'sessions' => 1],
            ],
            $stats['activityCounts'],
        );
        self::assertSame($stats['adherence']['done'], array_sum(array_column($stats['activityCounts'], 'sessions')));
    }

    /**
     * Une séance libre que seule son activité importée décrit (la reprise
     * Intervals) se range sous cette activité, et la fenêtre la borne comme le
     * reste : hors du mois, elle ne compte pas.
     */
    public function testAFreeSessionTakesItsNatureFromItsImportedActivity(): void
    {
        $free = (new ScheduledWorkout())
            ->setOwner($this->user)
            ->setTitle('Vélo du dimanche')
            ->setScheduledDate(new \DateTimeImmutable('2026-08-02'))
            ->setStatus(ScheduledStatus::DONE);
        $this->em->persist($free);
        $ride = (new ImportedActivity($this->user, ActivitySource::INTERVALS, 'i2001', 'Ride', new \DateTimeImmutable('2026-08-02 09:00'), new \DateTimeImmutable('2026-08-02')))
            ->setActivity(ActivityType::CYCLING)
            ->setDistanceMeters(40000)
            ->setMovingSeconds(5400)
            ->setScheduledWorkout($free);
        $this->em->persist($ride);
        $this->em->flush();

        self::assertSame(
            [['activity' => ActivityType::CYCLING, 'sessions' => 1]],
            $this->stats->over($this->user, StatsPeriod::month(2026, 8))['activityCounts'],
        );
        self::assertNotContains(
            ActivityType::CYCLING,
            array_column($this->stats->over($this->user, StatsPeriod::month(2026, 7))['activityCounts'], 'activity'),
        );
    }

    /**
     * Les statistiques et l'historique répondent à la même question, « de
     * quelle nature sont mes séances », par la même règle (`SessionNature`).
     * Sur toute la profondeur, leurs répartitions sont identiques : avant #62,
     * l'une comptait une séance dans chacune de ses activités, l'autre une fois.
     */
    public function testAllTimeBreakdownMatchesTheHistoryPage(): void
    {
        $bench = $this->em->getRepository(Exercise::class)->findOneBy(['name' => 'Développé couché']);
        $run = $this->em->getRepository(Exercise::class)->findOneBy(['name' => 'Footing']);
        self::assertNotNull($bench);
        self::assertNotNull($run);

        // Une séance mixte : un exercice de chaque, l'enum départage (la salle).
        $mixed = $this->gymWorkout($bench, 'Brique');
        $block = $mixed->getBlocks()->first();
        self::assertNotFalse($block);
        $block->addPrescribedExercise(
            (new PrescribedExercise())->setExercise($run)->setPosition(1)
                ->setPrescriptionType(PrescriptionType::DISTANCE_PACE)->setDistanceMeters(3000),
        );
        $this->schedule($mixed, '2026-07-05', ScheduledStatus::DONE);
        $this->em->flush();

        $now = new \DateTimeImmutable('2026-12-31');
        $history = static::getContainer()->get(TrainingHistory::class);

        self::assertSame(
            $history->calendar($this->user, $now)['totals']['byActivity'],
            $this->stats->over($this->user, StatsPeriod::allTime($now))['activityCounts'],
        );
    }

    /**
     * Une séance cochée « faite » sans aucune série loguée compte en assiduité
     * et en régularité, et ne porte pas de tonnage. C'est exact, pas cassé :
     * elle a bien eu lieu, on ne sait simplement pas ce qu'elle pesait.
     */
    public function testASessionWithoutLogStillCountsAsDone(): void
    {
        $stats = $this->stats->over($this->user, StatsPeriod::month(2026, 7));

        // Deux faites (la salle loguée, la sortie course), une manquée, une prévue.
        self::assertSame(2, $stats['adherence']['done']);
        self::assertSame(1, $stats['adherence']['missed']);
        self::assertSame(1, $stats['adherence']['planned']);
        // L'observance porte sur les séances ÉCHUES : 2 sur 3, pas 2 sur 4.
        self::assertEqualsWithDelta(2 / 3, $stats['adherence']['adherence'], 0.0001);

        self::assertSame(2, $stats['regularity']['sessions']);
        self::assertSame(2, $stats['regularity']['activeDays']);
    }

    /** La fenêtre borne : la séance de juin n'entre dans aucun agrégat de juillet. */
    public function testTheWindowExcludesWhatFallsOutsideIt(): void
    {
        $july = $this->stats->over($this->user, StatsPeriod::month(2026, 7));
        $allTime = $this->stats->over($this->user, StatsPeriod::allTime(new \DateTimeImmutable('2026-08-06')));

        self::assertSame(1600.0, $july['volume']['gym']['tonnageKg']);
        // Juin ajoute 5×90 = 450 kg.
        self::assertSame(2050.0, $allTime['volume']['gym']['tonnageKg']);
        self::assertSame(3, $allTime['adherence']['done']);
    }

    /**
     * Un record est un fait relatif à un passé, et ce passé vit HORS de la
     * fenêtre. Juin a chargé 90 kg, juillet 100 : c'est un record de +10, même
     * si juin n'apparaît nulle part ailleurs dans les chiffres de juillet.
     */
    public function testANewRecordIsJudgedAgainstWhatPrecedesTheWindow(): void
    {
        $records = $this->stats->over($this->user, StatsPeriod::month(2026, 7))['records'];

        self::assertTrue($records['comparable']);
        self::assertSame('Développé couché', $records['top'][0]['name']);
        self::assertSame(100.0, $records['top'][0]['weightKg']);

        self::assertCount(1, $records['new']);
        self::assertSame(90.0, $records['new'][0]['previousKg']);
        self::assertSame(10.0, $records['new'][0]['gainKg']);
    }

    /**
     * « Depuis le début » n'a pas de passé antérieur : tous ses maximums sont
     * des records par construction. On le déclare non comparable plutôt que
     * d'afficher une liste de faux exploits.
     */
    public function testAllTimeHasNoNewRecords(): void
    {
        $records = $this->stats->over($this->user, StatsPeriod::allTime(new \DateTimeImmutable('2026-08-06')))['records'];

        self::assertFalse($records['comparable']);
        self::assertSame([], $records['new']);
        self::assertNotEmpty($records['top'], 'Le classement des charges, lui, reste.');
    }

    /**
     * Une série cochée sans aucune valeur ne mesure rien : elle n'entre ni dans
     * le décompte de séries, ni dans la moyenne par séance, ni dans le
     * classement des charges — la barre était pourtant à 140 kg dans la
     * fixture, ce qui en ferait un record si le filtre lâchait. Le SQL des
     * agrégats et `LoggedSet::countsAsWorking()` disent bien la même chose.
     */
    public function testUnmeasuredSetIsExcludedFromEveryGymFigure(): void
    {
        $stats = $this->stats->over($this->user, StatsPeriod::month(2026, 7));
        $gym = $stats['volume']['gym'];

        self::assertSame(2, $gym['workingSets']);
        self::assertSame(1600.0, $gym['tonnageKg']);
        self::assertSame(2.0, $gym['perSessionSets']);
        self::assertSame(100.0, $stats['records']['top'][0]['weightKg'], 'Une barre chargée mais non soulevée n\'est pas une performance.');
    }

    /**
     * Régression : `LoggedExercise.exerciseName` est un instantané, pas une
     * identité. Renommer un exercice fait coexister deux noms figés pour un
     * même `exercise_id` ; l'agrégat groupait dessus et rendait deux lignes,
     * que l'affichage résolvait ensuite au même libellé vivant — d'où « Squat à
     * la barre » deux fois, avec deux maximums, au classement des charges comme
     * aux nouveaux records.
     *
     * Ici : 2 séries à 100 kg sous l'ancien nom, 2 à 110 sous le nouveau. Une
     * seule ligne, 4 séries, 2 séances, et le max des deux.
     */
    public function testRenamingAnExerciseDoesNotSplitItsRecordLine(): void
    {
        $bench = $this->em->getRepository(Exercise::class)->findOneBy(['name' => 'Développé couché']);
        self::assertNotNull($bench);

        $this->schedule(
            $this->gymWorkout($bench, 'Haut du corps (après renommage)'),
            '2026-07-28',
            ScheduledStatus::DONE,
            [
                [SetType::NORMAL, 6, 110.0],
                [SetType::NORMAL, 6, 110.0],
            ],
            null,
            'Développé couché à la barre',
        );
        $this->em->flush();

        $records = $this->stats->over($this->user, StatsPeriod::month(2026, 7))['records'];

        self::assertCount(1, $records['top'], "Un exercice renommé reste un exercice.");
        self::assertSame('Développé couché', $records['top'][0]['name']);
        self::assertSame(110.0, $records['top'][0]['weightKg']);
        self::assertSame(4, $records['top'][0]['workingSets']);
        self::assertSame(2, $records['top'][0]['sessions']);
        self::assertCount(1, $records['new'], 'Un record par exercice, pas un par nom porté.');
    }

    /**
     * La ventilation par région se lit sur les zones de la DÉFINITION en
     * bibliothèque, croisées avec les séries réellement loguées. L'échauffement
     * en est exclu comme partout, la série non chiffrée aussi.
     */
    public function testRegionBreakdownUsesLoggedWorkingSets(): void
    {
        $regions = $this->stats->over($this->user, StatsPeriod::month(2026, 7))['regions'];

        self::assertCount(1, $regions);
        self::assertSame(TargetRegion::UPPER_BODY, $regions[0]['region']);
        self::assertSame(2.0, $regions[0]['sets']);
    }

    /** L'observance se ventile par plan, le « hors plan » compris. */
    public function testAdherenceIsBrokenDownByPlan(): void
    {
        $plans = $this->stats->over($this->user, StatsPeriod::month(2026, 7))['plans'];

        $titles = array_column($plans, 'planTitle');
        self::assertContains('Bloc force', $titles);
        self::assertContains('Hors plan', $titles);

        $bloc = $plans[array_search('Bloc force', $titles, true)];
        self::assertSame(1, $bloc['done']);
        self::assertSame(1, $bloc['missed']);
    }

    /**
     * La rampe garde ses trous : un mois se trace semaine par semaine, y compris
     * les semaines vides. Les supprimer collerait deux semaines distantes l'une
     * à côté de l'autre.
     */
    public function testProgressionKeepsEmptyBuckets(): void
    {
        $prog = $this->stats->over($this->user, StatsPeriod::month(2026, 7))['progression'];

        self::assertSame('week', $prog['granularity']);
        // Juillet 2026 touche cinq semaines ISO (du lundi 29/06 au 31/07).
        self::assertCount(5, $prog['points']);
        self::assertTrue($prog['hasVolume']);

        $withVolume = array_filter($prog['points'], static fn (array $p): bool => $p['tonnageHeightPct'] > 0);
        self::assertCount(1, $withVolume, 'Une seule semaine porte du volume ; les autres restent tracées à zéro.');
    }

    /**
     * La rampe d'endurance garde les semaines vides, comme celle de la salle, et
     * se trace en DURÉE : la sortie du 20/07 pèse ses 25 minutes, dans la
     * semaine 30 seulement.
     */
    public function testEnduranceRampKeepsEmptyBucketsAndStacksDurationBySport(): void
    {
        $prog = $this->stats->over($this->user, StatsPeriod::month(2026, 7))['endurance']['progression'];

        self::assertSame('week', $prog['granularity']);
        self::assertCount(5, $prog['points']);
        self::assertTrue($prog['hasVolume']);
        self::assertSame([ActivityType::RUNNING], $prog['sports']);

        $withVolume = array_values(array_filter($prog['points'], static fn (array $p): bool => $p['heightPct'] > 0));
        self::assertCount(1, $withVolume);
        self::assertSame('S30', $withVolume[0]['short']);
        self::assertSame(1500, $withVolume[0]['seconds']);
        self::assertSame(ActivityType::RUNNING, $withVolume[0]['segments'][0]['activity']);
        self::assertSame(5000, $withVolume[0]['segments'][0]['meters']);
    }

    /**
     * L'onglet Endurance lit le réel rattaché, et seulement lui : allure, D+ et
     * zones viennent de la sortie importée du 20/07. Celle du 21/07, sans séance,
     * ne compte nulle part — mais la couverture la signale, sinon le total plus
     * bas que prévu ne s'expliquerait pas.
     */
    public function testTheEnduranceTabReadsOnlyTheAttachedReal(): void
    {
        $outing = $this->em->getRepository(ScheduledWorkout::class)->findOneBy(['scheduledDate' => new \DateTimeImmutable('2026-07-20')]);

        $this->em->persist((new ImportedActivity($this->user, ActivitySource::INTERVALS, 'i2001', 'Run', new \DateTimeImmutable('2026-07-20 07:00'), new \DateTimeImmutable('2026-07-20')))
            ->setActivity(ActivityType::RUNNING)
            ->setDistanceMeters(6000)
            ->setMovingSeconds(1800)
            ->setElevationGainMeters(85)
            ->setHrZoneSeconds([300, 1200, 300, 0, 0])
            ->setScheduledWorkout($outing));
        $this->em->persist((new ImportedActivity($this->user, ActivitySource::INTERVALS, 'i2002', 'Run', new \DateTimeImmutable('2026-07-21 07:00'), new \DateTimeImmutable('2026-07-21')))
            ->setActivity(ActivityType::RUNNING)
            ->setDistanceMeters(21100)
            ->setMovingSeconds(7200)
            ->setElevationGainMeters(400));
        $this->em->flush();

        $endurance = $this->stats->over($this->user, StatsPeriod::month(2026, 7))['endurance'];

        self::assertSame(['sessions' => 1, 'withActivity' => 1, 'unattached' => 1], $endurance['coverage']);
        self::assertSame(1, $endurance['summary']['running']['outings']);
        self::assertSame('5:00/km', $endurance['summary']['running']['paceLabel']);
        self::assertSame('85 m', $endurance['summary']['running']['elevationLabel']);
        self::assertNotNull($endurance['zones']);
        self::assertSame(1, $endurance['zones']['outings']);
        self::assertSame(83, $endurance['zones']['easyPercent']);
        // Le semi non rattaché n'est pas le record de la période.
        self::assertSame('6 km', $endurance['records'][0]['value']);
    }

    /**
     * Prévu contre réel : 5 km en 25 min prescrits, 6 km en 30 min courus. Les
     * deux grandeurs étaient prescrites, les deux se comparent.
     */
    public function testEnduranceComparisonPairsThePrescriptionWithTheReal(): void
    {
        $outing = $this->em->getRepository(ScheduledWorkout::class)->findOneBy(['scheduledDate' => new \DateTimeImmutable('2026-07-20')]);

        $this->em->persist((new ImportedActivity($this->user, ActivitySource::INTERVALS, 'i2003', 'Run', new \DateTimeImmutable('2026-07-20 07:00'), new \DateTimeImmutable('2026-07-20')))
            ->setActivity(ActivityType::RUNNING)
            ->setDistanceMeters(6000)
            ->setMovingSeconds(1800)
            ->setScheduledWorkout($outing));
        $this->em->flush();

        $comparison = $this->stats->over($this->user, StatsPeriod::month(2026, 7))['endurance']['comparison'];

        self::assertCount(1, $comparison);
        self::assertSame(ActivityType::RUNNING, $comparison[0]['activity']);
        self::assertNotNull($comparison[0]['distance']);
        self::assertSame('+1 km', $comparison[0]['distance']['delta']);
        self::assertSame(20, $comparison[0]['distance']['percent']);
        self::assertNotNull($comparison[0]['duration']);
        self::assertSame('+5:00', $comparison[0]['duration']['delta']);
    }

    /** Sans import, la sortie compte sur son prescrit, et la couverture le dit. */
    public function testCoverageCountsOutingsReadOnThePrescription(): void
    {
        $endurance = $this->stats->over($this->user, StatsPeriod::month(2026, 7))['endurance'];

        self::assertSame(['sessions' => 1, 'withActivity' => 0, 'unattached' => 0], $endurance['coverage']);
        self::assertSame([], $endurance['summary']);
        self::assertNull($endurance['zones']);
        self::assertSame([], $endurance['comparison']);
    }

    /** Les mois du sélecteur couvrent tout l'historique, mois vides compris. */
    /**
     * Régression : les semaines se comparent par leur VALEUR, jamais par
     * identité d'instance. `modify()` rend un nouvel objet, donc un `===` sur
     * deux `DateTimeImmutable` est toujours faux et toute série retombait à 1,
     * même avec un historique de plusieurs semaines d'affilée.
     *
     * L'historique porte trois semaines faites : W24 (juin), puis W29 et W30
     * qui se suivent. Le record est donc de deux, pas d'une.
     */
    /**
     * Le ressenti : deux axes indépendants, la montre en repli de Kadens, des
     * barres à l'échelle absolue, et un taux qui compte aussi les séances non
     * notées — elles sont le dénominateur qui dit si la moyenne se lit.
     */
    public function testTheFeelingTabAveragesEachAxisOnItsOwn(): void
    {
        $exercise = (new Exercise())->setOwner($this->user)->setName('Tirage')->setActivity(ActivityType::GYM);
        $this->em->persist($exercise);
        $workout = $this->gymWorkout($exercise, 'Dos');

        $this->schedule($workout, '2026-07-06', ScheduledStatus::DONE)->setFeeling(4)->setSessionRpe(6);
        $this->schedule($workout, '2026-07-08', ScheduledStatus::DONE)->setFeeling(2);
        $watch = $this->schedule($workout, '2026-07-21', ScheduledStatus::DONE);
        $this->em->persist((new ImportedActivity($this->user, ActivitySource::INTERVALS, 'i-feel', 'Run', new \DateTimeImmutable('2026-07-21'), new \DateTimeImmutable('2026-07-21')))
            ->setScheduledWorkout($watch)
            ->setSessionRpe(9));
        // Notée mais pas faite : hors de tout chiffre.
        $this->schedule($workout, '2026-07-22', ScheduledStatus::PLANNED)->setFeeling(1);
        $this->em->flush();

        $feel = $this->stats->over($this->user, StatsPeriod::month(2026, 7))['feeling'];

        self::assertSame(3, $feel['rated']);
        self::assertGreaterThan($feel['rated'], $feel['done'], 'Les séances faites non notées comptent au dénominateur.');
        self::assertSame(3.0, $feel['feeling']);
        self::assertSame('Normal', $feel['feelingLabel']);
        self::assertSame(7.5, $feel['sessionRpe'], 'La note de la montre entre dans la moyenne de difficulté.');

        $byWeek = array_column($feel['points'], null, 'short');
        self::assertCount(5, $feel['points'], 'Mêmes seaux que les autres rampes, semaines vides comprises.');
        self::assertSame(3.0, $byWeek['S28']['feeling']);
        self::assertSame(60, $byWeek['S28']['feelingHeightPct'], 'Échelle absolue : 3 sur 5, pas le maximum de la fenêtre.');
        self::assertSame(90, $byWeek['S30']['rpeHeightPct']);
        self::assertNull($byWeek['S30']['feeling']);

        $levels = array_column(array_map(static fn (array $d): array => ['k' => $d['level']->value, 'n' => $d['sessions']], $feel['distribution']), 'n', 'k');
        self::assertSame([5 => 0, 4 => 1, 3 => 0, 2 => 1, 1 => 0], $levels);
    }

    public function testConsecutiveWeeksAreCountedAsAStreak(): void
    {
        $regularity = $this->stats->over(
            $this->user,
            StatsPeriod::allTime(new \DateTimeImmutable('2026-08-06')),
        )['regularity'];

        self::assertSame(2, $regularity['bestStreak']);
        // Fin de fenêtre au 6 août : la dernière séance date de deux semaines
        // pleines, au-delà de la tolérance. La série est bien interrompue.
        self::assertSame(0, $regularity['currentStreak']);
    }

    /**
     * L'autre moitié de la même règle : lue dans la foulée, la série court
     * jusqu'à la fenêtre. Fin au 27 juillet, dernière séance le 20 : la semaine
     * courante vide est tolérée, et la suite W29→W30 tient.
     */
    public function testCurrentStreakToleratesAnEmptyCurrentWeek(): void
    {
        $regularity = $this->stats->over(
            $this->user,
            StatsPeriod::allTime(new \DateTimeImmutable('2026-07-27')),
        )['regularity'];

        self::assertSame(2, $regularity['currentStreak']);
    }

    public function testAvailableMonthsSpanTheWholeHistoryMostRecentFirst(): void
    {
        $months = $this->stats->availableMonths($this->user, new \DateTimeImmutable('2026-08-06'));

        self::assertSame(['2026-08', '2026-07', '2026-06'], array_column($months, 'value'));
        self::assertSame('août 2026', $months[0]['label']);
    }

    /**
     * #119 : une séance posée en avance ne fait pas entrer son mois dans la
     * liste. Il s'y plaçait en tête, donc en option affichée par défaut, et le
     * sélecteur montrait décembre en novembre.
     */
    public function testAvailableMonthsStopAtTheCurrentMonthEvenWithPlannedSessionsAhead(): void
    {
        $this->scheduleFree('2026-10-15', ScheduledStatus::PLANNED);
        $this->em->flush();

        $months = $this->stats->availableMonths($this->user, new \DateTimeImmutable('2026-08-06'));

        self::assertSame('2026-08', $months[0]['value'], 'Le mois courant ouvre la liste, pas octobre.');
        self::assertNotContains('2026-10', array_column($months, 'value'));
    }

    /**
     * Les années révolues seulement : l'année en cours a sa fenêtre cliquable
     * (« Cette année »). Une année creuse entre deux années actives reste.
     */
    public function testAvailableYearsListPastYearsOnlyMostRecentFirst(): void
    {
        // Le seed ne couvre que 2026 : aucune année révolue.
        $before = $this->stats->availableYears($this->user, new \DateTimeImmutable('2026-08-06'));
        self::assertSame([], $before);

        $this->scheduleFree('2024-03-12', ScheduledStatus::DONE);
        $this->em->flush();

        $years = $this->stats->availableYears($this->user, new \DateTimeImmutable('2026-08-06'));

        self::assertSame(['2025', '2024'], array_column($years, 'value'));
    }

    /**
     * Une année passée se lit par mois, sur ses douze mois : la rampe ne
     * s'arrête pas au dernier mois actif.
     */
    public function testAPastYearIsReadMonthByMonthOverTwelveMonths(): void
    {
        $this->scheduleFree('2025-03-12', ScheduledStatus::DONE);
        $this->em->flush();

        $stats = $this->stats->over($this->user, StatsPeriod::year(2025));

        self::assertSame(1, $stats['regularity']['sessions']);
        self::assertSame('month', $stats['progression']['granularity']);
        self::assertCount(12, $stats['progression']['points']);
    }

    // ------------------------------------------------------------- fixtures

    /**
     * Un historique volontairement hétérogène : de la salle loguée, de la
     * course qui ne l'est pas, une séance manquée, une à venir, et un passé
     * antérieur à la fenêtre pour donner un record à battre.
     */
    private function seed(): void
    {
        $bench = (new Exercise())
            ->setOwner($this->user)
            ->setName('Développé couché')
            ->setActivity(ActivityType::GYM)
            ->setTargetAreas([TargetArea::CHEST]);
        $this->em->persist($bench);

        $run = (new Exercise())
            ->setOwner($this->user)
            ->setName('Footing')
            ->setActivity(ActivityType::RUNNING);
        $this->em->persist($run);

        $plan = (new PlanTemplate())
            ->setOwner($this->user)
            ->setTitle('Bloc force')
            ->setSlug('bloc-force-'.bin2hex(random_bytes(4)))
            ->setDurationWeeks(4);
        $this->em->persist($plan);

        // --- Juin : le passé antérieur à la fenêtre. 5 × 90 kg = 450 kg.
        $june = $this->gymWorkout($bench, 'Haut du corps (juin)');
        $this->schedule($june, '2026-06-10', ScheduledStatus::DONE, [
            [SetType::NORMAL, 5, 90.0],
        ]);

        // --- Juillet, salle : prescrit 3×8×80 (1920 kg), réalisé 2×8×100
        //     (1600 kg) plus un échauffement qui ne compte pas. Les deux
        //     chiffres DOIVENT différer, c'est tout l'objet du test.
        //     La quatrième série est cochée sans aucune valeur, la barre chargée
        //     à 140 : elle ne doit RIEN peser nulle part, pas même en record.
        $july = $this->gymWorkout($bench, 'Haut du corps');
        $this->schedule($july, '2026-07-15', ScheduledStatus::DONE, [
            [SetType::WARMUP, 10, 40.0],
            [SetType::NORMAL, 8, 100.0],
            [SetType::NORMAL, 8, 100.0],
            [SetType::NORMAL, null, 140.0],
        ], $plan);

        // --- Juillet, course : faite, jamais loguée. 5 km en 25 min.
        $outing = (new Workout())
            ->setOwner($this->user)
            ->setTitle('Footing tranquille')
            ->setSlug('footing-'.bin2hex(random_bytes(4)));
        $block = (new Block())->setRole(BlockRole::MAIN)->setRounds(1)->setPosition(0);
        $block->addPrescribedExercise(
            (new PrescribedExercise())
                ->setExercise($run)
                ->setPosition(0)
                ->setPrescriptionType(PrescriptionType::DISTANCE_PACE)
                ->setDistanceMeters(5000)
                ->setDurationSeconds(1500),
        );
        $outing->addBlock($block);
        $this->em->persist($outing);
        $this->em->persist($block);
        $this->schedule($outing, '2026-07-20', ScheduledStatus::DONE);

        // --- Une manquée et une à venir : l'observance a besoin des trois états.
        $this->schedule($july, '2026-07-22', ScheduledStatus::MISSED, [], $plan);
        $this->schedule($july, '2026-07-25', ScheduledStatus::PLANNED);

        $this->em->flush();
    }

    /** Une sortie de course faite, prescrite au choix en distance ou en durée. */
    private function scheduleOuting(string $date, PrescriptionType $type, ?int $meters, ?int $seconds, ?int $pace): ScheduledWorkout
    {
        $run = $this->em->getRepository(Exercise::class)->findOneBy(['name' => 'Footing']);

        $workout = (new Workout())
            ->setOwner($this->user)
            ->setTitle('Sortie')
            ->setSlug('sortie-'.bin2hex(random_bytes(4)));
        $block = (new Block())->setRole(BlockRole::MAIN)->setRounds(1)->setPosition(0);
        $block->addPrescribedExercise(
            (new PrescribedExercise())
                ->setExercise($run)
                ->setPosition(0)
                ->setPrescriptionType($type)
                ->setDistanceMeters($meters)
                ->setDurationSeconds($seconds)
                ->setPaceSecondsPerKm($pace),
        );
        $workout->addBlock($block);
        $this->em->persist($workout);
        $this->em->persist($block);

        $scheduled = $this->schedule($workout, $date, ScheduledStatus::DONE);
        $this->em->flush();

        return $scheduled;
    }

    private function gymWorkout(Exercise $exercise, string $title): Workout
    {
        $workout = (new Workout())
            ->setOwner($this->user)
            ->setTitle($title)
            ->setSlug(strtolower((string) preg_replace('/[^a-z]+/i', '-', $title)).'-'.bin2hex(random_bytes(4)));

        $block = (new Block())->setRole(BlockRole::MAIN)->setRounds(1)->setPosition(0);
        $block->addPrescribedExercise(
            (new PrescribedExercise())
                ->setExercise($exercise)
                ->setPosition(0)
                ->setPrescriptionType(PrescriptionType::SETS_REPS)
                ->setSets(3)->setReps(8)->setWeightKg(80.0),
        );
        $workout->addBlock($block);

        $this->em->persist($workout);
        $this->em->persist($block);

        return $workout;
    }

    /**
     * Une séance libre (sans programme), juste pour poser une date et un statut.
     */
    private function scheduleFree(string $date, ScheduledStatus $status): ScheduledWorkout
    {
        $scheduled = (new ScheduledWorkout())
            ->setOwner($this->user)
            ->setTitle('Séance libre')
            ->setScheduledDate(new \DateTimeImmutable($date))
            ->setStatus($status);
        $this->em->persist($scheduled);

        return $scheduled;
    }

    /**
     * @param list<array{SetType, int|null, float|null}> $sets
     */
    private function schedule(Workout $workout, string $date, ScheduledStatus $status, array $sets = [], ?PlanTemplate $plan = null, ?string $loggedName = null): ScheduledWorkout
    {
        $scheduled = (new ScheduledWorkout())
            ->setOwner($this->user)
            ->setWorkout($workout)
            ->setScheduledDate(new \DateTimeImmutable($date))
            ->setStatus($status);

        if (null !== $plan) {
            $scheduled->setSourcePlanTemplate($plan);
        }

        if ([] !== $sets) {
            $block = $workout->getBlocks()->first();
            self::assertNotFalse($block);
            $prescribed = $block->getPrescribedExercises()->first();
            self::assertNotFalse($prescribed);
            $exercise = $prescribed->getExercise();
            self::assertNotNull($exercise);

            // Le nom figé se surcharge : c'est ce qui permet de rejouer un
            // renommage, où deux séances du même exercice ne portent pas le
            // même instantané.
            $logged = (new LoggedExercise())
                ->setExerciseName($loggedName ?? (string) $exercise->getName())
                ->setExercise($exercise)
                ->setPosition(0);

            foreach ($sets as $position => [$type, $reps, $weightKg]) {
                $logged->addLoggedSet(
                    (new LoggedSet())
                        ->setPosition($position)
                        ->setSetType($type)
                        ->setReps($reps)
                        ->setWeightKg($weightKg),
                );
            }

            $scheduled->addLoggedExercise($logged);
        }

        $this->em->persist($scheduled);

        return $scheduled;
    }
}
