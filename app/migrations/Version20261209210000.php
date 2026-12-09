<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * BlueJus Voto: excluir o histórico da assembleia (spec docs/specs/voto-excluir-historico-0912.md, seção 3). Duas
 * colunas nulas em `voto.assembleia`: quando o histórico foi excluído e o nome de quem excluiu. A casca fica; os dados
 * da eleição saem no UseCase, e a trilha `voto_exclh` do `audit_log` guarda o selo de integridade.
 *
 * Gerada pelo `doctrine:schema:update --dump-sql` e limpa: só as duas colunas entraram.
 */
final class Version20261209210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'BlueJus Voto: histórico excluído da assembleia (voto.assembleia.historico_excluido_*).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE voto.assembleia ADD historico_excluido_em TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE voto.assembleia ADD historico_excluido_por_nome VARCHAR(180) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE voto.assembleia DROP historico_excluido_em');
        $this->addSql('ALTER TABLE voto.assembleia DROP historico_excluido_por_nome');
    }
}
