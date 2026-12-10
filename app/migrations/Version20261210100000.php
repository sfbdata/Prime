<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Cliente único pelo documento (M1 do Farlei, 10/12/2026; plano em bluejus-coordenacao/farlei-1012-m1-plano.md, PR 1).
 * `cliente.documento` guarda o CPF ou o CNPJ normalizado, como o `Cliente::normalizarDocumento` faz: só dígitos, e o CNPJ
 * com letras (12 caracteres alfanuméricos e 2 dígitos, com pelo menos uma letra) em maiúsculas, sem máscara. Vazio fica
 * nulo. O índice único parcial impede dois cadastros com o mesmo documento no mesmo escritório, com ou sem máscara.
 *
 * O backfill não tem o que resolver: em 10/12/2026 a produção tinha 0 documento repetido por escritório (328 clientes,
 * contagem pelo MCP somente leitura). Se aparecer repetido até o deploy, o CREATE UNIQUE INDEX falha e a migration não
 * passa, sem apagar nada.
 *
 * Gerada pelo `doctrine:schema:update --dump-sql` e limpa: só a coluna e o índice entraram, mais o backfill.
 */
final class Version20261210100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cliente: documento normalizado (cliente.documento) e único por escritório.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cliente ADD documento VARCHAR(14) DEFAULT NULL');
        $this->addSql("UPDATE cliente c SET documento = NULLIF(regexp_replace(pf.cpf, '\\D', '', 'g'), '') FROM cliente_pf pf WHERE pf.id = c.id");
        $this->addSql(<<<'SQL'
            UPDATE cliente c SET documento = NULLIF(
                CASE
                    WHEN upper(regexp_replace(pj.cnpj, '[^0-9A-Za-z]', '', 'g')) ~ '^[0-9A-Z]{12}[0-9]{2}$'
                     AND upper(regexp_replace(pj.cnpj, '[^0-9A-Za-z]', '', 'g')) ~ '[A-Z]'
                    THEN upper(regexp_replace(pj.cnpj, '[^0-9A-Za-z]', '', 'g'))
                    ELSE regexp_replace(pj.cnpj, '\D', '', 'g')
                END, '')
            FROM cliente_pj pj WHERE pj.id = c.id
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_cliente_tenant_documento ON cliente (tenant_id, documento) WHERE (documento IS NOT NULL)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_cliente_tenant_documento');
        $this->addSql('ALTER TABLE cliente DROP documento');
    }
}
