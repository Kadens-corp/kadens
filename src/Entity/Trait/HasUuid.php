<?php

declare(strict_types=1);

namespace App\Entity\Trait;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * L'identité partagée avec Kadens Plan. Créé sur le site, l'objet reçoit la
 * sienne au constructeur ; créé sur le téléphone, il garde celle du téléphone,
 * et un envoi rejoué retombe sur la même ligne.
 */
trait HasUuid
{
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $uuid;

    public function getUuid(): Uuid
    {
        return $this->uuid;
    }

    public function setUuid(Uuid $uuid): static
    {
        $this->uuid = $uuid;

        return $this;
    }
}
