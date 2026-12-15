<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Documentos da pasta enviados ao FinBlue, B1: três colunas em `integracao_finblue` (as chaves "Contrato de honorários"
 * e "Documento de identificação do cliente" e o modo referência/cópia). Padrão do desenho: tudo desligado e `referencia`.
 * Só ADD COLUMN com valor padrão: as linhas que já existem ficam desligadas. Nada é enviado ainda.
 */
final class Version20261215120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'FinBlue: chaves de envio de contrato e identificação e modo dos documentos (integracao_finblue).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE integracao_finblue ADD envia_contrato BOOLEAN DEFAULT false NOT NULL, ADD envia_identificacao BOOLEAN DEFAULT false NOT NULL, ADD modo_dos_documentos VARCHAR(10) DEFAULT 'referencia' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE integracao_finblue DROP envia_contrato, DROP envia_identificacao, DROP modo_dos_documentos');
    }
}
