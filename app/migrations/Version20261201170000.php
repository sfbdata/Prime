<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Motivo da saída em texto (desenho 20 VS 30.11.26, pedido M8.2, decisão D2 aprovada pelo Samuel em 01/12/2026): a
 * confirmação do desligamento ganha o campo "Motivo", livre e opcional, e a tela do desligado o mostra depois.
 *
 * **Aditiva:** uma coluna nova e anulável; as saídas que já existem ficam sem motivo ("não informado" na tela).
 */
final class Version20261201170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Saída da equipe: motivo em texto livre';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE saida_da_equipe ADD motivo_texto VARCHAR(200) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE saida_da_equipe DROP motivo_texto');
    }
}
