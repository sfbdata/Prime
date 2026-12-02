<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ponto, M19.1 (spec docs/specs/facial-sem-fornecedor-m19-1.md, seção 6): a batida guarda o reconhecimento facial, para
 * a coluna "Reconhecimento facial" da folha (tela, PDF e XLSX).
 *
 * true: o rosto conferiu. false: a batida entrou sem a facial e o evento "Facial não conferida" ficou gravado, ligado a
 * ela. NULL: sem facial (a batida de sempre, a 1ª depois do cadastro, a sem facial em que o evento não se aplica).
 *
 * Sem backfill: as batidas anteriores ficam com NULL. A coluna nasce com o INSERT da batida; o gatilho
 * registro_ponto_so_insercao continua recusando qualquer UPDATE.
 */
final class Version20261202150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ponto M19.1: reconhecimento facial da batida (facial_conferida) para a coluna da folha';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE registro_ponto ADD facial_conferida BOOLEAN DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE registro_ponto DROP facial_conferida');
    }
}
