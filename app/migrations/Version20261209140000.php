<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * BlueJus Voto: link da gravação da assembleia (voto.assembleia.link_da_gravacao). O vídeo da reunião só existe depois
 * do fim; o gestor cola o link e ele sai na ata. **Aditiva:** coluna anulável, nada anterior é preenchido.
 */
final class Version20261209140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'BlueJus Voto: link da gravação da assembleia (voto.assembleia.link_da_gravacao).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE voto.assembleia ADD link_da_gravacao VARCHAR(500) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE voto.assembleia DROP link_da_gravacao');
    }
}
