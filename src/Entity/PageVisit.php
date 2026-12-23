<?php

namespace App\Entity;

use App\Repository\PageVisitRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une page du site ouverte par quelqu'un, un jour donné (#145) : la preuve des
 * badges qui ne tiennent pas à une séance. Une ligne par personne, par page et
 * par jour, écrite par `PageVisits` et seulement pour les pages qui l'appellent :
 * ce n'est pas une mesure d'audience.
 */
#[ORM\Entity(repositoryClass: PageVisitRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_page_visit', columns: ['user_id', 'page', 'day'])]
class PageVisit
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 40)]
    private string $page;

    /** Le jour à Paris : c'est lui qui rend la ligne unique. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $day;

    /** La première ouverture du jour, en UTC comme partout. */
    #[ORM\Column]
    private \DateTimeImmutable $visitedAt;

    public function __construct(User $user, string $page, \DateTimeImmutable $day, \DateTimeImmutable $visitedAt)
    {
        $this->user = $user;
        $this->page = $page;
        $this->day = $day;
        $this->visitedAt = $visitedAt->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getPage(): string
    {
        return $this->page;
    }

    public function getDay(): \DateTimeImmutable
    {
        return $this->day;
    }

    public function getVisitedAt(): \DateTimeImmutable
    {
        return $this->visitedAt;
    }
}
