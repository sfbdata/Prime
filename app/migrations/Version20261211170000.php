<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Verificação em duas etapas (spec docs/specs/duas-etapas.md, PR1): quatro colunas em `"user"`, com os nomes do Med.
 * Todas anuláveis ou com padrão: nenhuma conta muda, a verificação nasce desligada para todos. Nenhum DROP.
 */
final class Version20261211170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'User: colunas da verificação em duas etapas (segredo cifrado, ativação, último passo, códigos de recuperação).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD dois_fatores_segredo TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE "user" ADD dois_fatores_ativado_em TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE "user" ADD dois_fatores_ultimo_passo BIGINT DEFAULT NULL');
        $this->addSql('ALTER TABLE "user" ADD codigos_de_recuperacao JSON DEFAULT \'[]\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" DROP dois_fatores_segredo');
        $this->addSql('ALTER TABLE "user" DROP dois_fatores_ativado_em');
        $this->addSql('ALTER TABLE "user" DROP dois_fatores_ultimo_passo');
        $this->addSql('ALTER TABLE "user" DROP codigos_de_recuperacao');
    }
}
