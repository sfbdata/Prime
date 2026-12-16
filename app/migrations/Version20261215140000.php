<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Documentos da pasta enviados ao FinBlue, B3 (D1): a resposta a "Enviar ao FinBlue?" em quatro colunas nulas de
 * `pasta_documento` (a resposta, o tipo que a pergunta mostrou, quem respondeu e quando).
 *
 * Peso: as colunas nascem nulas e sem valor padrão, então o PostgreSQL só muda o catálogo, sem reescrever a tabela. Mas o
 * ALTER TABLE pede ACCESS EXCLUSIVE em `pasta_documento` e a trava dura até o COMMIT da migration (ela roda numa transação
 * só), não só durante o ALTER: leituras e gravações da tabela esperam. A FK e o índice leem a tabela uma vez dentro dessa
 * mesma janela, e a FK ainda trava a gravação em "user" (SHARE ROW EXCLUSIVE). É o mesmo caminho do `assinado_por_id`
 * (Version20261020151000); rode em horário calmo.
 *
 * O down apaga as respostas dadas.
 */
final class Version20261215140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'FinBlue: resposta a "Enviar ao FinBlue?" no documento da pasta (pasta_documento).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pasta_documento ADD finblue_enviar BOOLEAN DEFAULT NULL');
        $this->addSql('ALTER TABLE pasta_documento ADD finblue_tipo VARCHAR(30) DEFAULT NULL');
        $this->addSql('ALTER TABLE pasta_documento ADD finblue_respondido_em TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE pasta_documento ADD finblue_respondido_por_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE pasta_documento ADD CONSTRAINT FK_69D2B381BDBBD23E FOREIGN KEY (finblue_respondido_por_id) REFERENCES "user" (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_69D2B381BDBBD23E ON pasta_documento (finblue_respondido_por_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pasta_documento DROP CONSTRAINT FK_69D2B381BDBBD23E');
        $this->addSql('DROP INDEX IDX_69D2B381BDBBD23E');
        $this->addSql('ALTER TABLE pasta_documento DROP finblue_respondido_por_id');
        $this->addSql('ALTER TABLE pasta_documento DROP finblue_respondido_em');
        $this->addSql('ALTER TABLE pasta_documento DROP finblue_tipo');
        $this->addSql('ALTER TABLE pasta_documento DROP finblue_enviar');
    }
}
