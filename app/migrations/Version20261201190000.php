<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Assinatura da folha do ponto com selfie e localização (spec ponto-folha-code128-e-selfie.md, M16.1, §4; colunas
 * aprovadas pelo Samuel, decisão j de 01/12/2026).
 *
 * - `ponto_folha_aceite`: a chave do arquivo cifrado da selfie e a localização do aceite (tipos iguais aos do
 *   signatário da Assinatura de documentos), com o horário da leitura da posição. Nulas no aceite sem selfie.
 * - `jornada_colaborador.assinatura_com_selfie`: a escolha por pessoa (nula = segue o escritório).
 *
 * **Aditiva:** só colunas novas, todas anuláveis; o aceite e a jornada que já existem ficam como estão.
 */
final class Version20261201190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ponto: selfie e localização no aceite da folha e a escolha por pessoa na jornada';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ponto_folha_aceite ADD selfie_chave VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE ponto_folha_aceite ADD latitude NUMERIC(10, 8) DEFAULT NULL');
        $this->addSql('ALTER TABLE ponto_folha_aceite ADD longitude NUMERIC(11, 8) DEFAULT NULL');
        $this->addSql('ALTER TABLE ponto_folha_aceite ADD precisao NUMERIC(10, 2) DEFAULT NULL');
        $this->addSql('ALTER TABLE ponto_folha_aceite ADD localizacao_em TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE jornada_colaborador ADD assinatura_com_selfie BOOLEAN DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jornada_colaborador DROP assinatura_com_selfie');
        $this->addSql('ALTER TABLE ponto_folha_aceite DROP localizacao_em');
        $this->addSql('ALTER TABLE ponto_folha_aceite DROP precisao');
        $this->addSql('ALTER TABLE ponto_folha_aceite DROP longitude');
        $this->addSql('ALTER TABLE ponto_folha_aceite DROP latitude');
        $this->addSql('ALTER TABLE ponto_folha_aceite DROP selfie_chave');
    }
}
