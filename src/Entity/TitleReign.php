<?php

namespace App\Entity;

use App\Repository\TitleReignRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un passage d'un titre entre les mains de quelqu'un, dans une ligue (#145).
 *
 * `until` null = le détenteur actuel, il n'y en a qu'un par titre et par ligue.
 * Un règne clos reste : c'est la trace « Ancien Squatteur, du 03/09 au 12/11 ».
 * Le détenteur garde le même règne tant qu'il améliore sa propre valeur, seule
 * la valeur et la preuve bougent.
 */
#[ORM\Entity(repositoryClass: TitleReignRepository::class)]
#[ORM\Index(name: 'idx_title_reign_current', columns: ['league_id', 'badge_id', 'until'])]
#[ORM\Index(name: 'idx_title_reign_holder', columns: ['holder_id'])]
class TitleReign
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private League $league;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Badge $badge;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $holder;

    /** La valeur du record, dans l'unité de sa mesure (kg, reps, secondes, mètres). */
    #[ORM\Column]
    private float $value;

    #[ORM\Column]
    private \DateTimeImmutable $since;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $until = null;

    /**
     * La séance ou la sortie qui porte la valeur.
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $proof = [];

    /** Le déblocage du titre a été montré à son détenteur. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $celebratedAt = null;

    /** @param list<string> $proof */
    public function __construct(League $league, Badge $badge, User $holder, float $value, \DateTimeImmutable $since, array $proof)
    {
        $this->league = $league;
        $this->badge = $badge;
        $this->holder = $holder;
        $this->value = $value;
        $this->since = self::stored($since);
        $this->proof = $proof;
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

    public function getLeague(): League
    {
        return $this->league;
    }

    public function getBadge(): Badge
    {
        return $this->badge;
    }

    public function getHolder(): User
    {
        return $this->holder;
    }

    public function getValue(): float
    {
        return $this->value;
    }

    public function setValue(float $value): static
    {
        $this->value = $value;

        return $this;
    }

    public function getSince(): \DateTimeImmutable
    {
        return $this->since;
    }

    public function getUntil(): ?\DateTimeImmutable
    {
        return $this->until;
    }

    public function setUntil(?\DateTimeImmutable $until): static
    {
        $this->until = null === $until ? null : self::stored($until);

        return $this;
    }

    public function isCurrent(): bool
    {
        return null === $this->until;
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

    public function getCelebratedAt(): ?\DateTimeImmutable
    {
        return $this->celebratedAt;
    }

    public function setCelebratedAt(?\DateTimeImmutable $celebratedAt): static
    {
        $this->celebratedAt = null === $celebratedAt ? null : self::stored($celebratedAt);

        return $this;
    }
}
