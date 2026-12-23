<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Badges (#145) : le catalogue, les attributions personnelles, les ligues et
 * les règnes de titre. La seule ligue de la v1, « Kadens Bêta », est créée ici ;
 * ses membres s'ajoutent par `app:league:member`.
 */
final class Version20261220214737 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Badges : catalogue, attributions, ligues, règnes de titre, ligue Kadens Bêta';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE badge (id INT AUTO_INCREMENT NOT NULL, badge_key VARCHAR(64) NOT NULL, family VARCHAR(16) NOT NULL, rule VARCHAR(32) NOT NULL, params JSON NOT NULL, tiers JSON DEFAULT NULL, name VARCHAR(80) NOT NULL, description VARCHAR(255) NOT NULL, unit VARCHAR(40) DEFAULT NULL, unit_scale INT DEFAULT 1 NOT NULL, secret TINYINT DEFAULT 0 NOT NULL, active TINYINT DEFAULT 1 NOT NULL, position INT DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, UNIQUE INDEX uniq_badge_key (badge_key), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE badge_award (id INT AUTO_INCREMENT NOT NULL, level SMALLINT NOT NULL, awarded_at DATETIME NOT NULL, revoked_at DATETIME DEFAULT NULL, celebrated_at DATETIME DEFAULT NULL, proof JSON NOT NULL, created_at DATETIME NOT NULL, user_id INT NOT NULL, badge_id INT NOT NULL, INDEX IDX_EE9488CBA76ED395 (user_id), INDEX IDX_EE9488CBF7A2C2FC (badge_id), INDEX idx_badge_award_celebration (user_id, celebrated_at), UNIQUE INDEX uniq_badge_award (user_id, badge_id, level), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE league (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(80) NOT NULL, slug VARCHAR(80) NOT NULL, created_at DATETIME NOT NULL, UNIQUE INDEX uniq_league_slug (slug), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE league_membership (id INT AUTO_INCREMENT NOT NULL, joined_at DATETIME NOT NULL, left_at DATETIME DEFAULT NULL, league_id INT NOT NULL, user_id INT NOT NULL, INDEX IDX_E7C6620F58AFC4DE (league_id), INDEX IDX_E7C6620FA76ED395 (user_id), UNIQUE INDEX uniq_league_member (league_id, user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE title_reign (id INT AUTO_INCREMENT NOT NULL, value DOUBLE PRECISION NOT NULL, since DATETIME NOT NULL, until DATETIME DEFAULT NULL, proof JSON NOT NULL, celebrated_at DATETIME DEFAULT NULL, league_id INT NOT NULL, badge_id INT NOT NULL, holder_id INT NOT NULL, INDEX IDX_4E89B46458AFC4DE (league_id), INDEX IDX_4E89B464F7A2C2FC (badge_id), INDEX idx_title_reign_current (league_id, badge_id, until), INDEX idx_title_reign_holder (holder_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE badge_award ADD CONSTRAINT FK_EE9488CBA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE badge_award ADD CONSTRAINT FK_EE9488CBF7A2C2FC FOREIGN KEY (badge_id) REFERENCES badge (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE league_membership ADD CONSTRAINT FK_E7C6620F58AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE league_membership ADD CONSTRAINT FK_E7C6620FA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE title_reign ADD CONSTRAINT FK_4E89B46458AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE title_reign ADD CONSTRAINT FK_4E89B464F7A2C2FC FOREIGN KEY (badge_id) REFERENCES badge (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE title_reign ADD CONSTRAINT FK_4E89B464DEEE62D0 FOREIGN KEY (holder_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql("INSERT INTO league (name, slug, created_at) VALUES ('Kadens Bêta', 'kadens-beta', NOW())");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE badge_award DROP FOREIGN KEY FK_EE9488CBA76ED395');
        $this->addSql('ALTER TABLE badge_award DROP FOREIGN KEY FK_EE9488CBF7A2C2FC');
        $this->addSql('ALTER TABLE league_membership DROP FOREIGN KEY FK_E7C6620F58AFC4DE');
        $this->addSql('ALTER TABLE league_membership DROP FOREIGN KEY FK_E7C6620FA76ED395');
        $this->addSql('ALTER TABLE title_reign DROP FOREIGN KEY FK_4E89B46458AFC4DE');
        $this->addSql('ALTER TABLE title_reign DROP FOREIGN KEY FK_4E89B464F7A2C2FC');
        $this->addSql('ALTER TABLE title_reign DROP FOREIGN KEY FK_4E89B464DEEE62D0');
        $this->addSql('DROP TABLE badge');
        $this->addSql('DROP TABLE badge_award');
        $this->addSql('DROP TABLE league');
        $this->addSql('DROP TABLE league_membership');
        $this->addSql('DROP TABLE title_reign');
    }
}
