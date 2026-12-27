<?php

namespace App\Tests\Controller;

use App\Entity\Exercise;
use App\Entity\LoggedExercise;
use App\Entity\LoggedSet;
use App\Entity\PlanTemplate;
use App\Entity\ScheduledWorkout;
use App\Entity\User;
use App\Entity\Workout;
use App\Enum\ActivityType;
use App\Enum\ExerciseLanguage;
use App\Enum\ScheduledStatus;
use App\Enum\SetType;
use App\Enum\TargetArea;
use App\Repository\LoggedExerciseRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class ExerciseControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');

        // Base de test propre : d'abord les séances datées (elles portent le
        // réalisé et citent trame, case et séance), puis les plans (référencent
        // séances via PlanItem et owner), puis les séances et exercices (clé
        // étrangère owner), puis les utilisateurs.
        foreach ($this->em->getRepository(ScheduledWorkout::class)->findAll() as $scheduled) {
            $this->em->remove($scheduled);
        }
        foreach ($this->em->getRepository(PlanTemplate::class)->findAll() as $template) {
            $this->em->remove($template);
        }
        foreach ($this->em->getRepository(Workout::class)->findAll() as $workout) {
            $this->em->remove($workout);
        }
        foreach ($this->em->getRepository(Exercise::class)->findAll() as $exercise) {
            $this->em->remove($exercise);
        }
        foreach ($this->em->getRepository(User::class)->findAll() as $user) {
            $this->em->remove($user);
        }
        $this->em->flush();
    }

    public function testIndexRedirectsWhenAnonymous(): void
    {
        $this->client->request('GET', '/exercise');

        self::assertResponseRedirects('/login');
    }

    public function testIndexShowsOnlyOwnExercises(): void
    {
        $owner = $this->createUser('owner@example.com');
        $other = $this->createUser('other@example.com');
        $this->createExercise($owner, 'Squat');
        $this->createExercise($other, 'Développé couché');

        $this->client->loginUser($owner);
        $this->client->request('GET', '/exercise');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Squat');
        self::assertSelectorTextNotContains('body', 'Développé couché');
    }

    public function testShowDeniesAccessToNonOwner(): void
    {
        $owner = $this->createUser('owner@example.com');
        $intruder = $this->createUser('intruder@example.com');
        $exercise = $this->createExercise($owner, 'Squat');

        $this->client->loginUser($intruder);
        $this->client->request('GET', '/exercise/'.$exercise->getId());

        self::assertResponseStatusCodeSame(403);
    }

    public function testCreateExercise(): void
    {
        $user = $this->createUser('owner@example.com');
        $this->client->loginUser($user);

        $this->client->request('GET', '/exercise/new');
        self::assertResponseIsSuccessful();

        $this->client->submitForm('Créer', [
            'exercise[name]' => 'Fentes',
            'exercise[activity]' => ActivityType::GYM->value,
        ]);

        $created = $this->em->getRepository(Exercise::class)->findOneBy(['name' => 'Fentes']);
        self::assertNotNull($created);
        self::assertSame($user->getId(), $created->getOwner()?->getId());

        // Vers la fiche de l'exercice créé, pas vers la liste rangée de A à Z,
        // où il n'était pas visible (#114) ; le message y suit.
        self::assertResponseRedirects('/exercise/'.$created->getId());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.kd-flash', 'Exercice créé.');
        self::assertSelectorTextContains('h1', 'Fentes');
    }

    /** Le formulaire enregistre le rôle de chaque muscle, et sait le changer. */
    public function testTheFormStoresThePrimaryAreas(): void
    {
        $user = $this->createUser('owner@example.com');
        $exercise = $this->createExercise($user, 'Développé couché')
            ->setTargetAreas([TargetArea::CHEST, TargetArea::TRICEPS]);
        $this->em->flush();

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/exercise/'.$exercise->getId().'/edit');
        $form = $crawler->filter('form.kd-form')->form();
        // Jamais précisé : tout s'affiche principal.
        $values = $form->getPhpValues();
        self::assertSame(['chest', 'triceps'], array_values($values['exercise']['primaryAreas']));

        $values['exercise']['targetAreas'] = ['chest', 'shoulders', 'triceps'];
        $values['exercise']['primaryAreas'] = ['chest'];
        $this->client->request('POST', '/exercise/'.$exercise->getId().'/edit', $values);
        self::assertResponseRedirects('/exercise');

        $this->em->clear();
        $saved = $this->em->getRepository(Exercise::class)->find($exercise->getId());
        self::assertNotNull($saved);
        self::assertSame([TargetArea::CHEST], $saved->getPrimaryAreas());
        self::assertEqualsCanonicalizing([TargetArea::SHOULDERS, TargetArea::TRICEPS], $saved->getSecondaryAreas());
    }

    /**
     * L'erreur d'un champ porte de quoi s'effacer côté client dès que le champ
     * est corrigé (#114) ; un champ sans erreur n'embarque rien.
     */
    public function testFieldErrorIsWiredToClearItself(): void
    {
        $this->client->loginUser($this->createUser('owner@example.com'));

        $this->client->request('GET', '/exercise/new');
        $crawler = $this->client->submitForm('Créer', ['exercise[name]' => 'Fentes']);

        self::assertResponseStatusCodeSame(422);
        $row = $crawler->filter('#exercise_activity')->closest('.kd-field');
        self::assertNotNull($row);
        self::assertSame('field-errors', $row->attr('data-controller'));
        self::assertStringContainsString('Choisis une activité.', $row->filter('[data-field-errors-target="list"]')->text());
        self::assertNull($crawler->filter('#exercise_name')->closest('.kd-field')?->attr('data-controller'));
    }

    /**
     * Un admin alimente la bibliothèque GLOBALE : l'exercice naît sans owner, donc
     * visible par tout le monde. Avant, il partait en perso comme n'importe quel
     * membre — invisible pour les autres, ce qui vidait le rôle de son sens.
     */
    public function testAdminCreatesGlobalExercise(): void
    {
        $admin = $this->createUser('admin@example.com', ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $this->client->request('GET', '/exercise/new');
        $this->client->submitForm('Créer', [
            'exercise[name]' => 'Soulevé de terre',
            'exercise[activity]' => ActivityType::GYM->value,
        ]);

        $created = $this->em->getRepository(Exercise::class)->findOneBy(['name' => 'Soulevé de terre']);
        self::assertNotNull($created);
        self::assertNull($created->getOwner());

        // Un membre lambda le voit dans sa bibliothèque et peut ouvrir sa fiche.
        $this->client->loginUser($this->createUser('member@example.com'));
        $crawler = $this->client->request('GET', '/exercise');
        self::assertStringContainsString('Soulevé de terre', $crawler->html());

        $this->client->request('GET', '/exercise/'.$created->getId());
        self::assertResponseIsSuccessful();
    }

    // --- KL-50 : la trajectoire d'un exercice --------------------------------

    /** Un exercice jamais fait n'affiche rien : pas de cadre vide, pas de graphique à zéro. */
    public function testShowWithoutHistoryRendersNoTrajectoryBlock(): void
    {
        $user = $this->createUser('owner@example.com');
        $exercise = $this->createExercise($user, 'Squat');

        $this->client->loginUser($user);
        $this->client->request('GET', '/exercise/'.$exercise->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.kd-extraj');
    }

    /** Record, dernière performance, courbe et lien vers chaque séance datée. */
    public function testShowRendersRecordLastPerformanceAndSessions(): void
    {
        $user = $this->createUser('owner@example.com');
        $exercise = $this->createExercise($user, 'Développé couché');

        $first = $this->log($user, $exercise, '2026-03-01', [[SetType::WARMUP, 10, 40.0], [SetType::NORMAL, 8, 80.0]]);
        $last = $this->log($user, $exercise, '2026-03-08', [[SetType::NORMAL, 6, 90.0], [SetType::NORMAL, 6, 90.0]]);

        $this->client->loginUser($user);
        // `all` : les dates sont fixes, la fenêtre par défaut (un an) les
        // perdrait un jour.
        $crawler = $this->client->request('GET', '/exercise/'.$exercise->getId().'?range=all');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.kd-extraj');
        // Le record est la charge la plus lourde, l'échauffement n'en fait jamais partie.
        self::assertSelectorTextContains('.kd-wk__kpi--accent dd', '90');
        // Deux séances chargées : la courbe de charge existe, un point par séance.
        self::assertCount(2, $crawler->filter('.kd-excurve')->first()->filter('.kd-excurve__pt'));
        // Chaque séance renvoie vers sa séance datée.
        self::assertSelectorExists('a[href="/schedule/'.$first->getId().'"]');
        self::assertSelectorExists('a[href="/schedule/'.$last->getId().'"]');
    }

    /**
     * Le point dur du ticket : un exercice de la bibliothèque globale est pratiqué
     * par tout le monde. « Est-ce que je progresse » ne peut vouloir dire que
     * « moi » — jamais le réalisé d'un autre, même sur le même exercice.
     */
    public function testGlobalExerciseShowsOnlyTheCurrentUserHistory(): void
    {
        $mine = $this->createUser('me@example.com');
        $other = $this->createUser('other@example.com');

        // Sans owner : bibliothèque globale, visible par les deux.
        $exercise = (new Exercise())->setName('Soulevé de terre')->setActivity(ActivityType::GYM);
        $this->em->persist($exercise);
        $this->em->flush();

        $this->log($mine, $exercise, '2026-03-08', [[SetType::NORMAL, 5, 92.5]]);
        $theirs = $this->log($other, $exercise, '2026-03-09', [[SetType::NORMAL, 5, 180.0]]);

        $this->client->loginUser($mine);
        $this->client->request('GET', '/exercise/'.$exercise->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.kd-wk__kpi--accent dd', '93');
        // « Dernière fois » dit la charge la plus lourde en français, au demi-kilo
        // près : ni « top », ni 92,5 arrondi à 93 (#106).
        self::assertSelectorTextContains('.kd-wk__kpis', "jusqu'à 92,5 kg");
        self::assertSelectorTextNotContains('.kd-wk__kpis', 'top');
        self::assertSelectorTextNotContains('.kd-extraj', '180');
        // Et surtout : aucun lien vers la séance datée de l'autre.
        self::assertSelectorNotExists('a[href="/schedule/'.$theirs->getId().'"]');
    }

    // --- Silhouette et courbes de progression -------------------------------

    /** Les zones déclarées se peignent ; « corps entier » seul ne peint rien. */
    public function testShowPaintsTheDeclaredAreasOnTheBodyMap(): void
    {
        $user = $this->createUser('owner@example.com');
        $bench = $this->createExercise($user, 'Développé couché')
            ->setTargetAreas([TargetArea::CHEST, TargetArea::TRICEPS]);
        $burpee = $this->createExercise($user, 'Burpee')
            ->setTargetAreas([TargetArea::FULL_BODY]);
        $this->em->flush();

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/exercise/'.$bench->getId());

        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('.kd-exsheet .kd-bodymap__plate'));
        self::assertGreaterThan(0, $crawler->filter('.kd-bodymap path[fill="var(--color-bodymap-3)"]')->count());

        $this->client->request('GET', '/exercise/'.$burpee->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.kd-bodymap');
    }

    /**
     * La fenêtre filtre les séances tracées, et le sélecteur ne propose pas
     * « Plan » quand aucun plan ne court : par défaut, un an.
     */
    public function testProgressFollowsTheChosenWindow(): void
    {
        $user = $this->createUser('owner@example.com');
        $exercise = $this->createExercise($user, 'Squat');

        $this->log($user, $exercise, (new \DateTimeImmutable('-500 days'))->format('Y-m-d'), [[SetType::NORMAL, 5, 80.0]]);
        $this->log($user, $exercise, (new \DateTimeImmutable('-300 days'))->format('Y-m-d'), [[SetType::NORMAL, 5, 90.0]]);
        $this->log($user, $exercise, (new \DateTimeImmutable('-20 days'))->format('Y-m-d'), [[SetType::NORMAL, 5, 100.0]]);
        $this->log($user, $exercise, (new \DateTimeImmutable('-10 days'))->format('Y-m-d'), [[SetType::NORMAL, 5, 105.0]]);

        $this->client->loginUser($user);
        $url = '/exercise/'.$exercise->getId();

        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a.kd-rangetab[href^="'.$url.'?range=plan"]');
        self::assertSelectorTextContains('.kd-rangetab.is-active', '1 an');
        self::assertCount(3, $crawler->filter('.kd-excurve')->first()->filter('.kd-excurve__pt'));

        $crawler = $this->client->request('GET', $url.'?range=6m');
        self::assertCount(2, $crawler->filter('.kd-excurve')->first()->filter('.kd-excurve__pt'));
        self::assertSelectorTextContains('.kd-excurve', '100 kg → 105 kg');

        $crawler = $this->client->request('GET', $url.'?range=all');
        self::assertCount(4, $crawler->filter('.kd-excurve')->first()->filter('.kd-excurve__pt'));

        // Une valeur inconnue (ou « plan » sans plan) retombe sur le défaut.
        $this->client->request('GET', $url.'?range=plan');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.kd-rangetab.is-active', '1 an');
    }

    /** Un plan en cours ouvre la fenêtre « Plan », bornée à ses séances datées, et la sélectionne. */
    public function testProgressDefaultsToTheCurrentPlan(): void
    {
        $user = $this->createUser('owner@example.com');
        $exercise = $this->createExercise($user, 'Squat');

        $this->log($user, $exercise, (new \DateTimeImmutable('-60 days'))->format('Y-m-d'), [[SetType::NORMAL, 5, 80.0]]);

        $template = (new PlanTemplate())->setOwner($user)->setTitle('Prépa force')->setSlug('prepa-force')->setDurationWeeks(4);
        $this->em->persist($template);
        $anchor = new \DateTimeImmutable('-14 days');
        foreach (['-14 days', '-7 days', '+7 days'] as $offset) {
            $date = (new \DateTimeImmutable($offset))->format('Y-m-d');
            $scheduled = $this->log($user, $exercise, $date, '+7 days' === $offset ? [] : [[SetType::NORMAL, 5, '-14 days' === $offset ? 90.0 : 95.0]]);
            $scheduled->setSourcePlanTemplate($template)->setPlanAnchorDate($anchor);
        }
        $this->em->flush();

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/exercise/'.$exercise->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.kd-rangetab.is-active', 'Plan');
        self::assertSelectorTextContains('.kd-excurve__window', 'Prépa force');
        // La séance d'il y a deux mois est hors du plan.
        self::assertCount(2, $crawler->filter('.kd-excurve')->first()->filter('.kd-excurve__pt'));
    }

    // --- KL-51 : le tri de la bibliothèque par usage réel ---------------------

    /**
     * Sans aucun réalisé, les trois tris d'usage ne s'exposent pas : ils ne
     * feraient rien, et le diraient mal.
     */
    public function testIndexHidesUsageSortsWithoutAnyLog(): void
    {
        $user = $this->createUser('owner@example.com');
        $this->createExercise($user, 'Squat');

        $this->client->loginUser($user);
        $this->client->request('GET', '/exercise');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextNotContains('.kd-sort', 'Les plus faits');
        self::assertSelectorNotExists('.kd-libcard__usage');
    }

    /** Les trois tris, les attributs qui les alimentent, et le compteur discret. */
    public function testIndexExposesUsageSortsAndCounters(): void
    {
        $user = $this->createUser('owner@example.com');
        $done = $this->createExercise($user, 'Squat');
        $never = $this->createExercise($user, 'Fentes');

        $this->log($user, $done, '2026-03-01', [[SetType::NORMAL, 5, 100.0]]);
        $this->log($user, $done, '2026-03-08', [[SetType::NORMAL, 5, 105.0]]);

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/exercise');

        self::assertResponseIsSuccessful();
        $sorts = $crawler->filter('.kd-sort option')->each(static fn ($node): string => $node->text());
        self::assertContains('Les plus faits', $sorts);
        self::assertContains('Jamais faits', $sorts);
        self::assertContains('Pas fait depuis', $sorts);

        $card = $crawler->filter('[data-filter-name="Squat"]');
        self::assertSame('2', $card->attr('data-sort-usage'));
        self::assertSame((string) (new \DateTimeImmutable('2026-03-08'))->getTimestamp(), $card->attr('data-sort-last'));
        self::assertStringContainsString('2×', $card->filter('.kd-libcard__usage')->text());

        // Jamais fait : compteur à zéro, et renvoyé en fin du tri « pas fait
        // depuis », qui est croissant — sinon il ferait doublon avec « jamais faits ».
        $unused = $crawler->filter('[data-filter-name="Fentes"]');
        self::assertSame('0', $unused->attr('data-sort-usage'));
        self::assertSame('9999999999', $unused->attr('data-sort-last'));
        self::assertCount(0, $unused->filter('.kd-libcard__usage'));
    }

    /**
     * Même piège que KL-50 : un exercice de la bibliothèque globale est partagé.
     * « Le plus exécuté » veut dire « par moi », jamais « par tout le monde ».
     */
    public function testUsageCountIsScopedToTheCurrentUser(): void
    {
        $mine = $this->createUser('me@example.com');
        $other = $this->createUser('other@example.com');

        $exercise = (new Exercise())->setName('Soulevé de terre')->setActivity(ActivityType::GYM);
        $this->em->persist($exercise);
        $this->em->flush();

        $this->log($mine, $exercise, '2026-03-08', [[SetType::NORMAL, 5, 90.0]]);
        foreach (['2026-03-01', '2026-03-03', '2026-03-05'] as $date) {
            $this->log($other, $exercise, $date, [[SetType::NORMAL, 5, 180.0]]);
        }

        $this->client->loginUser($mine);
        $crawler = $this->client->request('GET', '/exercise');

        self::assertSame('1', $crawler->filter('[data-filter-name="Soulevé de terre"]')->attr('data-sort-usage'));
    }

    /**
     * Un exercice sauté n'a pas été fait : il ne compte pas, et une séance où il
     * n'apparaît que sauté ne devient pas sa dernière exécution.
     */
    public function testSkippedOccurrencesDoNotCount(): void
    {
        $user = $this->createUser('owner@example.com');
        $exercise = $this->createExercise($user, 'Squat');

        $this->log($user, $exercise, '2026-03-01', [[SetType::NORMAL, 5, 100.0]]);
        $this->log($user, $exercise, '2026-03-08', [[SetType::NORMAL, 5, 100.0]], skipped: true);

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/exercise');

        $card = $crawler->filter('[data-filter-name="Squat"]');
        self::assertSame('1', $card->attr('data-sort-usage'));
        self::assertSame((string) (new \DateTimeImmutable('2026-03-01'))->getTimestamp(), $card->attr('data-sort-last'));
    }

    /**
     * L'index charge toute la bibliothèque en une fois : l'usage doit tenir en
     * **une** requête d'agrégat, sinon c'est un N+1 pour un affichage discret.
     */
    public function testUsageIsReadInASingleAggregateQuery(): void
    {
        $user = $this->createUser('owner@example.com');
        for ($i = 1; $i <= 8; ++$i) {
            $exercise = $this->createExercise($user, 'Exercice '.$i);
            $this->log($user, $exercise, sprintf('2026-03-%02d', $i), [[SetType::NORMAL, 5, 50.0 + $i]]);
        }

        $holder = static::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();

        $usage = static::getContainer()->get(LoggedExerciseRepository::class)->usageForOwner($user);

        self::assertCount(1, $holder->getData()['default'] ?? []);
        self::assertCount(8, $usage);
    }

    // --- Noms bilingues ------------------------------------------------------

    /**
     * Le texte cherché porte les DEUX noms quelle que soit la langue affichée :
     * c'est ce qui fait que « lat pulldown » et « tirage vertical » trouvent la
     * même carte. Le filtre lui-même est client (`assets/search.js`), on vérifie
     * ici ce qu'on lui donne à manger.
     */
    public function testTheSearchTextCarriesBothNames(): void
    {
        $user = $this->createUser('owner@example.com');
        $this->createExercise($user, 'Tirage vertical poitrine', 'Lat pulldown');

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/exercise');

        $card = $crawler->filter('[data-filter-target="item"]')->first();
        self::assertSame('Tirage vertical poitrine', $card->attr('data-filter-name'));
        self::assertStringContainsString('Tirage vertical poitrine', (string) $card->attr('data-filter-text'));
        self::assertStringContainsString('Lat pulldown', (string) $card->attr('data-filter-text'));
    }

    public function testTheDisplayedNameFollowsTheChosenLanguage(): void
    {
        $user = $this->createUser('owner@example.com');
        $user->setExerciseLanguage(ExerciseLanguage::EN);
        // Sans nom anglais : le repli français doit tenir dans le même écran.
        $this->createExercise($user, 'Tirage vertical poitrine', 'Lat pulldown');
        $this->createExercise($user, 'Dips');
        $this->em->flush();

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/exercise');

        $names = $crawler->filter('.kd-libcard__name')->each(static fn ($node): string => trim($node->text()));

        self::assertContains('Lat pulldown', $names);
        self::assertNotContains('Tirage vertical poitrine', $names);
        self::assertContains('Dips', $names);
    }

    /**
     * Le tri « Nom (A→Z) » doit suivre le libellé AFFICHÉ : classé sur le nom
     * français pendant qu'on lit l'anglais, il donnerait un ordre qui ne
     * correspond à rien à l'écran.
     */
    public function testTheAlphabeticalSortKeyFollowsTheDisplayedName(): void
    {
        $user = $this->createUser('owner@example.com');
        $user->setExerciseLanguage(ExerciseLanguage::EN);
        $this->createExercise($user, 'Tirage vertical poitrine', 'Lat pulldown');
        $this->em->flush();

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/exercise');

        self::assertSame(
            'lat pulldown',
            $crawler->filter('[data-filter-target="item"]')->first()->attr('data-sort-name'),
        );
    }

    /**
     * La fiche d'un exercice est le seul écran qui montre les deux noms : c'est
     * là qu'on vérifie qu'on nomme bien la même chose.
     */
    public function testTheExercisePageShowsBothNames(): void
    {
        $user = $this->createUser('owner@example.com');
        $exercise = $this->createExercise($user, 'Curl marteau', 'Hammer curl');

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/exercise/'.$exercise->getId());

        self::assertSame('Curl marteau', trim($crawler->filter('h1.kd-title')->text()));
        self::assertSame('Hammer curl', trim($crawler->filter('.kd-altname')->text()));
    }

    public function testThereIsNoSecondNameWhenThereIsNothingToAdd(): void
    {
        $user = $this->createUser('owner@example.com');
        $exercise = $this->createExercise($user, 'Dips');

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/exercise/'.$exercise->getId());

        self::assertCount(0, $crawler->filter('.kd-altname'));
    }

    /**
     * Une séance datée qui porte le réalisé d'un seul exercice.
     *
     * @param list<array{0: SetType, 1: int|null, 2: float|null}> $sets
     */
    private function log(User $owner, Exercise $exercise, string $date, array $sets, bool $skipped = false): ScheduledWorkout
    {
        $scheduled = (new ScheduledWorkout())
            ->setOwner($owner)
            ->setTitle('Séance du '.$date)
            ->setScheduledDate(new \DateTimeImmutable($date))
            ->setStatus(ScheduledStatus::DONE);

        $logged = (new LoggedExercise())
            ->setExercise($exercise)
            ->setExerciseName((string) $exercise->getName())
            ->setPosition(1)
            ->setSkipped($skipped);

        $position = 0;
        foreach ($sets as $set) {
            $logged->addLoggedSet(
                (new LoggedSet())
                    ->setPosition(++$position)
                    ->setSetType($set[0])
                    ->setReps($set[1])
                    ->setWeightKg($set[2])
            );
        }

        $scheduled->addLoggedExercise($logged);
        $this->em->persist($scheduled);
        $this->em->flush();

        return $scheduled;
    }

    /** @param list<string> $roles */
    private function createUser(string $email, array $roles = []): User
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user = (new User())->setEmail($email)->setRoles($roles);
        $user->setPassword($hasher->hashPassword($user, 'password'));

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function createExercise(User $owner, string $name, ?string $nameEn = null): Exercise
    {
        $exercise = (new Exercise())
            ->setOwner($owner)
            ->setName($name)
            ->setNameEn($nameEn)
            ->setActivity(ActivityType::GYM);

        $this->em->persist($exercise);
        $this->em->flush();

        return $exercise;
    }
}
