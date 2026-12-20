<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Badges (#145) : la partie de la séance est figée sur l'exercice réalisé.
 * Le réalisé existant la reprend de son bloc tant que le lien au programme
 * tient encore ; un lien déjà perdu reste à NULL (compte comme entraînement).
 */
final class Version20261220100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'LoggedExercise.blockRole, repris du bloc de la ligne du programme';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE logged_exercise ADD block_role VARCHAR(16) DEFAULT NULL');
        $this->addSql('UPDATE logged_exercise le
            JOIN prescribed_exercise pe ON pe.id = le.source_prescribed_exercise_id
            JOIN block b ON b.id = pe.block_id
            SET le.block_role = b.role');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE logged_exercise DROP block_role');
    }
}
