<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\BackTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Le jeton `?from=` vient de la barre d'adresse : n'importe qui peut y écrire
 * n'importe quoi, et une URL vieillie ou tronquée y arrive toute seule. Ce qui
 * est vérifié ici, c'est donc la frontière, pas la logique — un jeton illisible
 * doit se lire comme une absence, jamais produire une page cassée ni une route
 * qu'on n'a pas prévue.
 */
final class BackTargetTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function validTokens(): iterable
    {
        yield 'plan' => ['plan-12', BackTarget::PLAN, '12'];
        // Le piège de l'alternance : `plan-edit-12` ne doit pas se lire comme un
        // plan dont l'identifiant serait « edit-12 ».
        yield 'éditeur de plan' => ['plan-edit-12', BackTarget::PLAN_EDIT, '12'];
        yield 'semaine' => ['cal-week-2026-08-10', BackTarget::CAL_WEEK, '2026-08-10'];
        yield 'fiche athlète' => ['athlete-7', BackTarget::ATHLETE, '7'];
        // Même piège d'alternance que `plan-edit` : `athlete-log-7` n'est pas un
        // athlète dont l'identifiant serait « log-7 ».
        yield 'journal d\'un athlète' => ['athlete-log-7', BackTarget::ATHLETE_LOG, '7'];
        // L'agenda d'un athlète porte deux clés, gardées ensemble dans la valeur.
        yield 'agenda d\'un athlète' => ['athlete-cal-7-2026-08-10', BackTarget::ATHLETE_CAL, '7-2026-08-10'];
        yield 'semaine de sa fiche' => ['athlete-week-7-2026-08-10', BackTarget::ATHLETE_WEEK, '7-2026-08-10'];
        yield 'programmation d\'un athlète' => ['athlete-program-7', BackTarget::ATHLETE_PROGRAM, '7'];
        // Le seul contexte sans identifiant : mon journal, il n'y en a qu'un.
        yield 'mon journal' => ['log', BackTarget::LOG, ''];
        yield 'mois' => ['cal-month-2026-08', BackTarget::CAL_MONTH, '2026-08'];
    }

    #[DataProvider('validTokens')]
    public function testReadsAKnownToken(string $raw, string $kind, string $value): void
    {
        $target = BackTarget::parse($raw);

        self::assertNotNull($target);
        self::assertSame($kind, $target->kind);
        self::assertSame($value, $target->value);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function rejectedTokens(): iterable
    {
        yield 'absent' => [null];
        yield 'vide' => [''];
        yield 'type inconnu' => ['workout-12'];
        yield 'identifiant non numérique' => ['plan-abc'];
        yield 'identifiant manquant' => ['plan-'];
        // Le format est bon, la date n'existe pas. Sans le filtre, la route se
        // génèrerait (son requirement est la même regex) et c'est le calendrier
        // qui planterait à l'arrivée.
        yield 'mois impossible' => ['cal-month-2026-13'];
        yield 'jour impossible' => ['cal-week-2026-02-31'];
        yield 'date au mauvais format' => ['cal-week-2026-8-10'];
        // Le jeton ne porte jamais d'URL : rien de ce qui ressemble à une
        // destination ne doit passer, sinon il deviendrait une redirection ouverte.
        yield 'url absolue' => ['https://exemple.test/'];
        yield 'chemin' => ['/workout/12'];
        yield 'jeton avec suffixe' => ['plan-12-bis'];
        yield 'athlète sans identifiant' => ['athlete-'];
        yield 'athlète non numérique' => ['athlete-moi'];
        yield 'agenda sans semaine' => ['athlete-cal-7'];
        yield 'agenda sans athlète' => ['athlete-cal-2026-08-10'];
        yield 'agenda à jour impossible' => ['athlete-cal-7-2026-02-31'];
        // « log » est le type nu ; « log-3 » n'est pas un journal numéroté.
        yield 'journal numéroté' => ['log-3'];
    }

    #[DataProvider('rejectedTokens')]
    public function testRejectsAnythingElse(?string $raw): void
    {
        self::assertNull(BackTarget::parse($raw));
    }

    public function testTokenIsReadBackByParse(): void
    {
        // Émission et lecture sont deux moitiés d'un même format : le jour où
        // l'une bouge sans l'autre, tous les retours retombent silencieusement
        // sur leur repli et personne ne voit d'erreur.
        $cases = [
            [BackTarget::PLAN, 12],
            [BackTarget::PLAN_EDIT, 12],
            [BackTarget::CAL_MONTH, '2026-08'],
            [BackTarget::ATHLETE, 7],
            [BackTarget::ATHLETE_LOG, 7],
            [BackTarget::ATHLETE_PROGRAM, 7],
            [BackTarget::ATHLETE_WEEK, '7-2026-08-10'],
            // Sans valeur : `token()` doit rendre le type nu, pas « log- », que
            // `parse()` rejetterait.
            [BackTarget::LOG, ''],
        ];

        foreach ($cases as [$kind, $value]) {
            $target = BackTarget::parse(BackTarget::token($kind, $value));

            self::assertNotNull($target, \sprintf('Le jeton « %s » n\'est pas relu.', $kind));
            self::assertSame($kind, $target->kind);
        }
    }

    /**
     * Les jours que montre une vue calendrier : de quoi savoir si un geste fait
     * dans la vue (déplacer, placer un plan) y reste visible.
     *
     * @return iterable<string, array{string, ?string, ?string}>
     */
    public static function calendarSpans(): iterable
    {
        yield 'semaine, depuis son lundi' => ['cal-week-2026-03-09', '2026-03-09', '2026-03-15'];
        yield 'semaine, depuis un autre jour' => ['cal-week-2026-03-11', '2026-03-09', '2026-03-15'];
        yield 'agenda d\'athlète' => ['athlete-cal-7-2026-03-11', '2026-03-09', '2026-03-15'];
        yield 'semaine de la fiche' => ['athlete-week-7-2026-03-11', '2026-03-09', '2026-03-15'];
        yield 'mois de février' => ['cal-month-2026-02', '2026-02-01', '2026-02-28'];
        yield 'hors calendrier' => ['plan-12', null, null];
    }

    #[DataProvider('calendarSpans')]
    public function testCalendarSpan(string $raw, ?string $from, ?string $to): void
    {
        $span = BackTarget::parse($raw)?->calendarSpan();

        self::assertSame($from, $span ? $span[0]->format('Y-m-d') : null);
        self::assertSame($to, $span ? $span[1]->format('Y-m-d') : null);
    }
}
