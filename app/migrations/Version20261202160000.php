<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Pix recorrente na assinatura de espaço (spec contribua-pix-automatico-m12-1, colunas aprovadas pelo Samuel em
 * 02/12/2026): a forma de pagamento e a situação da autorização do Pix Automático em contribua_assinatura, e a chave
 * "Pix recorrente" do Master em contribua_configuracao.
 *
 * **Aditiva:** as assinaturas existentes ficam 'cartao' e sem autorização; a chave nasce ligada, como no desenho.
 */
final class Version20261202160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Contribua: forma_de_pagamento e autorizacao_pix em contribua_assinatura, pix_recorrente em contribua_configuracao';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE contribua_assinatura ADD forma_de_pagamento VARCHAR(10) DEFAULT 'cartao' NOT NULL, ADD autorizacao_pix VARCHAR(12) DEFAULT NULL");
        $this->addSql('ALTER TABLE contribua_configuracao ADD pix_recorrente BOOLEAN DEFAULT true NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE contribua_assinatura DROP forma_de_pagamento, DROP autorizacao_pix');
        $this->addSql('ALTER TABLE contribua_configuracao DROP pix_recorrente');
    }
}
