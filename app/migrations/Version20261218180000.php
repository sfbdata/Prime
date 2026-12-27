<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Central de WhatsApp, PR 2.4a (spec whatsapp-api-oficial-1812.md, §8; desenho 22, F69 "Destacar em amarelo"): a coluna
 * `destacada` em `whatsapp_mensagem`, aprovada pelo Coordenador (M8).
 *
 * Peso: no PostgreSQL 11 ou mais novo, ADD COLUMN com DEFAULT constante só muda o catálogo (não reescreve a tabela);
 * a trava dura um instante. A versão anterior do sistema ignora a coluna nova.
 *
 * O down tira a coluna e os destaques marcados.
 */
final class Version20261218180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'WhatsApp 2.4a: destaque da mensagem para a equipe (whatsapp_mensagem.destacada).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE whatsapp_mensagem ADD destacada BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE whatsapp_mensagem DROP destacada');
    }
}
