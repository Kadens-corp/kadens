<?php

namespace App\Entity;

use App\Repository\BadgeAwardRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un badge personnel gagné (#145) : une ligne par badge, par personne et par
 * niveau. Un palier atteint au niveau 3 a donc trois lignes, chacune avec sa
 * date : avoir 200 séances implique le niveau 100, qui garde la sienne. Le
 * badge d'anniversaire suit la même forme, le niveau compte les années.
 *
 * **Un badge reste gagné tant que sa preuve existe.** Chaque évaluation refait
 * le calcul depuis le réalisé (`BadgeAwarder`) : une preuve disparue (séance
 * supprimée) que rien ne remplace pose `revokedAt`, et la ligne reste. On ne
 * supprime jamais une attribution, une correction en base ne casse rien.
 *
 * Les titres ne passent pas par ici : ils vivent dans une ligue (`TitleReign`).
 */
#[ORM\Entity(repositoryClass: BadgeAwardRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_badge_award', columns: ['user_id', 'badge_id', 'level'])]
#[ORM\Index(name: 'idx_badge_award_celebration', columns: ['user_id', 'celebrated_at'])]
class BadgeAward
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Badge $badge;

    /** 1 pour un badge sans niveau ; le rang du palier, ou le nombre d'années. */
    #[ORM\Column(type: Types::SMALLINT)]
    private int $level;

    /** Le moment du gain, lu sur la preuve (début réel de la séance), jamais sur l'heure du calcul. */
    #[ORM\Column]
    private \DateTimeImmutable $awardedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    /**
     * Le déblocage a été montré (écran web ou animation mobile). Null = à
     * célébrer : c'est la file que lit l'écran de déblocage.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $celebratedAt = null;

    /**
     * Ce qui a fait gagner le badge : uuid des séances, `activity:<id>` des
     * sorties importées, `goal:<id>` d'un objectif.
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $proof = [];

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param list<string> $proof */
    public function __construct(User $user, Badge $badge, int $level, \DateTimeImmutable $awardedAt, array $proof)
    {
        $this->user = $user;
        $this->badge = $badge;
        $this->level = $level;
        $this->awardedAt = self::stored($awardedAt);
        $this->proof = $proof;
        $this->createdAt = new \DateTimeImmutable();
    }

    /**
     * Les instants se stockent dans le fuseau du serveur (UTC), comme partout
     * dans l'app : les règles raisonnent à l'heure de Paris, la base non.
     */
    private static function stored(\DateTimeImmutable $instant): \DateTimeImmutable
    {
        return $instant->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getBadge(): Badge
    {
        return $this->badge;
    }

    public function getLevel(): int
    {
        return $this->level;
    }

    public function getAwardedAt(): \DateTimeImmutable
    {
        return $this->awardedAt;
    }

    public function setAwardedAt(\DateTimeImmutable $awardedAt): static
    {
        $this->awardedAt = self::stored($awardedAt);

        return $this;
    }

    public function getRevokedAt(): ?\DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function setRevokedAt(?\DateTimeImmutable $revokedAt): static
    {
        $this->revokedAt = null === $revokedAt ? null : self::stored($revokedAt);

        return $this;
    }

    public function isRevoked(): bool
    {
        return null !== $this->revokedAt;
    }

    public function getCelebratedAt(): ?\DateTimeImmutable
    {
        return $this->celebratedAt;
    }

    public function setCelebratedAt(?\DateTimeImmutable $celebratedAt): static
    {
        $this->celebratedAt = null === $celebratedAt ? null : self::stored($celebratedAt);

        return $this;
    }

    /** @return list<string> */
    public function getProof(): array
    {
        return $this->proof;
    }

    /** @param list<string> $proof */
    public function setProof(array $proof): static
    {
        $this->proof = $proof;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
