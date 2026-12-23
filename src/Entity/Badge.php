<?php

namespace App\Entity;

use App\Enum\BadgeFamily;
use App\Enum\BadgeRule;
use App\Repository\BadgeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un badge du catalogue (#145) : une ligne en base, jamais une classe.
 *
 * Le code porte des types de règles génériques (`BadgeRule`), la ligne choisit
 * le sien et lui passe ses paramètres. C'est ce qui permet d'avoir des badges
 * secrets alors que le dépôt est public : un secret n'existe qu'en base de prod
 * et dans `var/badges/` (sa ligne et son dessin), jamais dans `data/badges/`.
 *
 * La ligne se crée et se met à jour par `app:badges:import`, qui apparie sur
 * `badgeKey` (comme `refKey` pour les exercices) : la clé ne change plus une
 * fois posée, elle porte l'historique des attributions et des titres.
 *
 * Le dessin n'a pas de colonne, il suit une convention : `<clé>.svg`, ou
 * `<clé>-<niveau>.svg` pour un palier, dans le dossier de son catalogue
 * (`BadgeArtwork`).
 */
#[ORM\Entity(repositoryClass: BadgeRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_badge_key', columns: ['badge_key'])]
#[ORM\HasLifecycleCallbacks]
class Badge
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64)]
    private string $badgeKey;

    #[ORM\Column(length: 16, enumType: BadgeFamily::class)]
    private BadgeFamily $family;

    #[ORM\Column(length: 32, enumType: BadgeRule::class)]
    private BadgeRule $rule;

    /**
     * Les paramètres du type de règle (exos par `refKey`, date, heure, seuil...).
     *
     * @var array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $params = [];

    /**
     * Les seuils d'un palier, du bronze à la légende, dans l'unité de sa mesure
     * (kg pour un tonnage, mètres pour une distance, secondes pour une durée).
     * Une seule valeur pour un exploit à seuil (le total « 1000 livres »).
     *
     * @var list<float>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $tiers = null;

    #[ORM\Column(length: 80)]
    private string $name;

    #[ORM\Column(length: 255)]
    private string $description;

    /** L'unité des seuils telle qu'on la lit (« séances », « km », « t »). */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $unit = null;

    /**
     * Diviseur d'affichage des seuils : 1000 pour lire des kg en tonnes ou des
     * mètres en km, 3600 pour des secondes en heures.
     */
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    private int $unitScale = 1;

    /** Un secret ne quitte jamais le serveur avant d'être débloqué. */
    #[ORM\Column(options: ['default' => false])]
    private bool $secret = false;

    /** Un badge retiré du jeu n'est plus évalué, ses attributions restent. */
    #[ORM\Column(options: ['default' => true])]
    private bool $active = true;

    /** Rang d'affichage dans sa famille. */
    #[ORM\Column(options: ['default' => 0])]
    private int $position = 0;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    public function __construct(string $badgeKey, BadgeFamily $family, BadgeRule $rule, string $name, string $description)
    {
        $this->badgeKey = $badgeKey;
        $this->family = $family;
        $this->rule = $rule;
        $this->name = $name;
        $this->description = $description;
    }

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->createdAt ??= new \DateTimeImmutable();
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getBadgeKey(): string
    {
        return $this->badgeKey;
    }

    public function getFamily(): BadgeFamily
    {
        return $this->family;
    }

    public function setFamily(BadgeFamily $family): static
    {
        $this->family = $family;

        return $this;
    }

    public function getRule(): BadgeRule
    {
        return $this->rule;
    }

    public function setRule(BadgeRule $rule): static
    {
        $this->rule = $rule;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getParams(): array
    {
        return $this->params;
    }

    /** @param array<string, mixed> $params */
    public function setParams(array $params): static
    {
        $this->params = $params;

        return $this;
    }

    /** @return list<float>|null */
    public function getTiers(): ?array
    {
        return $this->tiers;
    }

    /** @param list<float>|null $tiers */
    public function setTiers(?array $tiers): static
    {
        $this->tiers = null === $tiers ? null : array_map(static fn (float $t): float => $t, $tiers);

        return $this;
    }

    public function isTiered(): bool
    {
        return BadgeFamily::TIER === $this->family;
    }

    /** Le seuil d'un niveau (1 = bronze), null au-delà du dernier. */
    public function thresholdOf(int $level): ?float
    {
        return $this->tiers[$level - 1] ?? null;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function setDescription(string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getUnit(): ?string
    {
        return $this->unit;
    }

    public function setUnit(?string $unit): static
    {
        $this->unit = $unit;

        return $this;
    }

    public function getUnitScale(): int
    {
        return $this->unitScale;
    }

    public function setUnitScale(int $unitScale): static
    {
        $this->unitScale = $unitScale > 0 ? $unitScale : 1;

        return $this;
    }

    public function isSecret(): bool
    {
        return $this->secret;
    }

    public function setSecret(bool $secret): static
    {
        $this->secret = $secret;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): static
    {
        $this->active = $active;

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): static
    {
        $this->position = $position;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
