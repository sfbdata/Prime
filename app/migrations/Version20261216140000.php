<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Presença registrada sozinha no Voto (spec voto-presenca-1612, seção 5): a primeira abertura do link pessoal e o
 * primeiro uso da cédula durante a assembleia, em duas colunas nulas de `voto.assembleia_unidade`.
 *
 * Peso: as colunas nascem nulas e sem valor padrão, então o PostgreSQL só muda o catálogo, sem reescrever a tabela. O
 * ALTER TABLE pede ACCESS EXCLUSIVE na tabela das unidades até o COMMIT da migration: votos e cédulas esperam esse
 * instante. O sistema da versão anterior funciona com o banco novo.
 *
 * O down apaga as presenças registradas; os votos não são tocados.
 */
final class Version20261216140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Voto: primeira abertura do link e presença da unidade (voto.assembleia_unidade).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE voto.assembleia_unidade ADD link_aberto_em TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE voto.assembleia_unidade ADD presente_em TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE voto.assembleia_unidade DROP presente_em');
        $this->addSql('ALTER TABLE voto.assembleia_unidade DROP link_aberto_em');
    }
}
