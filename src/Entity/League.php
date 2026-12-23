<?php

namespace App\Entity;

use App\Repository\LeagueRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une ligue (#145) : un groupe fermé, en opt-in, où se disputent les titres.
 *
 * La liste des membres est la même pour tous, si bien qu'un titre n'a qu'un
 * détenteur par ligue (le cercle d'amis ne le permettait pas : A voit B et C,
 * B ne voit que C). Les autres badges restent personnels, sans ligue.
 *
 * v1 : une seule ligue, « Kadens Bêta », créée en SQL. Créer, rejoindre et
 * gérer des ligues depuis l'app viendra dans sa propre issue ; le modèle, lui,
 * existe dès maintenant.
 */
#[ORM\Entity(repositoryClass: LeagueRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_league_slug', columns: ['slug'])]
class League
{
    /** Un titre ne se dispute qu'à partir de trois membres. */
    public const int MIN_MEMBERS_FOR_TITLES = 3;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 80)]
    private string $name;

    #[ORM\Column(length: 80)]
    private string $slug;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @var Collection<int, LeagueMembership> */
    #[ORM\OneToMany(targetEntity: LeagueMembership::class, mappedBy: 'league', cascade: ['persist'], orphanRemoval: true)]
    private Collection $memberships;

    public function __construct(string $name, string $slug)
    {
        $this->name = $name;
        $this->slug = $slug;
        $this->createdAt = new \DateTimeImmutable();
        $this->memberships = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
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

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** @return Collection<int, LeagueMembership> */
    public function getMemberships(): Collection
    {
        return $this->memberships;
    }

    public function addMembership(LeagueMembership $membership): static
    {
        if (!$this->memberships->contains($membership)) {
            $this->memberships->add($membership);
        }

        return $this;
    }

    /**
     * Les membres présents : arrivés, pas encore partis.
     *
     * @return list<LeagueMembership>
     */
    public function activeMemberships(): array
    {
        return array_values($this->memberships->filter(
            static fn (LeagueMembership $m): bool => $m->isActive(),
        )->toArray());
    }

    public function titlesAreActive(): bool
    {
        return \count($this->activeMemberships()) >= self::MIN_MEMBERS_FOR_TITLES;
    }
}
