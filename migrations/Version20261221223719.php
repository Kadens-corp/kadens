<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Une page du site ouverte un jour donné (#145), pour les badges de type `visit`.
 */
final class Version20261221223719 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Badges : pages ouvertes, une ligne par personne, page et jour';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE page_visit (id INT AUTO_INCREMENT NOT NULL, page VARCHAR(40) NOT NULL, day DATE NOT NULL, visited_at DATETIME NOT NULL, user_id INT NOT NULL, INDEX IDX_25FF16EFA76ED395 (user_id), UNIQUE INDEX uniq_page_visit (user_id, page, day), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE page_visit ADD CONSTRAINT FK_25FF16EFA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE page_visit DROP FOREIGN KEY FK_25FF16EFA76ED395');
        $this->addSql('DROP TABLE page_visit');
    }
}
