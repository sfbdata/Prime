<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Código por e-mail como forma da segunda etapa (spec entrada-google-apple-codigo-por-email, PR 2): a coluna
 * `user.dois_fatores_metodo` guarda a forma escolhida, `aplicativo` ou `email`. O padrão `aplicativo` mantém quem já
 * ativou a verificação: a entrada dessas contas não muda.
 *
 * Peso: coluna NOT NULL com padrão constante; o PostgreSQL 11 ou mais novo só muda o catálogo, sem reescrever a
 * tabela. O ALTER TABLE pede ACCESS EXCLUSIVE em `user` até o COMMIT, um instante. O sistema da versão anterior
 * funciona com o banco novo (não lê a coluna).
 *
 * O down apaga a forma: contas na forma e-mail ficam com a verificação ligada e sem segredo, e o código anterior as
 * trata como desligadas.
 */
final class Version20261218100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Duas etapas: forma da segunda etapa, aplicativo ou e-mail (user.dois_fatores_metodo).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD dois_fatores_metodo VARCHAR(12) DEFAULT \'aplicativo\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" DROP dois_fatores_metodo');
    }
}
