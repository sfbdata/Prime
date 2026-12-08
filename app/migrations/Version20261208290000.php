<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ponto, batida sem GPS pela rede do escritório (spec docs/specs/ponto-sem-gps-rede-do-escritorio.md, §4): a coluna
 * `registro_ponto.validada_pela_rede`, marcada na batida que veio sem latitude e longitude e entrou porque o pedido
 * chegou de uma rede conhecida de uma sede do escritório. A folha mostra o selo "Rede do escritório".
 *
 * **Aditiva:** só a coluna nova, falsa em todas as batidas que já existem (nenhuma entrou pela rede antes desta
 * entrega). O `ADD COLUMN` com valor padrão não dispara o gatilho que recusa UPDATE em `registro_ponto`.
 */
final class Version20261208290000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ponto: coluna registro_ponto.validada_pela_rede (batida aceita pela rede do escritório)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE registro_ponto ADD validada_pela_rede BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE registro_ponto DROP validada_pela_rede');
    }
}
