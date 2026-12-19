<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add named groups for chapters';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            $this->connection->getDatabasePlatform()->getName() !== 'mysql',
            'Migration can only be executed safely on \'mysql\'.'
        );

        $this->addSql(
            'CREATE TABLE chapter_group (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(255) NOT NULL, ' .
            'UNIQUE INDEX UNIQ_CHAPTER_GROUP_NAME (name), PRIMARY KEY(id)) ' .
            'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB'
        );
        $this->addSql(
            'ALTER TABLE chapter ADD group_id INT DEFAULT NULL, ' .
            'ADD INDEX IDX_CHAPTER_GROUP (group_id), ' .
            'ADD CONSTRAINT FK_CHAPTER_GROUP FOREIGN KEY (group_id) REFERENCES chapter_group (id) ON DELETE SET NULL'
        );
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            $this->connection->getDatabasePlatform()->getName() !== 'mysql',
            'Migration can only be executed safely on \'mysql\'.'
        );

        $this->addSql('ALTER TABLE chapter DROP FOREIGN KEY FK_CHAPTER_GROUP');
        $this->addSql('ALTER TABLE chapter DROP INDEX IDX_CHAPTER_GROUP, DROP group_id');
        $this->addSql('DROP TABLE chapter_group');
    }
}
