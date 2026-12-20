<?php

namespace App\Entity;

use App\Repository\LeagueMembershipRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Être membre d'une ligue (#145), c'est participer : pas de réglage d'opt-out.
 * Quitter pose `leftAt` et fait perdre ses titres dans la ligue (avec la trace
 * « Ancien »), la ligne reste. Revenir rouvre la même ligne.
 */
#[ORM\Entity(repositoryClass: LeagueMembershipRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_league_member', columns: ['league_id', 'user_id'])]
class LeagueMembership
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'memberships')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private League $league;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column]
    private \DateTimeImmutable $joinedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $leftAt = null;

    public function __construct(League $league, User $user, ?\DateTimeImmutable $joinedAt = null)
    {
        $this->league = $league;
        $this->user = $user;
        $this->joinedAt = $joinedAt ?? new \DateTimeImmutable();
        $league->addMembership($this);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLeague(): League
    {
        return $this->league;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getJoinedAt(): \DateTimeImmutable
    {
        return $this->joinedAt;
    }

    public function setJoinedAt(\DateTimeImmutable $joinedAt): static
    {
        $this->joinedAt = $joinedAt;

        return $this;
    }

    public function getLeftAt(): ?\DateTimeImmutable
    {
        return $this->leftAt;
    }

    public function setLeftAt(?\DateTimeImmutable $leftAt): static
    {
        $this->leftAt = $leftAt;

        return $this;
    }

    public function isActive(): bool
    {
        return null === $this->leftAt;
    }
}
