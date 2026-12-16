<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Voto: inclusão de participante com a assembleia iniciada (spec voto-incluir-participante-1612, seção 4).
 *
 * Unidade: a versão da lista em que ela entrou (1 = a lista travada na abertura) e, nas incluídas depois, quando, por
 * quem, por que e o hash da lista logo depois. Pauta: a última versão que vale nela (nula = a lista inteira).
 *
 * Só acrescenta colunas: o padrão 1 é constante, então o PostgreSQL muda o catálogo sem reescrever a tabela. O papel
 * `voto_acesso` tem permissão por tabela (Version20261109160000) e alcança as colunas novas sem GRANT.
 *
 * O down perde a marca de quem foi incluído depois: as unidades ficam, e as pautas encerradas voltam a contar todas.
 */
final class Version20261216130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Voto: versão da lista na unidade e na pauta, para incluir participante com a assembleia iniciada.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE voto.assembleia_unidade ADD versao_da_lista INT DEFAULT 1 NOT NULL');
        $this->addSql('ALTER TABLE voto.assembleia_unidade ADD incluida_em TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE voto.assembleia_unidade ADD incluida_por_nome VARCHAR(180) DEFAULT NULL');
        $this->addSql('ALTER TABLE voto.assembleia_unidade ADD inclusao_motivo VARCHAR(500) DEFAULT NULL');
        $this->addSql('ALTER TABLE voto.assembleia_unidade ADD inclusao_hash CHAR(64) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_voto_assembleia_unidade_versao ON voto.assembleia_unidade (assembleia_id, versao_da_lista) WHERE (versao_da_lista > 1)');
        $this->addSql('ALTER TABLE voto.assembleia_pauta ADD versao_da_lista INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE voto.assembleia_pauta DROP versao_da_lista');
        $this->addSql('DROP INDEX voto.uniq_voto_assembleia_unidade_versao');
        $this->addSql('ALTER TABLE voto.assembleia_unidade DROP inclusao_hash');
        $this->addSql('ALTER TABLE voto.assembleia_unidade DROP inclusao_motivo');
        $this->addSql('ALTER TABLE voto.assembleia_unidade DROP incluida_por_nome');
        $this->addSql('ALTER TABLE voto.assembleia_unidade DROP incluida_em');
        $this->addSql('ALTER TABLE voto.assembleia_unidade DROP versao_da_lista');
    }
}
