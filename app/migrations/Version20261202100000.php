<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Compra de espaço (desenho 05 e 08, versão 136): a chave "Liberar as opções de compra automaticamente" e o "Tempo de
 * exibição das opções de compra" na configuração global do espaço (linha única de contribua_configuracao).
 *
 * **Aditiva:** duas colunas com padrão. A linha que já existe recebe a liberação automática LIGADA (decisão do dono,
 * 02/12/2026) e 24 horas de exibição.
 */
final class Version20261202100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Contribua: liberacao_automatica e horas_de_exibicao em contribua_configuracao';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE contribua_configuracao ADD liberacao_automatica BOOLEAN DEFAULT true NOT NULL, ADD horas_de_exibicao SMALLINT DEFAULT 24 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE contribua_configuracao DROP liberacao_automatica, DROP horas_de_exibicao');
    }
}
