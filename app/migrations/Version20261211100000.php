<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * M1, PR 5b: o "Importar em lote" passa a guardar na pasta o código de origem e o número do processo (CNJ) que já lia do
 * nome da pasta do computador. Duas colunas novas e anuláveis em `pasta`: `codigo_origem` e `processo_origem`. Nenhum
 * DROP, nenhum dado existente alterado.
 */
final class Version20261211100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Pasta: colunas codigo_origem e processo_origem (lidas do nome da pasta no Importar em lote).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pasta ADD codigo_origem VARCHAR(30) DEFAULT NULL');
        $this->addSql('ALTER TABLE pasta ADD processo_origem VARCHAR(25) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pasta DROP codigo_origem');
        $this->addSql('ALTER TABLE pasta DROP processo_origem');
    }
}
