<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Voto: marca "Corrigir" da unidade importada com CPF ou e-mail inválido. Uma coluna nova e anulável em
 * `voto.assembleia_unidade`: JSON só com as chaves `cpf` e `email` e o valor que veio na planilha. O valor inválido
 * nunca vai para as colunas `cpf` e `email` (ficam nulas). Só essa coluna: nenhuma outra alteração.
 */
final class Version20261215130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Voto: marca_corrigir na unidade da assembleia (CPF ou e-mail inválido na importação).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE voto.assembleia_unidade ADD marca_corrigir JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE voto.assembleia_unidade DROP marca_corrigir');
    }
}
