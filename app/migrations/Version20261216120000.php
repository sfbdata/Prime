<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Busca de arquivos do Expediente: índice de trigramas no nome do arquivo (`pasta_documento.nome_original`).
 *
 * - `nome_de_busca(text)`: a forma em que o nome é comparado (sem acento, sem maiúscula, letra e acento juntos). Ela é o
 *   único lugar da expressão: a função DQL NOME_DE_BUSCA só a chama, e o índice só serve a quem usa a mesma. O dicionário
 *   vai escrito por extenso (`public.unaccent`) porque a restauração de backup roda sem o `public` no caminho, e porque
 *   índice exige função IMMUTABLE. Quem mudar o corpo dela tem de refazer o índice (REINDEX).
 * - O índice nasce CONCURRENTLY, sem travar a gravação de documentos. Por isso a migration roda fora de transação e pode
 *   parar no meio: cada passo aceita rodar de novo, e o índice inválido da tentativa anterior sai antes.
 *
 * O Doctrine não enxerga índice feito só de expressão: o `make:migration` não propõe apagá-lo (há teste disso).
 */
final class Version20261216120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Busca do Expediente: índice de trigramas no nome do arquivo (pasta_documento).';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // Extensão "trusted" no PG13+: quem tem CREATE no banco instala, sem ser superusuário.
        $this->addSql('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.nome_de_busca(text) RETURNS text
            LANGUAGE plpgsql IMMUTABLE STRICT PARALLEL SAFE
            AS $$ BEGIN RETURN lower(public.unaccent('public.unaccent'::regdictionary, normalize($1, NFC))); END $$
            SQL);
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_pasta_documento_nome_busca');
        $this->addSql('CREATE INDEX CONCURRENTLY idx_pasta_documento_nome_busca ON pasta_documento USING gin (public.nome_de_busca(nome_original) gin_trgm_ops)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_pasta_documento_nome_busca');
        $this->addSql('DROP FUNCTION IF EXISTS public.nome_de_busca(text)');
        $this->addSql('DROP EXTENSION IF EXISTS pg_trgm');
    }
}
