<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Tela "Convidar Amigos" (desenho 19 VS 30.11.26, pedido M7.2; colunas aprovadas pelo Samuel em 01/12/2026): o convite
 * por e-mail ganha reenvios (até 3), a data do último envio (a validade de 7 dias conta dela), o cancelamento e a
 * limpeza da lista. "Aceito" e "Expirado" são calculados na leitura, sem coluna.
 *
 * **Aditiva:** só colunas novas; as linhas que já existem ficam com 0 reenvios e as datas nulas.
 */
final class Version20261201120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Indicação: reenvios, último envio, cancelamento e limpeza do convite por e-mail';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE indicacao ADD reenvios INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE indicacao ADD ultimo_envio_em TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE indicacao ADD cancelada_em TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE indicacao ADD limpa_em TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE indicacao DROP reenvios');
        $this->addSql('ALTER TABLE indicacao DROP ultimo_envio_em');
        $this->addSql('ALTER TABLE indicacao DROP cancelada_em');
        $this->addSql('ALTER TABLE indicacao DROP limpa_em');
    }
}
