<?php

declare(strict_types=1);

namespace App\Service\Kondenc;

use App\Service\Badge\BadgeClock;
use App\Service\StatsPeriod;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Quand le KondenC est ouvert, et quelle année il raconte (#142).
 *
 * **La seule écriture de la règle**, lue par la page et par tout ce qui y mène :
 * du 15 au 31 décembre l'année en cours, en janvier la précédente, fermé le
 * reste du temps. Pas d'archive : une édition passée ne se rouvre pas.
 *
 * `APP_KONDENC` passe devant le calendrier : `off` ferme tout, `on` ouvre toute
 * l'année (hors fenêtre, sur l'année en cours). Vide, `auto` ou une valeur
 * inconnue : le calendrier.
 *
 * Heure de Paris, comme les badges : le serveur est en UTC, et le KondenC doit
 * changer d'année à minuit chez ceux qui le lisent.
 */
final readonly class KondencWindow
{
    private const int OPENS_ON_DECEMBER = 15;

    /** La dernière édition présentée comme une bêta. */
    private const int LAST_BETA_YEAR = 2026;

    /** Ouvert ou fermé d'office, ou `null` : au calendrier de décider. */
    private ?bool $forced;

    public function __construct(
        private ?\DateTimeImmutable $now = null,
        #[Autowire('%env(APP_KONDENC)%')] string $mode = '',
    ) {
        $this->forced = '' === trim($mode) ? null : filter_var(trim($mode), \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE);
    }

    public function current(): ?KondencEdition
    {
        if (false === $this->forced) {
            return null;
        }

        $now = ($this->now ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone(BadgeClock::TIMEZONE));
        $year = (int) $now->format('Y');
        $month = (int) $now->format('n');

        if (1 === $month) {
            return new KondencEdition($year - 1, StatsPeriod::year($year - 1), false, $year - 1 <= self::LAST_BETA_YEAR);
        }

        if (true === $this->forced || (12 === $month && (int) $now->format('j') >= self::OPENS_ON_DECEMBER)) {
            return new KondencEdition($year, StatsPeriod::yearToDate($now), true, $year <= self::LAST_BETA_YEAR);
        }

        return null;
    }

    /** Le dernier jour où cette édition se lit, bornes incluses. */
    public static function closesOn(KondencEdition $edition): \DateTimeImmutable
    {
        return new \DateTimeImmutable(\sprintf('%d-01-31', $edition->year + 1));
    }

    /** Le premier jour de ses chiffres du moment : provisoires, puis définitifs. */
    public static function phaseStart(KondencEdition $edition): \DateTimeImmutable
    {
        return new \DateTimeImmutable($edition->ongoing
            ? \sprintf('%d-12-%02d', $edition->year, self::OPENS_ON_DECEMBER)
            : \sprintf('%d-01-01', $edition->year + 1));
    }
}
