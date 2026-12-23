<?php

declare(strict_types=1);

namespace App\Service\Badge;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Le temps des badges (#145) : le lancement, et l'heure locale.
 *
 * **Pas de rétroactivité.** Seul ce qui est fait à partir du lancement compte,
 * tout le monde repart de zéro (choix des membres de Kadens, qui remplace la
 * rétroactivité prévue par l'issue). Lancement vide = badges éteints.
 *
 * **Les badges à date ou à heure se jugent en heure de Paris.** Le serveur et
 * le mobile horodatent en UTC : une séance commencée à 23 h 30 le 31 décembre à
 * Paris est à 22 h 30 UTC, et c'est bien encore le 31. Les utilisateurs sont en
 * France, un fuseau par compte attendra qu'il y en ait ailleurs.
 */
final class BadgeClock
{
    public const string TIMEZONE = 'Europe/Paris';

    private readonly ?\DateTimeImmutable $launch;

    private readonly \DateTimeZone $zone;

    public function __construct(
        #[Autowire('%env(APP_BADGES_LAUNCH)%')] string $launch,
        private readonly ?\DateTimeImmutable $now = null,
    ) {
        $this->zone = new \DateTimeZone(self::TIMEZONE);
        $parsed = '' === trim($launch) ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', trim($launch), $this->zone);
        $this->launch = false === $parsed ? null : $parsed;
    }

    public function isEnabled(): bool
    {
        return null !== $this->launch;
    }

    /** Minuit, heure de Paris, le jour du lancement. */
    public function launch(): ?\DateTimeImmutable
    {
        return $this->launch;
    }

    public function now(): \DateTimeImmutable
    {
        return ($this->now ?? new \DateTimeImmutable())->setTimezone($this->zone);
    }

    /** L'instant, lu à l'heure de Paris. */
    public function local(\DateTimeImmutable $instant): \DateTimeImmutable
    {
        return $instant->setTimezone($this->zone);
    }

    public function zone(): \DateTimeZone
    {
        return $this->zone;
    }

    /** Un jour du calendrier (date sans heure), posé à midi à Paris. */
    public function noonOf(\DateTimeImmutable $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day->format('Y-m-d').' 12:00:00', $this->zone);
    }
}
