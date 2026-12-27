<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Muscles principaux d'un exercice.
 *
 * Aucune reprise de données : vide, la colonne se lit « toutes les zones sont
 * principales » (Exercise::getPrimaryAreas), ce que l'app supposait jusqu'ici.
 * La bibliothèque globale se précise en relançant `app:import-exercises`.
 */
final class Version20261227120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Exercices : les muscles principaux parmi les zones travaillées';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE exercise ADD primary_areas LONGTEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE exercise DROP primary_areas');
    }
}
