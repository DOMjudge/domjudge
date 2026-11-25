<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261125140046 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the unique hardware identifier, this should survive renames and can be used to group judgedeamons on the same machine.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE judgehost ADD hardwareid VARCHAR(64) COMMENT \'Unique machine identifier of judgehost\'');
        $this->addSql('DROP INDEX hostname ON judgehost');
        $this->addSql('CREATE UNIQUE INDEX judgehostidentifier ON judgehost (hostname, hardwareid)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX judgehostidentifier ON judgehost');
        $this->addSql('CREATE UNIQUE INDEX hostname ON judgehost (hostname)');
        $this->addSql('ALTER TABLE judgehost DROP hardwareid');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
