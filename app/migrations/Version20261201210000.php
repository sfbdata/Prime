<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Extrato de recompensas: a marca "E-mail enviado" por lançamento (desenho 05 Perfis 1.2 VS 03.11.26, F7). Guarda
 * quando o e-mail do pagamento foi entregue à fila de envio; nulo = ainda não saiu ou o indicador não tem e-mail. O
 * livro de lançamentos continua só de leitura para o ORM: a marca é gravada por UPDATE direto, uma vez.
 *
 * **Aditiva:** só coluna nova, anulável. As linhas antigas ficam nulas ("Sem e-mail" no extrato).
 */
final class Version20261201210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Recompensas: coluna email_enviado_em no lancamento_de_recompensa';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE lancamento_de_recompensa ADD email_enviado_em TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE lancamento_de_recompensa DROP email_enviado_em');
    }
}
