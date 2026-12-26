<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add ordering for chapter groups';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            $this->connection->getDatabasePlatform()->getName() !== 'mysql',
            'Migration can only be executed safely on \'mysql\'.'
        );
        $this->addSql('ALTER TABLE chapter_group ADD position INT NOT NULL DEFAULT 0');
        $this->addSql('UPDATE chapter_group SET position = id');
        $this->addSql('ALTER TABLE chapter_group ALTER position DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            $this->connection->getDatabasePlatform()->getName() !== 'mysql',
            'Migration can only be executed safely on \'mysql\'.'
        );
        $this->addSql('ALTER TABLE chapter_group DROP position');
    }
}
