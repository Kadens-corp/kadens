<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Un identifiant que le téléphone peut poser lui-même, hors réseau, sur les
 * plans, leurs cases, les séances et les exercices (Kadens Plan). Même recette
 * que la séance datée : colonne nullable, reprise, puis contrainte.
 */
final class Version20261227180000 extends AbstractMigration
{
    private const array TABLES = ['plan_template', 'plan_item', 'workout', 'exercise'];

    public function getDescription(): string
    {
        return 'Plans, cases, séances et exercices : un uuid, posable par le téléphone.';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            $this->addSql(sprintf('ALTER TABLE %s ADD uuid CHAR(36) DEFAULT NULL', $table));
            // UUID() est évalué ligne par ligne.
            $this->addSql(sprintf('UPDATE %s SET uuid = UUID() WHERE uuid IS NULL', $table));
            $this->addSql(sprintf('ALTER TABLE %s MODIFY uuid CHAR(36) NOT NULL', $table));
            $this->addSql(sprintf('CREATE UNIQUE INDEX uniq_%1$s_uuid ON %1$s (uuid)', $table));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            $this->addSql(sprintf('DROP INDEX uniq_%1$s_uuid ON %1$s', $table));
            $this->addSql(sprintf('ALTER TABLE %s DROP uuid', $table));
        }
    }
}
