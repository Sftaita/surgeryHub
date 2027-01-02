<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * D-194 (lot 02b) — `free_schedule_post.converted_from_post_id` : le poste nominatif dont le poste libre a
 * pris la suite. Purement additive et nullable : le code antérieur ignore la colonne (D-187), et aucune
 * nouvelle valeur d'énumération n'est écrite.
 */
final class Version20270102100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'D-194 lot 02b — free_schedule_post.converted_from_post_id (additif).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE free_schedule_post ADD converted_from_post_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE free_schedule_post ADD CONSTRAINT FK_FREE_POST_CONVERTED_FROM FOREIGN KEY (converted_from_post_id) REFERENCES surgeon_schedule_post (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE free_schedule_post DROP FOREIGN KEY FK_FREE_POST_CONVERTED_FROM');
        $this->addSql('ALTER TABLE free_schedule_post DROP COLUMN converted_from_post_id');
    }
}
