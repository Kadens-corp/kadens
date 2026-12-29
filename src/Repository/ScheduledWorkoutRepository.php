<?php

namespace App\Repository;

use App\Entity\ImportedActivity;
use App\Entity\LoggedExercise;
use App\Entity\PlanItem;
use App\Entity\PlanTemplate;
use App\Entity\ScheduledWorkout;
use App\Entity\User;
use App\Entity\Workout;
use App\Enum\ActivityType;
use App\Enum\ScheduledStatus;
use App\Service\SessionRating;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<ScheduledWorkout>
 */
class ScheduledWorkoutRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ScheduledWorkout::class);
    }

    /**
     * Une page du flux d'amis (#126) : les séances de salle FAITES des auteurs
     * donnés, la plus récente d'abord, hydratées avec leur réalisé (exercices,
     * séries, exercice de bibliothèque) et leur séance d'origine.
     *
     * « De salle faite » = statut `DONE` et au moins un exercice consigné : le
     * flux montre le réalisé, une séance simplement cochée n'a rien à y lire, et
     * seule la muscu se logue (le cardio s'importe et reste hors du flux).
     *
     * La visibilité se lit ICI, à chaque affichage, et nulle part ailleurs :
     * les séances de `$viewer` passent toujours (masquées comprises, le template
     * les dit masquées), celles d'un autre seulement si son partage est ouvert
     * et qu'il ne l'a pas masquée. Couper le partage retire donc aussi l'ancien.
     * L'appelant ne passe que des auteurs autorisés (lui-même et ses amis).
     *
     * Deux temps, parce qu'une page bornée par `setMaxResults` ne se combine pas
     * avec des jointures de collection : les identifiants d'abord, triés et
     * bornés, puis le contenu de ces seules séances. Bornée à une dizaine de
     * séances, l'hydratation reste dans la contrainte de coût du projet.
     *
     * @param list<User> $authors
     *
     * @return list<ScheduledWorkout>
     */
    public function findFeedPage(User $viewer, array $authors, int $offset, int $limit): array
    {
        if ([] === $authors || $limit < 1) {
            return [];
        }

        $ids = array_map('intval', array_column($this->feedQuery($viewer, $authors)
            ->select('s.id')
            ->orderBy('s.scheduledDate', 'DESC')
            ->addOrderBy('s.endedAt', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults($limit)
            ->getQuery()
            ->getScalarResult(), 'id'));

        if ([] === $ids) {
            return [];
        }

        /** @var list<ScheduledWorkout> $sessions */
        $sessions = $this->createQueryBuilder('s')
            ->addSelect('o', 'w', 'le', 'ls', 'e')
            ->join('s.owner', 'o')
            ->leftJoin('s.workout', 'w')
            ->leftJoin('s.loggedExercises', 'le')
            ->leftJoin('le.loggedSets', 'ls')
            ->leftJoin('le.exercise', 'e')
            ->andWhere('s.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        $byId = [];
        foreach ($sessions as $session) {
            $byId[(int) $session->getId()] = $session;
        }

        return array_values(array_filter(array_map(static fn (int $id): ?ScheduledWorkout => $byId[$id] ?? null, $ids)));
    }

    /**
     * La séance la plus récente que chacun de ces amis montre dans le flux, pour
     * la ligne « Dernière séance » de la page Amis. Mêmes conditions que le flux
     * (`feedQuery()`), vues par un tiers : partage ouvert, séance non masquée.
     * Un ami qui ne partage rien est absent du tableau.
     *
     * @param list<User> $friends
     *
     * @return array<int, array{title: string, date: \DateTimeImmutable}> indexé par identifiant d'ami
     */
    public function latestSharedByOwner(array $friends): array
    {
        if ([] === $friends) {
            return [];
        }

        $rows = $this->createQueryBuilder('s')
            ->select('IDENTITY(s.owner) AS ownerId', 's.id AS id', 's.scheduledDate AS date', 'w.title AS workoutTitle', 's.title AS ownTitle')
            ->join('s.owner', 'o')
            ->leftJoin('s.workout', 'w')
            ->andWhere('s.owner IN (:authors)')
            ->andWhere('s.status = :done')
            ->andWhere('EXISTS (SELECT 1 FROM '.LoggedExercise::class.' le WHERE le.scheduledWorkout = s)')
            ->andWhere('o.shareWithFriends = true')
            ->andWhere('s.hiddenFromFriends = false')
            ->setParameter('authors', $friends)
            ->setParameter('done', ScheduledStatus::DONE)
            ->orderBy('s.scheduledDate', 'DESC')
            ->addOrderBy('s.endedAt', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->getQuery()
            ->getArrayResult();

        $latest = [];
        foreach ($rows as $row) {
            $ownerId = (int) $row['ownerId'];
            if (isset($latest[$ownerId])) {
                continue;
            }
            $latest[$ownerId] = [
                // La règle de titrage de l'entité, rejouée (cf. `TrainingLog`).
                'title' => (string) ($row['workoutTitle'] ?? $row['ownTitle'] ?? 'Séance libre'),
                'date' => self::asDate($row['date']) ?? throw new \UnexpectedValueException('Séance sans date.'),
            ];
        }

        return $latest;
    }

    /** Le nombre de ses séances que `$owner` a masquées pour ses amis (#126). */
    public function countHiddenFromFriends(User $owner): int
    {
        return (int) $this->createQueryBuilder('s')
            ->select('COUNT(s.id)')
            ->andWhere('s.owner = :owner')
            ->andWhere('s.hiddenFromFriends = true')
            ->setParameter('owner', $owner)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Le périmètre du flux, sans projection ni tri : cf. `findFeedPage()`. Aussi
     * la garde de la copie (`FriendFeed::canRead()`), pour qu'une séance qu'on
     * ne voit pas ne se copie pas.
     *
     * @param list<User> $authors
     */
    public function feedQuery(User $viewer, array $authors): QueryBuilder
    {
        return $this->createQueryBuilder('s')
            ->join('s.owner', 'o')
            ->andWhere('s.owner IN (:authors)')
            ->andWhere('s.status = :done')
            ->andWhere('EXISTS (SELECT 1 FROM '.LoggedExercise::class.' le WHERE le.scheduledWorkout = s)')
            ->andWhere('s.owner = :viewer OR (o.shareWithFriends = true AND s.hiddenFromFriends = false)')
            ->setParameter('authors', $authors)
            ->setParameter('viewer', $viewer)
            ->setParameter('done', ScheduledStatus::DONE);
    }

    /**
     * Retrouve une séance datée par son identifiant client, sans son contenu.
     * Les endpoints de l'API, eux, passent par `findByUuidWithContentAndLog()` :
     * ils rendent le document complet, et le charger en une fois est ce qui leur
     * évite un N+1 par exercice.
     */
    public function findByUuid(Uuid $uuid): ?ScheduledWorkout
    {
        return $this->findOneBy(['uuid' => $uuid]);
    }

    /**
     * Séances planifiées d'un utilisateur dans une fenêtre de dates (bornes
     * incluses). Sert au rendu d'une grille de calendrier : on charge d'un coup
     * tout ce que couvre le mois affiché (débords des semaines compris) et on
     * jointe la séance pour éviter N requêtes au rendu.
     *
     * `leftJoin` et non `join` : une séance datée peut n'avoir aucune source
     * (séance libre, ou séance de bibliothèque supprimée depuis). Une jointure
     * interne la ferait disparaître du calendrier au lieu de la montrer.
     *
     * @return list<ScheduledWorkout>
     */
    public function findByOwnerBetween(User $owner, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        // La case d'origine vient avec : sa consigne s'affiche dans la modale du
        // calendrier (#95), sans une requête par pastille.
        return $this->createQueryBuilder('s')
            ->addSelect('w', 'pi')
            ->leftJoin('s.workout', 'w')
            ->leftJoin('s.sourcePlanItem', 'pi')
            ->andWhere('s.owner = :owner')
            ->andWhere('s.scheduledDate BETWEEN :start AND :end')
            ->setParameter('owner', $owner)
            ->setParameter('start', $start, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE)
            ->setParameter('end', $end, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE)
            ->orderBy('s.scheduledDate', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * La fenêtre du bootstrap mobile (KL-14) : les séances datées d'un
     * utilisateur entre deux dates, **avec tout leur prescrit ET tout leur
     * réalisé**, sans N+1.
     *
     * **Deux requêtes et pas une seule**, et c'est structurel : le prescrit
     * (`w → b → pe → ps`) et le réalisé (`le → ls`) sont deux collections
     * **sœurs** sous la même séance datée. Les joindre dans la même requête en
     * ferait le produit cartésien — quinze séries prescrites et douze séries
     * réalisées donneraient cent quatre-vingts lignes à hydrater pour un seul
     * exercice. Chaque branche est en revanche une **chaîne**, donc sans risque :
     * on peut y descendre aussi profond qu'on veut. La seconde requête retombe
     * sur les mêmes entités gérées, Doctrine les complète en place.
     *
     * @return list<ScheduledWorkout>
     */
    public function findWindowWithContentAndLog(User $owner, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $prescribed = $this->withPrescribed($this->windowQueryBuilder($owner, $from, $to))
            ->getQuery()
            ->getResult();

        // Même fenêtre, branche sœur : le résultat est ignoré, il ne sert qu'à
        // remplir les collections des entités déjà gérées ci-dessus.
        $this->withLog($this->windowQueryBuilder($owner, $from, $to))
            ->getQuery()
            ->getResult();

        return $prescribed;
    }

    /**
     * La même fenêtre, **prescrit seul** : ce que lit l'export Excel d'un mois.
     *
     * Une requête au lieu d'un chargement paresseux par séance (blocs, exercices,
     * séries détaillées), et c'est tout. Ne pas y ajouter `withLog` : l'export
     * ne lit que le programme (cf. `ExcelExporter`), et ne pas charger le réalisé
     * est la façon la plus sûre de garantir qu'il n'en écrira rien.
     *
     * @return list<ScheduledWorkout>
     */
    public function findWindowWithContent(User $owner, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->withPrescribed($this->windowQueryBuilder($owner, $from, $to))
            ->getQuery()
            ->getResult();
    }

    /**
     * La même chose pour **une** séance datée, désignée par son identifiant
     * client : ce que rend `GET /api/schedule/{uuid}` (KL-15) et ce que relit
     * `PUT /api/schedule/{uuid}` (KL-16).
     *
     * Les deux jointures sont celles de la fenêtre, au mot près, parce qu'elles
     * sont écrites une seule fois (`withPrescribed` / `withLog`). Deux
     * définitions de « avec tout son contenu » auraient fini par diverger, et la
     * promesse de KL-15 — *structure identique à celle du bootstrap* — se serait
     * dégradée en N+1 plutôt qu'en erreur.
     */
    public function findByUuidWithContentAndLog(Uuid $uuid): ?ScheduledWorkout
    {
        $found = $this->withPrescribed($this->uuidQueryBuilder($uuid))
            ->getQuery()
            ->getOneOrNullResult();

        if (null === $found) {
            return null;
        }

        $this->withLog($this->uuidQueryBuilder($uuid))
            ->getQuery()
            ->getResult();

        return $found;
    }

    private function windowQueryBuilder(User $owner, \DateTimeImmutable $from, \DateTimeImmutable $to): QueryBuilder
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.owner = :owner')
            ->andWhere('s.scheduledDate BETWEEN :from AND :to')
            ->setParameter('owner', $owner)
            ->setParameter('from', $from, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE)
            ->setParameter('to', $to, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE)
            ->orderBy('s.scheduledDate', 'ASC')
            ->addOrderBy('s.id', 'ASC')
        ;
    }

    private function uuidQueryBuilder(Uuid $uuid): QueryBuilder
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.uuid = :uuid')
            ->setParameter('uuid', $uuid)
        ;
    }

    /**
     * La branche du PRESCRIT : une chaîne, donc aussi profonde qu'on veut.
     *
     * La case et le plan d'origine (`pi`, `pt`) en font partie : la case porte la
     * consigne que l'API sort (#128), le plan le `{id, title}` du payload. Deux
     * ManyToOne, donc des colonnes en plus, jamais des lignes ; sans eux, le
     * bootstrap paierait une requête par séance issue d'un plan pour la case, et
     * une par plan distinct de la fenêtre pour le titre.
     */
    private function withPrescribed(QueryBuilder $qb): QueryBuilder
    {
        return $qb
            ->addSelect('w', 'b', 'pe', 'ps', 'e', 'pi', 'pt')
            ->leftJoin('s.sourcePlanItem', 'pi')
            ->leftJoin('s.sourcePlanTemplate', 'pt')
            ->leftJoin('s.workout', 'w')
            ->leftJoin('w.blocks', 'b')
            ->leftJoin('b.prescribedExercises', 'pe')
            ->leftJoin('pe.detailedSets', 'ps')
            ->leftJoin('pe.exercise', 'e')
        ;
    }

    /** La branche SŒUR, le réalisé. Jamais dans la même requête que l'autre. */
    private function withLog(QueryBuilder $qb): QueryBuilder
    {
        return $qb
            ->addSelect('le', 'ls')
            ->leftJoin('s.loggedExercises', 'le')
            ->leftJoin('le.loggedSets', 'ls')
        ;
    }

    /**
     * Nombre de séances planifiées par statut pour un utilisateur sur une fenêtre
     * de dates (bornes incluses). Alimente la vue de synthèse « prévu vs réalisé »
     * (Phase 7) : une seule requête agrégée, pas d'hydratation d'entités.
     *
     * @return array<string, int> clés = valeurs de ScheduledStatus, valeurs = compte.
     *                            Les statuts absents sur la période valent 0.
     */
    public function countByStatusForOwnerBetween(User $owner, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        return $this->countByStatusForOwnerIn($owner, $start, $end);
    }

    /**
     * Les séances encore prévues du **prochain jour qui en porte**, à partir de
     * `$from` inclus : ce que montre le bloc « Ta prochaine séance » de l'accueil
     * (#70). Un jour peut en porter plusieurs (séance double) : on les rend
     * toutes, dans l'ordre du calendrier. Les séances faites ou manquées du jour
     * ne comptent pas, la suivante reste celle qu'il reste à faire.
     *
     * Deux requêtes courtes plutôt qu'une sous-requête MIN : la première trouve
     * le jour, la seconde charge ses séances avec leur source.
     *
     * @return list<ScheduledWorkout>
     */
    public function findNextPlannedDay(User $owner, \DateTimeImmutable $from): array
    {
        $first = $this->createQueryBuilder('s')
            ->andWhere('s.owner = :owner')
            ->andWhere('s.status = :planned')
            ->andWhere('s.scheduledDate >= :from')
            ->setParameter('owner', $owner)
            ->setParameter('planned', ScheduledStatus::PLANNED)
            ->setParameter('from', $from, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE)
            ->orderBy('s.scheduledDate', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        if (!$first instanceof ScheduledWorkout) {
            return [];
        }

        return $this->createQueryBuilder('s')
            ->addSelect('w')
            ->leftJoin('s.workout', 'w')
            ->andWhere('s.owner = :owner')
            ->andWhere('s.status = :planned')
            ->andWhere('s.scheduledDate = :day')
            ->setParameter('owner', $owner)
            ->setParameter('planned', ScheduledStatus::PLANNED)
            ->setParameter('day', $first->getScheduledDate(), \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE)
            ->orderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Nombre de séances par statut pour un utilisateur, sur toute la période (pas
     * de borne de date). Alimente l'observance « tous temps » et le total de
     * séances faites de la page profil. Une seule requête agrégée, pas d'hydratation.
     *
     * @return array<string, int> clés = valeurs de ScheduledStatus, valeurs = compte.
     */
    public function countByStatusForOwner(User $owner): array
    {
        return $this->countByStatusForOwnerIn($owner, null, null);
    }

    /**
     * La forme générale des deux lectures ci-dessus : les bornes sont
     * **facultatives**, parce qu'une fenêtre de statistiques peut ne pas en
     * avoir (« depuis le début »). Une seule définition de « compter par
     * statut », donc aucun risque que la fenêtre du mois et celle des six mois
     * comptent différemment.
     *
     * @return array<string, int>
     */
    public function countByStatusForOwnerIn(User $owner, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end): array
    {
        $qb = $this->createQueryBuilder('s')
            ->select('s.status AS status', 'COUNT(s.id) AS cnt')
            ->andWhere('s.owner = :owner')
            ->setParameter('owner', $owner)
            ->groupBy('s.status');

        $this->applyDateWindow($qb, $start, $end);

        return $this->mapStatusCounts($qb->getQuery()->getResult());
    }

    /**
     * Les dates des séances FAITES d'un utilisateur sur une fenêtre, une ligne
     * par séance (donc deux lignes pour un jour à deux séances). Projection
     * scalaire : ce que coûte « depuis le début » ici, c'est un tableau de
     * dates, pas un historique hydraté.
     *
     * C'est la matière de toute la régularité — nombre de séances, jours
     * actifs, séances par semaine, série de semaines tenues, meilleur mois —
     * calculée en PHP sur ce seul tableau plutôt qu'en cinq requêtes qui
     * finiraient par ne plus compter la même chose.
     *
     * @return list<\DateTimeImmutable> triées du plus ancien au plus récent
     */
    public function doneDatesForOwner(User $owner, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end): array
    {
        $qb = $this->createQueryBuilder('s')
            ->select('s.scheduledDate AS date')
            ->andWhere('s.owner = :owner')
            ->andWhere('s.status = :done')
            ->setParameter('owner', $owner)
            ->setParameter('done', \App\Enum\ScheduledStatus::DONE)
            ->orderBy('s.scheduledDate', 'ASC');

        $this->applyDateWindow($qb, $start, $end);

        return array_values(array_map(
            static fn (array $row): \DateTimeImmutable => $row['date'] instanceof \DateTimeImmutable
                ? $row['date']
                : new \DateTimeImmutable((string) $row['date']),
            $qb->getQuery()->getArrayResult(),
        ));
    }

    /**
     * Les séances FAITES d'un utilisateur, réduites à ce qu'il faut pour les
     * poser sur un calendrier et les rendre cliquables : identifiant, date,
     * titre affichable.
     *
     * Le pendant identifiable de `doneDatesForOwner()`, qui ne rend que des
     * dates. Les deux existent parce qu'ils répondent à deux besoins :
     * l'assiduité compte des séances sans avoir à les distinguer, l'historique
     * doit pouvoir en ouvrir une — et deux séances le même jour y sont deux
     * lignes, pas un compteur à 2.
     *
     * Le titre se lit sur le snapshot de la séance datée, avec repli sur celui
     * de la séance de bibliothèque : c'est la règle de `getDisplayTitle()`,
     * transcrite ici parce qu'on ne veut pas hydrater pour l'appliquer. Une
     * séance dont la source a été supprimée (FK en SET NULL) garde donc son nom.
     *
     * Le ressenti effectif vient avec, dans la même requête (cf. `ratingQuery()`) :
     * l'historique en affiche la marque sans lecture de plus.
     *
     * @return list<array{id: int, date: \DateTimeImmutable, title: string, rating: SessionRating}> triées du plus ancien au plus récent
     */
    public function doneSessionsForOwner(User $owner, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end): array
    {
        $qb = $this->ratingQuery()
            ->addSelect('s.title AS title', 'w.title AS workoutTitle')
            ->leftJoin('s.workout', 'w')
            ->andWhere('s.owner = :owner')
            ->setParameter('owner', $owner)
            ->addGroupBy('s.title')
            ->addGroupBy('w.title')
            ->orderBy('s.scheduledDate', 'ASC')
            ->addOrderBy('s.id', 'ASC');

        $this->applyDateWindow($qb, $start, $end);

        return array_values(array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'date' => $row['date'] instanceof \DateTimeImmutable
                ? $row['date']
                : new \DateTimeImmutable((string) $row['date']),
            'title' => (string) ($row['title'] ?? $row['workoutTitle'] ?? 'Séance'),
            'rating' => self::ratingOf($row),
        ], $qb->getQuery()->getArrayResult()));
    }

    /**
     * Les activités prescrites de chaque séance FAITE, avec le nombre
     * d'exercices qui les portent : de quoi dire « cette séance-là, c'est de la
     * course » sans hydrater une seule entité.
     *
     * **Pourquoi compter les exercices et pas seulement lister les activités.**
     * Une séance mélange souvent deux natures (un footing suivi de gainage) ;
     * l'appelant a besoin de savoir laquelle domine pour ranger la séance dans
     * un décompte où chacune ne compte qu'une fois. Rendre l'ensemble sans les
     * poids l'obligerait à choisir arbitrairement.
     *
     * Une séance libre ou dont la source a été supprimée n'a rien de prescrit :
     * elle est simplement absente du résultat, elle n'y figure pas à zéro.
     *
     * @return list<array{scheduledId: int, activity: ActivityType, exercises: int}>
     */
    public function doneActivityCountsForOwner(User $owner, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end): array
    {
        $qb = $this->createQueryBuilder('s')
            ->select('s.id AS scheduledId', 'e.activity AS activity', 'COUNT(pe.id) AS exercises')
            ->join('s.workout', 'w')
            ->join('w.blocks', 'b')
            ->join('b.prescribedExercises', 'pe')
            ->join('pe.exercise', 'e')
            ->andWhere('s.owner = :owner')
            ->andWhere('s.status = :done')
            ->setParameter('owner', $owner)
            ->setParameter('done', \App\Enum\ScheduledStatus::DONE)
            ->groupBy('s.id')
            ->addGroupBy('e.activity');

        $this->applyDateWindow($qb, $start, $end);

        return array_values(array_map(static fn (array $row): array => [
            'scheduledId' => (int) $row['scheduledId'],
            'activity' => $row['activity'] instanceof ActivityType
                ? $row['activity']
                : ActivityType::from((string) $row['activity']),
            'exercises' => (int) $row['exercises'],
        ], $qb->getQuery()->getArrayResult()));
    }

    /**
     * Les dernières séances faites, prescrit et réalisé chargés, la plus récente
     * d'abord : les cartes de la fiche athlète. Sans borne de temps, parce que
     * « la dernière séance faite » existe même quand rien n'a été coché depuis
     * un mois ; bornée en nombre, donc hydratable.
     *
     * Les identifiants d'abord : une limite posée sur une requête jointe
     * compterait des lignes, pas des séances.
     *
     * @return list<ScheduledWorkout>
     */
    public function findLatestDoneWithContentAndLog(User $owner, int $limit): array
    {
        $ids = array_map('intval', $this->createQueryBuilder('s')
            ->select('s.id')
            ->andWhere('s.owner = :owner')
            ->andWhere('s.status = :done')
            ->setParameter('owner', $owner)
            ->setParameter('done', ScheduledStatus::DONE)
            ->orderBy('s.scheduledDate', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult());

        if ([] === $ids) {
            return [];
        }

        $byIds = fn (): QueryBuilder => $this->createQueryBuilder('s')
            ->andWhere('s.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('s.scheduledDate', 'DESC')
            ->addOrderBy('s.id', 'DESC');

        // Deux requêtes, pour la raison de findWindowWithContentAndLog().
        $sessions = $this->withPrescribed($byIds())->getQuery()->getResult();
        $this->withLog($byIds())->getQuery()->getResult();

        return $sessions;
    }

    /** Le jour de la dernière séance faite, null s'il n'y en a aucune. */
    public function lastDoneDate(User $owner): ?\DateTimeImmutable
    {
        return self::asDate($this->createQueryBuilder('s')
            ->select('MAX(s.scheduledDate)')
            ->andWhere('s.owner = :owner')
            ->andWhere('s.status = :done')
            ->setParameter('owner', $owner)
            ->setParameter('done', ScheduledStatus::DONE)
            ->getQuery()
            ->getSingleScalarResult());
    }

    /**
     * Les activités PRESCRITES de séances datées données, quel que soit leur
     * statut : le pendant par identifiants de `doneActivityCountsForOwner()`,
     * pour des listes qui mêlent faites, manquées et prévues.
     *
     * @param list<int> $ids
     *
     * @return list<array{scheduledId: int, activity: ActivityType, exercises: int}>
     */
    public function prescribedActivityCountsFor(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $rows = $this->createQueryBuilder('s')
            ->select('s.id AS scheduledId', 'e.activity AS activity', 'COUNT(pe.id) AS exercises')
            ->join('s.workout', 'w')
            ->join('w.blocks', 'b')
            ->join('b.prescribedExercises', 'pe')
            ->join('pe.exercise', 'e')
            ->andWhere('s.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->groupBy('s.id')
            ->addGroupBy('e.activity')
            ->getQuery()
            ->getArrayResult();

        return array_values(array_map(static fn (array $row): array => [
            'scheduledId' => (int) $row['scheduledId'],
            'activity' => $row['activity'] instanceof ActivityType
                ? $row['activity']
                : ActivityType::from((string) $row['activity']),
            'exercises' => (int) $row['exercises'],
        ], $rows));
    }

    /**
     * Le pendant de la méthode ci-dessus sur le RÉALISÉ : les activités des
     * exercices réellement logués dans chaque séance faite.
     *
     * **Pourquoi les deux existent.** Une séance importée d'une autre
     * application (`TrainingHistoryImporter`) est créée avec `workout = null` —
     * délibérément, pour ne pas inventer une intention qui n'a jamais existé.
     * Elle n'a donc AUCUN prescrit : lue sur le prescrit seul, elle n'a pas de
     * nature, et trois cents séances de salle se rangeraient sous « activité
     * inconnue ». Son réalisé, lui, sait parfaitement de quoi elle était faite.
     *
     * C'est la règle habituelle du projet, appliquée à la question « de quelle
     * nature était cette séance » : on la lit sur la source qui fait autorité,
     * et quand il n'y a pas de prescrit, le réalisé est la seule qui reste.
     *
     * Les exercices sautés sont **inclus** : ils disent la nature de la séance
     * même s'ils n'ont rien produit. C'est le seul endroit où on les compte —
     * partout ailleurs (volume, tonnage) ils restent exclus.
     *
     * @return list<array{scheduledId: int, activity: ActivityType, exercises: int}>
     */
    public function doneLoggedActivityCountsForOwner(User $owner, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end): array
    {
        $qb = $this->createQueryBuilder('s')
            ->select('s.id AS scheduledId', 'e.activity AS activity', 'COUNT(le.id) AS exercises')
            ->join('s.loggedExercises', 'le')
            ->join('le.exercise', 'e')
            ->andWhere('s.owner = :owner')
            ->andWhere('s.status = :done')
            ->setParameter('owner', $owner)
            ->setParameter('done', \App\Enum\ScheduledStatus::DONE)
            ->groupBy('s.id')
            ->addGroupBy('e.activity');

        $this->applyDateWindow($qb, $start, $end);

        return array_values(array_map(static fn (array $row): array => [
            'scheduledId' => (int) $row['scheduledId'],
            'activity' => $row['activity'] instanceof ActivityType
                ? $row['activity']
                : ActivityType::from((string) $row['activity']),
            'exercises' => (int) $row['exercises'],
        ], $qb->getQuery()->getArrayResult()));
    }

    /**
     * Première et dernière date planifiée d'un utilisateur, tous statuts
     * confondus. Deux usages, une requête : borner la fenêtre « depuis le
     * début » (dont la durée est celle de l'historique réel) et remplir la
     * liste des mois du sélecteur.
     *
     * @return array{first: \DateTimeImmutable, last: \DateTimeImmutable}|null null si l'utilisateur n'a jamais rien planifié
     */
    public function dateBoundsForOwner(User $owner): ?array
    {
        /** @var array{first: mixed, last: mixed}|null $row */
        $row = $this->createQueryBuilder('s')
            ->select('MIN(s.scheduledDate) AS first', 'MAX(s.scheduledDate) AS last')
            ->andWhere('s.owner = :owner')
            ->setParameter('owner', $owner)
            ->getQuery()
            ->getOneOrNullResult();

        if (null === $row || null === $row['first'] || null === $row['last']) {
            return null;
        }

        $toDate = static fn (mixed $v): \DateTimeImmutable => $v instanceof \DateTimeImmutable
            ? $v
            : new \DateTimeImmutable((string) $v);

        return ['first' => $toDate($row['first']), 'last' => $toDate($row['last'])];
    }

    /**
     * Les séances datées d'un utilisateur sur un jour, prévues ou faites, avec
     * leur prescrit fetch-joint jusqu'à l'exercice : les candidates au
     * rattachement d'une activité importée (`ActivityMatcher`). Une séance
     * manquée n'en est pas une — une sortie courue ce jour-là contredit le statut,
     * et c'est à l'utilisateur de trancher, pas à l'import.
     *
     * @return list<ScheduledWorkout>
     */
    public function findPlannedOrDoneWithContentForOwnerOn(User $owner, \DateTimeImmutable $day): array
    {
        return $this->createQueryBuilder('s')
            ->addSelect('w', 'b', 'pe', 'e')
            ->leftJoin('s.workout', 'w')
            ->leftJoin('w.blocks', 'b')
            ->leftJoin('b.prescribedExercises', 'pe')
            ->leftJoin('pe.exercise', 'e')
            ->andWhere('s.owner = :owner')
            ->andWhere('s.scheduledDate = :day')
            ->andWhere('s.status IN (:statuses)')
            ->setParameter('owner', $owner)
            ->setParameter('day', $day, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE)
            ->setParameter('statuses', [ScheduledStatus::PLANNED->value, ScheduledStatus::DONE->value])
            ->orderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Séances FAITES d'un utilisateur, avec tout leur contenu fetch-joint
     * (blocs -> exercices prescrits -> exercice), pour agréger le volume réalisé
     * sur l'historique (tonnage, distances) sans N+1. Alimente ProfileStats.
     *
     * **Le seul chemin hydratant des statistiques**, et le seul qui doive rester
     * bornable : il porte le volume d'endurance, qui ne se logue jamais (règle du
     * projet) et se lit donc sur le prescrit des séances cochées faites. Le reste
     * — tonnage, séries, records — passe par les agrégats scalaires de
     * LoggedSetRepository. Ses appelants n'en font qu'UNE passe et en tirent
     * toutes leurs lectures.
     *
     * @return list<ScheduledWorkout>
     */
    public function findDoneWithContentForOwner(User $owner, ?\DateTimeImmutable $start = null, ?\DateTimeImmutable $end = null): array
    {
        $qb = $this->createQueryBuilder('s')
            ->addSelect('w', 'b', 'pe', 'e')
            ->leftJoin('s.workout', 'w')
            ->leftJoin('w.blocks', 'b')
            ->leftJoin('b.prescribedExercises', 'pe')
            ->leftJoin('pe.exercise', 'e')
            ->andWhere('s.owner = :owner')
            ->andWhere('s.status = :done')
            ->setParameter('owner', $owner)
            ->setParameter('done', \App\Enum\ScheduledStatus::DONE);

        $this->applyDateWindow($qb, $start, $end);

        return $qb->getQuery()->getResult();
    }

    /**
     * Les séances **cochées « faite » qui ne portent aucun réalisé**, avec leur
     * prescrit fetch-joint jusqu'aux séries détaillées. C'est l'assiette de
     * `app:log:backfill` (`LogBackfiller`), et rien d'autre ne s'en sert.
     *
     * Trois filtres, trois raisons :
     *
     * - `s.loggedExercises IS EMPTY` — une déduction ne remplace jamais un fait.
     *   Le filtre est en DQL plutôt qu'en PHP pour ne pas descendre des milliers
     *   de séances déjà loguées et les écarter une par une.
     * - une jointure **INTERNE** sur `s.workout` — une séance libre n'a pas de
     *   prescrit d'où déduire quoi que ce soit, et une séance dont la source a
     *   été supprimée (`SET NULL`) non plus.
     * - `s.scheduledDate <= :until` — le passé, aujourd'hui compris : une séance
     *   cochée ce matin est aussi légitime que celle d'hier.
     *
     * @return list<ScheduledWorkout>
     */
    public function findDoneWithoutLog(?User $owner, ?\DateTimeImmutable $since, \DateTimeImmutable $until): array
    {
        $qb = $this->createQueryBuilder('s')
            ->addSelect('w', 'b', 'pe', 'e', 'ps')
            ->join('s.workout', 'w')
            ->leftJoin('w.blocks', 'b')
            ->leftJoin('b.prescribedExercises', 'pe')
            ->leftJoin('pe.exercise', 'e')
            ->leftJoin('pe.detailedSets', 'ps')
            ->andWhere('s.status = :done')
            ->andWhere('s.scheduledDate <= :until')
            ->andWhere('s.loggedExercises IS EMPTY')
            ->setParameter('done', \App\Enum\ScheduledStatus::DONE)
            ->setParameter('until', $until)
            ->orderBy('s.scheduledDate', 'ASC')
            ->addOrderBy('s.id', 'ASC');

        if (null !== $owner) {
            $qb->andWhere('s.owner = :owner')->setParameter('owner', $owner);
        }

        if (null !== $since) {
            $qb->andWhere('s.scheduledDate >= :since')->setParameter('since', $since);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Toutes les séances datées d'un utilisateur, contenu fetch-joint
     * (blocs -> exercices prescrits -> exercice), triées par date. Alimente le flux
     * ICS « tout le calendrier » : PlanFlattener bâtit la description de chaque
     * événement sans N+1.
     *
     * @return list<ScheduledWorkout>
     */
    public function findAllForOwnerWithContent(User $owner): array
    {
        return $this->createQueryBuilder('s')
            ->addSelect('w', 'b', 'pe', 'e')
            ->leftJoin('s.workout', 'w')
            ->leftJoin('w.blocks', 'b')
            ->leftJoin('b.prescribedExercises', 'pe')
            ->leftJoin('pe.exercise', 'e')
            ->andWhere('s.owner = :owner')
            ->setParameter('owner', $owner)
            ->orderBy('s.scheduledDate', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Séances datées issues d'un plan pour un utilisateur, contenu fetch-joint.
     * Variante « avec contenu » de findBySourcePlanTemplateForOwner : alimente le
     * flux ICS restreint à un plan instancié.
     *
     * @return list<ScheduledWorkout>
     */
    public function findBySourcePlanTemplateForOwnerWithContent(PlanTemplate $template, User $owner): array
    {
        return $this->createQueryBuilder('s')
            ->addSelect('w', 'b', 'pe', 'e')
            ->leftJoin('s.workout', 'w')
            ->leftJoin('w.blocks', 'b')
            ->leftJoin('b.prescribedExercises', 'pe')
            ->leftJoin('pe.exercise', 'e')
            ->andWhere('s.sourcePlanTemplate = :template')
            ->andWhere('s.owner = :owner')
            ->setParameter('template', $template)
            ->setParameter('owner', $owner)
            ->orderBy('s.scheduledDate', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Répartition par statut, regroupée par plan source, pour un utilisateur.
     * Le plan source est nullable (séance isolée, ou plan supprimé qui a mis la
     * FK à NULL) : ces séances retombent dans un bucket « hors plan ».
     *
     * @return list<array{planId: int|null, planTitle: string|null, counts: array<string, int>}>
     */
    public function statusCountsByPlanForOwner(User $owner, ?\DateTimeImmutable $start = null, ?\DateTimeImmutable $end = null): array
    {
        $qb = $this->createQueryBuilder('s')
            ->select(
                'IDENTITY(s.sourcePlanTemplate) AS planId',
                'p.title AS planTitle',
                's.status AS status',
                'COUNT(s.id) AS cnt',
            )
            ->leftJoin('s.sourcePlanTemplate', 'p')
            ->andWhere('s.owner = :owner')
            ->setParameter('owner', $owner)
            ->groupBy('planId')
            ->addGroupBy('p.title')
            ->addGroupBy('s.status');

        $this->applyDateWindow($qb, $start, $end);

        $rows = $qb->getQuery()->getResult();

        // Regroupe les lignes (planId, status, cnt) en un bucket par plan.
        $byPlan = [];
        foreach ($rows as $row) {
            $planId = null !== $row['planId'] ? (int) $row['planId'] : null;
            $key = $planId ?? 0; // 0 = bucket « hors plan »
            if (!isset($byPlan[$key])) {
                $byPlan[$key] = [
                    'planId' => $planId,
                    'planTitle' => $row['planTitle'],
                    'counts' => $this->emptyStatusCounts(),
                ];
            }
            $byPlan[$key]['counts'][$this->statusValue($row['status'])] += (int) $row['cnt'];
        }

        return array_values($byPlan);
    }

    /**
     * Séances datées issues d'un plan pour un utilisateur (l'« instance vivante »
     * de ce plan sur son calendrier). Sert au resync : ajouter les cases nouvelles,
     * retrouver l'ancre. La séance (copie locale) est jointe pour le rendu.
     *
     * @return list<ScheduledWorkout>
     */
    public function findBySourcePlanTemplateForOwner(PlanTemplate $template, User $owner): array
    {
        return $this->createQueryBuilder('s')
            ->addSelect('w')
            ->leftJoin('s.workout', 'w')
            ->andWhere('s.sourcePlanTemplate = :template')
            ->andWhere('s.owner = :owner')
            ->setParameter('template', $template)
            ->setParameter('owner', $owner)
            ->getQuery()
            ->getResult();
    }

    /**
     * Les séances datées d'un utilisateur qui portent réellement du réalisé, en
     * **projection scalaire** : de quoi écrire une ligne de journal (date, titre,
     * statut, bornes d'exécution), rien de plus. Alimente `TrainingLog`, donc la
     * fiche athlète du coach (KL-45) comme le journal complet.
     *
     * **Aucune entité hydratée, une requête, quelle que soit la fenêtre.** C'est
     * ce qui permet à « depuis le début » de tenir : le résultat grossit en
     * nombre de séances, jamais en nombre de séries. L'ancienne lecture
     * fetch-joignait tout le réalisé pour que `LogMetrics` le somme en PHP — elle
     * ne tenait que parce qu'elle était bornée à dix lignes.
     *
     * Le filtre est l'existence d'un `LoggedExercise`, pas le statut : une séance
     * simplement cochée « faite » n'a rien à montrer ici, et une séance encore
     * `PLANNED` dont la synchro a déjà déposé des séries en a.
     *
     * Le titre revient en deux colonnes plutôt qu'en une : `getDisplayTitle()`
     * est une règle de l'entité (séance de bibliothèque, sinon titre propre,
     * sinon « Séance libre ») et c'est l'appelant qui la rejoue, pas le SQL.
     *
     * Les bornes sont facultatives et indépendantes, comme partout dans les
     * statistiques ; `limit` borne le nombre de séances (lignes distinctes, donc
     * la limite veut bien dire ce qu'elle dit).
     *
     * @return list<array{id: int, date: \DateTimeImmutable, workoutTitle: string|null, ownTitle: string|null, status: ScheduledStatus, startedAt: \DateTimeImmutable|null, endedAt: \DateTimeImmutable|null}>
     */
    public function findLoggedRowsForOwner(User $owner, ?\DateTimeImmutable $start = null, ?\DateTimeImmutable $end = null, ?int $limit = null): array
    {
        if (null !== $limit && $limit < 1) {
            return [];
        }

        $qb = $this->createQueryBuilder('s')
            ->select(
                'DISTINCT s.id AS id',
                's.scheduledDate AS date',
                'w.title AS workoutTitle',
                's.title AS ownTitle',
                's.status AS status',
                's.startedAt AS startedAt',
                's.endedAt AS endedAt',
            )
            ->join('s.loggedExercises', 'le')
            ->leftJoin('s.workout', 'w')
            ->andWhere('s.owner = :owner')
            ->setParameter('owner', $owner)
            ->orderBy('s.scheduledDate', 'DESC')
            ->addOrderBy('s.id', 'DESC');

        if (null !== $start) {
            $qb->andWhere('s.scheduledDate >= :windowStart')
                ->setParameter('windowStart', $start, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE);
        }

        if (null !== $end) {
            $qb->andWhere('s.scheduledDate <= :windowEnd')
                ->setParameter('windowEnd', $end, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE);
        }

        if (null !== $limit) {
            $qb->setMaxResults($limit);
        }

        return array_values(array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            // scheduledDate est NOT NULL : une ligne sans date trahirait le mapping.
            'date' => self::asDate($row['date']) ?? throw new \UnexpectedValueException('Séance consignée sans date.'),
            'workoutTitle' => null !== $row['workoutTitle'] ? (string) $row['workoutTitle'] : null,
            'ownTitle' => null !== $row['ownTitle'] ? (string) $row['ownTitle'] : null,
            'status' => $row['status'] instanceof ScheduledStatus
                ? $row['status']
                : ScheduledStatus::from((string) $row['status']),
            'startedAt' => self::asDate($row['startedAt']),
            'endedAt' => self::asDate($row['endedAt']),
        ], $qb->getQuery()->getArrayResult()));
    }

    /**
     * Le nombre de séances consignées d'un utilisateur, toutes fenêtres
     * confondues. Un COUNT, pas un `count()` sur des lignes remontées : c'est ce
     * qui permet à la fiche du coach d'annoncer « Son journal (214) » sans lire
     * les 214.
     */
    public function countLoggedForOwner(User $owner): int
    {
        return (int) $this->createQueryBuilder('s')
            ->select('COUNT(DISTINCT s.id)')
            ->join('s.loggedExercises', 'le')
            ->andWhere('s.owner = :owner')
            ->setParameter('owner', $owner)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Le nombre de séances de force **faites sans réalisé** sur une fenêtre
     * (bornes nulles = sans borne) : cochées « faites », au moins un exercice
     * d'activité `gym` au prescrit, aucune ligne consignée (#63).
     *
     * C'est le compte de ce que les pages de lecture doivent expliquer : une
     * séance pareille pèse dans l'assiduité et pas dans le volume, et ses charges
     * se saisissent dans l'app. « De force » suit la définition de
     * `TrackableSchedule` (un exercice `gym` suffit) : une séance que le téléphone
     * ne reçoit pas ne peut pas lui être reprochée.
     *
     * Un COUNT, jamais une hydratation : il vit à côté des agrégats des
     * statistiques et du journal, soumis à la même contrainte de coût.
     */
    public function countDoneStrengthWithoutLogForOwner(User $owner, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end): int
    {
        $qb = $this->createQueryBuilder('s')
            ->select('COUNT(DISTINCT s.id)')
            ->join('s.workout', 'w')
            ->join('w.blocks', 'b')
            ->join('b.prescribedExercises', 'pe')
            ->join('pe.exercise', 'e')
            ->andWhere('s.owner = :owner')
            ->andWhere('s.status = :done')
            ->andWhere('e.activity = :gym')
            ->andWhere('NOT EXISTS (SELECT 1 FROM '.LoggedExercise::class.' le WHERE le.scheduledWorkout = s)')
            ->setParameter('owner', $owner)
            ->setParameter('done', ScheduledStatus::DONE)
            ->setParameter('gym', ActivityType::GYM);

        if (null !== $start) {
            $qb->andWhere('s.scheduledDate >= :windowStart')
                ->setParameter('windowStart', $start, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE);
        }

        if (null !== $end) {
            $qb->andWhere('s.scheduledDate <= :windowEnd')
                ->setParameter('windowEnd', $end, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Doctrine rend les dates en objet ou en chaîne selon le driver et le type
     * de la colonne : les projections scalaires passent toutes par ici plutôt
     * que de re-tester la forme à chaque champ.
     */
    private static function asDate(mixed $value): ?\DateTimeImmutable
    {
        return match (true) {
            null === $value => null,
            $value instanceof \DateTimeImmutable => $value,
            $value instanceof \DateTimeInterface => \DateTimeImmutable::createFromInterface($value),
            default => new \DateTimeImmutable((string) $value),
        };
    }

    /**
     * Les **ancres d'instanciation** d'un plan chez un utilisateur, la plus
     * récente d'abord. Une trame n'a pas de dates : c'est l'ancre qui dit *quelle
     * fois* on regarde quand on superpose le réalisé au prévu (KL-49).
     *
     * `planAnchorDate` peut être **nulle** — une instanciation antérieure au champ
     * n'en porte pas — et cette valeur est renvoyée comme les autres : c'est une
     * série de séances bien réelle, l'écarter la rendrait invisible. MariaDB place
     * les NULL en fin de tri décroissant, donc au bon endroit : la plus ancienne.
     *
     * @return list<\DateTimeImmutable|null>
     */
    public function findPlanAnchorsForOwner(PlanTemplate $template, User $owner): array
    {
        $rows = $this->createQueryBuilder('s')
            ->select('DISTINCT s.planAnchorDate AS anchor')
            ->andWhere('s.sourcePlanTemplate = :template')
            ->andWhere('s.owner = :owner')
            ->setParameter('template', $template)
            ->setParameter('owner', $owner)
            ->orderBy('anchor', 'DESC')
            ->getQuery()
            ->getArrayResult();

        return array_values(array_map(static function (array $row): ?\DateTimeImmutable {
            $anchor = $row['anchor'];

            return match (true) {
                null === $anchor => null,
                $anchor instanceof \DateTimeImmutable => $anchor,
                default => new \DateTimeImmutable((string) $anchor),
            };
        }, $rows));
    }

    /**
     * Toutes les séances datées d'un plan, avec leur réalisé et leur case. Si une
     * case a été posée plusieurs fois, la plus récente vient en dernier.
     *
     * @return list<ScheduledWorkout>
     */
    public function findPlanWithLog(PlanTemplate $template, User $owner): array
    {
        return $this->createQueryBuilder('s')
            ->addSelect('le', 'ls', 'e', 'pi')
            ->leftJoin('s.loggedExercises', 'le')
            ->leftJoin('le.loggedSets', 'ls')
            ->leftJoin('le.exercise', 'e')
            ->leftJoin('s.sourcePlanItem', 'pi')
            ->andWhere('s.sourcePlanTemplate = :template')
            ->andWhere('s.owner = :owner')
            ->setParameter('template', $template)
            ->setParameter('owner', $owner)
            ->orderBy('s.scheduledDate', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->addOrderBy('le.position', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Une empreinte par plan de ce que le calendrier en dit : elle change quand une
     * séance est faite, manquée ou déplacée, ou son réalisé corrigé, sans que le plan
     * ait bougé. Un réalisé se corrige en se réécrivant (`LogIngestor`) : ses lignes
     * changent d'identifiant.
     *
     * @param list<PlanTemplate> $templates
     *
     * @return array<int, string> par id de plan, absent s'il n'est pas posé
     */
    public function calendarStamps(array $templates): array
    {
        if ([] === $templates) {
            return [];
        }

        /** @var list<array{id: int, plan: int, date: \DateTimeImmutable, status: ScheduledStatus, at: \DateTimeImmutable|null, log: int|null, activity: int|null}> $rows */
        $rows = $this->createQueryBuilder('s')
            ->select('s.id AS id', 't.id AS plan', 's.scheduledDate AS date', 's.status AS status', 's.updatedAt AS at')
            ->addSelect('(SELECT MAX(le.id) FROM '.LoggedExercise::class.' le WHERE le.scheduledWorkout = s) AS log')
            ->addSelect('(SELECT MAX(a.id) FROM '.ImportedActivity::class.' a WHERE a.scheduledWorkout = s) AS activity')
            ->join('s.sourcePlanTemplate', 't')
            ->andWhere('t IN (:templates)')
            ->andWhere('s.owner = t.owner')
            ->setParameter('templates', $templates)
            ->orderBy('s.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $lines = [];
        foreach ($rows as $row) {
            $lines[$row['plan']][] = implode('|', [$row['id'], $row['date']->format('Y-m-d'), $row['status']->value, $row['at']?->getTimestamp(), $row['log'], $row['activity']]);
        }

        return array_map(static fn (array $of): string => sha1(implode("\n", $of)), $lines);
    }

    /**
     * Les séances datées d'**une** instanciation, avec leur réalisé et leur case
     * d'origine. C'est la matière de la superposition prévu/réalisé (KL-49).
     *
     * Seule la branche du réalisé est jointe, jamais celle du prescrit : le prévu
     * se lit sur la trame elle-même (`PlanItem → Workout`), pas sur ses copies
     * datées, et joindre les deux collections sœurs sous la même séance en ferait
     * le produit cartésien (cf. `findWindowWithContentAndLog`).
     *
     * @return list<ScheduledWorkout>
     */
    public function findPlanRunWithLog(PlanTemplate $template, User $owner, ?\DateTimeImmutable $anchor): array
    {
        $qb = $this->createQueryBuilder('s')
            ->addSelect('le', 'ls', 'e', 'pi')
            ->leftJoin('s.loggedExercises', 'le')
            ->leftJoin('le.loggedSets', 'ls')
            ->leftJoin('le.exercise', 'e')
            ->leftJoin('s.sourcePlanItem', 'pi')
            ->andWhere('s.sourcePlanTemplate = :template')
            ->andWhere('s.owner = :owner')
            ->setParameter('template', $template)
            ->setParameter('owner', $owner)
            ->orderBy('s.scheduledDate', 'ASC')
            ->addOrderBy('s.id', 'ASC');

        if (null === $anchor) {
            $qb->andWhere('s.planAnchorDate IS NULL');
        } else {
            $qb->andWhere('s.planAnchorDate = :anchor')
                ->setParameter('anchor', $anchor, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Plans actuellement posés sur le calendrier de l'utilisateur (au moins une
     * séance datée en provient), dédupliqués et triés par titre. Alimente le
     * retrait rapide d'un plan instancié depuis le calendrier.
     *
     * @return list<PlanTemplate>
     */
    public function findInstantiatedPlansForOwner(User $owner): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('p')
            ->distinct()
            ->from(PlanTemplate::class, 'p')
            ->innerJoin(ScheduledWorkout::class, 's', 'WITH', 's.sourcePlanTemplate = p')
            ->andWhere('s.owner = :owner')
            ->setParameter('owner', $owner)
            ->orderBy('p.title', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Le plan **en cours** chez un utilisateur : l'instanciation (trame + ancre)
     * dont les séances datées encadrent `$today`, la plus récemment commencée si
     * deux se chevauchent. null quand aucun plan ne court aujourd'hui — un plan
     * terminé hier n'est plus « en cours », et la fenêtre « Plan » des courbes de
     * progression disparaît avec lui.
     *
     * Une instanciation se reconnaît à sa paire (trame, ancre), comme dans
     * `findPlanAnchorsForOwner()` : la même trame posée deux fois fait deux plans.
     * Ses bornes sont celles de ses séances datées, pas une durée recalculée
     * depuis la trame, qui a pu changer depuis.
     *
     * `anchor` est le lundi de la semaine 1 (null sur une pose d'avant l'ancre).
     *
     * @return array{template: PlanTemplate, start: \DateTimeImmutable, end: \DateTimeImmutable, anchor: \DateTimeImmutable|null}|null
     */
    public function findCurrentPlanRun(User $owner, \DateTimeImmutable $today): ?array
    {
        $rows = $this->createQueryBuilder('s')
            ->select(
                'IDENTITY(s.sourcePlanTemplate) AS templateId',
                'MIN(s.scheduledDate) AS firstDate',
                'MAX(s.scheduledDate) AS lastDate',
                's.planAnchorDate AS anchor',
            )
            ->andWhere('s.owner = :owner')
            ->andWhere('s.sourcePlanTemplate IS NOT NULL')
            ->groupBy('s.sourcePlanTemplate')
            ->addGroupBy('s.planAnchorDate')
            ->having('MIN(s.scheduledDate) <= :today')
            ->andHaving('MAX(s.scheduledDate) >= :today')
            ->setParameter('owner', $owner)
            ->setParameter('today', $today, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE)
            ->orderBy('firstDate', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult();

        if ([] === $rows) {
            return null;
        }

        $template = $this->getEntityManager()->find(PlanTemplate::class, (int) $rows[0]['templateId']);
        $start = self::asDate($rows[0]['firstDate']);
        $end = self::asDate($rows[0]['lastDate']);

        if (null === $template || null === $start || null === $end) {
            return null;
        }

        return ['template' => $template, 'start' => $start, 'end' => $end, 'anchor' => self::asDate($rows[0]['anchor'])];
    }

    /**
     * Séances datées issues d'une case précise du plan. Sert au retrait d'une case :
     * on retire les séances encore PLANNED, on préserve celles DONE/MISSED.
     *
     * @return list<ScheduledWorkout>
     */
    public function findBySourcePlanItem(PlanItem $item): array
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.sourcePlanItem = :item')
            ->setParameter('item', $item)
            ->getQuery()
            ->getResult();
    }

    /**
     * Séances datées qui pointent CETTE séance elle-même (#113) : les poses
     * directes à l'agenda, qui ne forkent pas et suivent donc chaque
     * modification. Les séances issues d'un plan pointent une copie locale et
     * n'entrent pas dans ce compte. Tous statuts, et les faites à part : elles
     * relisent elles aussi le prescrit vivant, si bien que modifier la séance
     * change ce que leur comparaison prévu/réalisé affiche. Le compositeur le dit.
     *
     * Portée = le propriétaire de la séance, comme `findDoneInLineage`.
     *
     * @return array{total: int, done: int}
     */
    public function directPoseCounts(Workout $workout): array
    {
        $owner = $workout->getOwner();
        if (null === $owner) {
            return ['total' => 0, 'done' => 0];
        }

        /** @var array{total: int|string|null, done: int|string|null} $row */
        $row = $this->createQueryBuilder('s')
            ->select('COUNT(s.id) AS total', 'SUM(CASE WHEN s.status = :done THEN 1 ELSE 0 END) AS done')
            ->andWhere('s.workout = :workout')
            ->andWhere('s.owner = :owner')
            ->setParameter('workout', $workout)
            ->setParameter('owner', $owner)
            ->setParameter('done', ScheduledStatus::DONE)
            ->getQuery()
            ->getSingleResult();

        return ['total' => (int) $row['total'], 'done' => (int) $row['done']];
    }

    /**
     * Date de la dernière séance FAITE de chacune de ces séances (copies locales de
     * plan, en pratique), en une requête. L'outil de progression du plan (#110)
     * laisse ces cases telles quelles : leur prescrit est celui qu'on a suivi, et
     * `LogComparator` compare le réalisé à lui.
     *
     * @param list<int> $workoutIds
     *
     * @return array<int, \DateTimeImmutable> id de séance → date de la dernière faite
     */
    public function lastDoneDateByWorkout(array $workoutIds): array
    {
        if ([] === $workoutIds) {
            return [];
        }

        /** @var list<array{workoutId: int|string, last: string}> $rows */
        $rows = $this->createQueryBuilder('s')
            ->select('IDENTITY(s.workout) AS workoutId', 'MAX(s.scheduledDate) AS last')
            ->andWhere('s.workout IN (:ids)')
            ->andWhere('s.status = :done')
            ->setParameter('ids', $workoutIds)
            ->setParameter('done', ScheduledStatus::DONE)
            ->groupBy('s.workout')
            ->getQuery()
            ->getArrayResult();

        $dates = [];
        foreach ($rows as $row) {
            $dates[(int) $row['workoutId']] = new \DateTimeImmutable($row['last']);
        }

        return $dates;
    }

    /**
     * Séances **faites** de la lignée d'une séance de bibliothèque, la plus
     * récente d'abord : celles qui pointent une de ses copies de plan
     * (`w.origin`) et celles qui la pointent directement (pose au calendrier,
     * qui ne forke pas).
     *
     * Portée = le propriétaire de la séance, comme le compositeur : un coach qui
     * ouvre la séance de son athlète lit les réalisations de l'athlète.
     *
     * @return list<ScheduledWorkout>
     */
    public function findDoneInLineage(Workout $origin, ?int $limit = null): array
    {
        $owner = $origin->getOwner();
        if (null === $owner) {
            return [];
        }

        return $this->createQueryBuilder('s')
            ->addSelect('w', 'pt')
            ->join('s.workout', 'w')
            ->leftJoin('s.sourcePlanTemplate', 'pt')
            ->andWhere('s.owner = :owner')
            ->andWhere('s.status = :done')
            ->andWhere('w = :origin OR w.origin = :origin')
            ->setParameter('owner', $owner)
            ->setParameter('done', ScheduledStatus::DONE)
            ->setParameter('origin', $origin)
            ->orderBy('s.scheduledDate', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Date de la dernière séance faite, par racine de lignée, pour toute la
     * bibliothèque d'un propriétaire. Une seule requête d'agrégat : la palette
     * de l'éditeur de plan l'affiche sur chaque carte sans N+1.
     *
     * @return array<int, \DateTimeImmutable> id de la séance de bibliothèque → date
     */
    public function lastDoneDateByLineage(User $owner): array
    {
        /** @var list<array{root: int|string, last: string}> $rows */
        $rows = $this->createQueryBuilder('s')
            ->select('COALESCE(IDENTITY(w.origin), w.id) AS root', 'MAX(s.scheduledDate) AS last')
            ->join('s.workout', 'w')
            ->andWhere('s.owner = :owner')
            ->andWhere('s.status = :done')
            ->setParameter('owner', $owner)
            ->setParameter('done', ScheduledStatus::DONE)
            ->groupBy('root')
            ->getQuery()
            ->getArrayResult();

        $dates = [];
        foreach ($rows as $row) {
            $dates[(int) $row['root']] = new \DateTimeImmutable($row['last']);
        }

        return $dates;
    }

    /**
     * La dernière séance faite de chaque lignée d'un propriétaire, réalisé et
     * programme chargés : de quoi dire, sur chaque carte de la palette, combien
     * d'exercices ont été faits hors programme la dernière fois (`OffProgramRecap`).
     *
     * Même regroupement par racine que `lastDoneDateByLineage()`. Borné à UNE
     * séance par racine, chargée en trois requêtes (la séance, son réalisé, son
     * programme) plutôt qu'à la demande carte par carte.
     *
     * @return array<int, ScheduledWorkout> id de la séance de bibliothèque → dernière séance faite
     */
    public function findLatestDoneByLineageWithLog(User $owner): array
    {
        $latestDate = $this->createQueryBuilder('s2')
            ->select('MAX(s2.scheduledDate)')
            ->join('s2.workout', 'w2')
            ->andWhere('s2.owner = :owner')
            ->andWhere('s2.status = :done')
            ->andWhere('COALESCE(IDENTITY(w2.origin), w2.id) = COALESCE(IDENTITY(w.origin), w.id)');

        /** @var list<ScheduledWorkout> $sessions */
        $sessions = $this->createQueryBuilder('s')
            ->addSelect('w')
            ->join('s.workout', 'w')
            ->andWhere('s.owner = :owner')
            ->andWhere('s.status = :done')
            ->andWhere('s.scheduledDate = ('.$latestDate->getDQL().')')
            ->setParameter('owner', $owner)
            ->setParameter('done', ScheduledStatus::DONE)
            ->orderBy('s.id', 'DESC')
            ->getQuery()
            ->getResult();

        // Deux séances le même jour : la plus récemment créée l'emporte, comme
        // dans `findDoneInLineage()` (tri date puis id décroissants).
        $byRoot = [];
        foreach ($sessions as $session) {
            $workout = $session->getWorkout();
            if (null === $workout) {
                continue;
            }
            $root = (int) ($workout->getOrigin()?->getId() ?? $workout->getId());
            $byRoot[$root] ??= $session;
        }

        if ([] !== $byRoot) {
            $em = $this->getEntityManager();
            // Le réalisé, collections initialisées d'un coup.
            $em->createQueryBuilder()
                ->select('s', 'l', 'ls', 'le')
                ->from(ScheduledWorkout::class, 's')
                ->leftJoin('s.loggedExercises', 'l')
                ->leftJoin('l.loggedSets', 'ls')
                ->leftJoin('l.exercise', 'le')
                ->andWhere('s IN (:sessions)')
                ->setParameter('sessions', array_values($byRoot))
                ->getQuery()
                ->getResult();
            // Le programme que l'appariement relit.
            $em->createQueryBuilder()
                ->select('w', 'b', 'p', 'pe')
                ->from(Workout::class, 'w')
                ->leftJoin('w.blocks', 'b')
                ->leftJoin('b.prescribedExercises', 'p')
                ->leftJoin('p.exercise', 'pe')
                ->andWhere('w IN (:workouts)')
                ->setParameter('workouts', array_map(static fn (ScheduledWorkout $s): ?Workout => $s->getWorkout(), array_values($byRoot)))
                ->getQuery()
                ->getResult();
        }

        return $byRoot;
    }

    /**
     * Le ressenti effectif d'un lot de séances, en une requête : la saisie
     * Kadens si elle existe, sinon les activités rattachées (cf. `SessionRating`).
     *
     * Seules les séances **faites** répondent : une note n'a de sens que sur une
     * séance qui a eu lieu, et elle survit à un statut repassé à « prévue » sans
     * s'afficher. Une séance faite sans aucune note est absente du tableau.
     *
     * @param list<int> $ids
     *
     * @return array<int, SessionRating> id de la séance → ressenti
     */
    public function ratingsFor(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $rows = $this->ratingQuery()
            ->andWhere('s.id IN (:ids)')
            ->setParameter('ids', array_values(array_unique($ids)))
            ->getQuery()
            ->getArrayResult();

        $ratings = [];
        foreach ($rows as $row) {
            $rating = self::ratingOf($row);
            if (!$rating->isEmpty()) {
                $ratings[(int) $row['id']] = $rating;
            }
        }

        return $ratings;
    }

    /**
     * Toutes les séances faites d'une fenêtre, notées ou non, avec leur ressenti
     * effectif : une ligne scalaire par séance. C'est la matière des statistiques
     * de ressenti, y compris le taux de séances notées — d'où les séances sans
     * note, qui en sont le dénominateur.
     *
     * @return list<array{date: \DateTimeImmutable, rating: SessionRating}>
     */
    public function doneRatingsForOwner(User $owner, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end): array
    {
        $qb = $this->ratingQuery()
            ->andWhere('s.owner = :owner')
            ->setParameter('owner', $owner)
            ->orderBy('s.scheduledDate', 'ASC');
        $this->applyDateWindow($qb, $start, $end);

        return array_values(array_map(static fn (array $row): array => [
            'date' => self::asDate($row['date']) ?? throw new \UnexpectedValueException('Séance faite sans date.'),
            'rating' => self::ratingOf($row),
        ], $qb->getQuery()->getArrayResult()));
    }

    /**
     * Les `limit` derniers ressentis de chaque lignée d'une bibliothèque, du plus
     * récent au plus ancien : la palette de l'éditeur de plan montre « comment
     * ça s'est passé » sur chaque carte sans N+1. Seules les séances notées
     * comptent ; la coupe par lignée se fait en PHP, MariaDB 10.4 n'ayant pas de
     * fenêtrage commode à exprimer en DQL.
     *
     * @return array<int, list<array{id: int, date: \DateTimeImmutable, rating: SessionRating}>> racine → ressentis
     */
    public function recentRatingsByLineage(User $owner, int $limit = 5): array
    {
        $rows = $this->ratingQuery()
            ->addSelect('COALESCE(IDENTITY(w.origin), w.id) AS root')
            ->join('s.workout', 'w')
            ->andWhere('s.owner = :owner')
            ->setParameter('owner', $owner)
            ->addGroupBy('root')
            ->orderBy('s.scheduledDate', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->getQuery()
            ->getArrayResult();

        $byRoot = [];
        foreach ($rows as $row) {
            $root = (int) $row['root'];
            $rating = self::ratingOf($row);
            if ($rating->isEmpty() || \count($byRoot[$root] ?? []) >= $limit) {
                continue;
            }

            $byRoot[$root][] = [
                'id' => (int) $row['id'],
                'date' => self::asDate($row['date']) ?? throw new \UnexpectedValueException('Séance faite sans date.'),
                'rating' => $rating,
            ];
        }

        return $byRoot;
    }

    /**
     * Le socle des lectures de ressenti : une ligne par séance faite, sa saisie
     * propre et le pire de ses activités rattachées (forme la plus basse,
     * difficulté la plus haute). Jointure non mappée : `ImportedActivity` pointe
     * la séance, la séance ne connaît pas ses activités.
     */
    private function ratingQuery(): QueryBuilder
    {
        return $this->createQueryBuilder('s')
            ->select(
                's.id AS id',
                's.scheduledDate AS date',
                's.feeling AS ownFeeling',
                's.sessionRpe AS ownRpe',
                'MIN(a.feeling) AS activityFeeling',
                'MAX(a.sessionRpe) AS activityRpe',
            )
            ->leftJoin(ImportedActivity::class, 'a', 'WITH', 'a.scheduledWorkout = s')
            ->andWhere('s.status = :ratedStatus')
            ->setParameter('ratedStatus', ScheduledStatus::DONE)
            ->groupBy('s.id')
            ->addGroupBy('s.scheduledDate')
            ->addGroupBy('s.feeling')
            ->addGroupBy('s.sessionRpe');
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function ratingOf(array $row): SessionRating
    {
        $own = [self::intOrNull($row['ownFeeling']), self::intOrNull($row['ownRpe'])];
        $activity = [self::intOrNull($row['activityFeeling']), self::intOrNull($row['activityRpe'])];

        return new SessionRating(
            $own[0] ?? $activity[0],
            $own[1] ?? $activity[1],
            (null === $own[0] && null !== $activity[0]) || (null === $own[1] && null !== $activity[1]),
        );
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * Ajoute les bornes de date d'une fenêtre de statistiques, chacune
     * indépendamment facultative.
     *
     * Deux clauses `>=` / `<=` plutôt qu'un `BETWEEN` : la fenêtre « depuis le
     * début » n'a pas de borne basse, et un `BETWEEN` obligerait à lui inventer
     * une date de départ. Le type DATE_IMMUTABLE est passé explicitement — sans
     * lui, Doctrine sérialiserait l'heure et une séance du jour même, comparée à
     * une fin de journée à 23:59:59, tomberait du bon côté par chance plutôt que
     * par contrat.
     */
    private function applyDateWindow(QueryBuilder $qb, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end): void
    {
        if (null !== $start) {
            $qb->andWhere('s.scheduledDate >= :windowStart')
                ->setParameter('windowStart', $start, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE);
        }

        if (null !== $end) {
            $qb->andWhere('s.scheduledDate <= :windowEnd')
                ->setParameter('windowEnd', $end, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE);
        }
    }

    /**
     * @param list<array{status: mixed, cnt: mixed}> $rows
     *
     * @return array<string, int>
     */
    private function mapStatusCounts(array $rows): array
    {
        $counts = $this->emptyStatusCounts();
        foreach ($rows as $row) {
            $counts[$this->statusValue($row['status'])] += (int) $row['cnt'];
        }

        return $counts;
    }

    /**
     * Base à zéro pour tous les statuts, dans l'ordre de l'enum.
     *
     * @return array<string, int>
     */
    private function emptyStatusCounts(): array
    {
        $counts = [];
        foreach (\App\Enum\ScheduledStatus::cases() as $status) {
            $counts[$status->value] = 0;
        }

        return $counts;
    }

    /**
     * Normalise la valeur de statut renvoyée par DQL (enum ou chaîne backing).
     */
    private function statusValue(mixed $status): string
    {
        return $status instanceof \App\Enum\ScheduledStatus ? $status->value : (string) $status;
    }
}
