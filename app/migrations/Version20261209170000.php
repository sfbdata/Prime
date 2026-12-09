<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * BlueJus Voto: quando o comprovante saiu sozinho para o e-mail cadastrado da unidade
 * (voto.assembleia_participacao.comprovante_enviado_em). O envio automático marca a coluna antes de mandar (claim
 * atômico: só uma entrega da mensagem envia). Guarda só a hora do envio, nada sobre a escolha. **Aditiva:** coluna
 * anulável; os votos anteriores ficam sem a marca (nunca foram enviados sozinhos).
 */
final class Version20261209170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'BlueJus Voto: hora do envio automático do comprovante (voto.assembleia_participacao.comprovante_enviado_em).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE voto.assembleia_participacao ADD comprovante_enviado_em TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE voto.assembleia_participacao DROP comprovante_enviado_em');
    }
}
