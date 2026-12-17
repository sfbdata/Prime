<?php

declare(strict_types=1);

namespace App\Voto\Repository;

use App\Voto\Entity\Assembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use Doctrine\ORM\EntityManagerInterface;

/**
 * As gravações da presença sozinha (spec docs/specs/voto-presenca-1612.md, seções 6 e 7), por UPDATE condicional na linha
 * da unidade: só a primeira vez vale, e só pelo link vigente. Uma gravação atrasada do link antigo não pega, porque o
 * `token_hash` já é outro. Cada uma filtra pelo escritório da unidade, por escrito (a cédula roda sem o TenantFilter).
 */
// Não-final: os testes de UseCase do Voto o substituem por mock.
class PresencaDaUnidadeRepository
{
    private const FORMATO = 'Y-m-d H:i:s';
    /** Lido do banco, e não da assembleia em memória, que pode ter sido arquivada durante a espera pelas pautas. */
    private const NAO_ARQUIVADA = 'EXISTS (SELECT 1 FROM voto.assembleia a WHERE a.id = assembleia_id AND a.arquivada_em IS NULL)';

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** A primeira abertura do link pessoal. Devolve false se já estava gravada ou se o link não é mais o vigente. */
    public function marcarAberturaDoLink(UnidadeDaAssembleia $unidade, \DateTimeImmutable $agora): bool
    {
        return 1 === $this->executar('UPDATE voto.assembleia_unidade SET link_aberto_em = :agora
            WHERE id = :id AND tenant_id = :tenant AND token_hash = :hash AND link_aberto_em IS NULL', $unidade, $agora);
    }

    /**
     * O primeiro uso da cédula durante a assembleia, só de unidade apta. DENTRO da transação que já travou as pautas
     * ({@see PautaDaAssembleiaRepository::travarParaLeitura()}). Devolve false se não gravou nada agora.
     */
    public function marcarPresenca(UnidadeDaAssembleia $unidade, \DateTimeImmutable $agora): bool
    {
        return 1 === $this->executar('UPDATE voto.assembleia_unidade SET presente_em = :agora
            WHERE id = :id AND tenant_id = :tenant AND token_hash = :hash AND apta = TRUE AND presente_em IS NULL
                AND ' . self::NAO_ARQUIVADA, $unidade, $agora);
    }

    /** A hora da presença gravada pelo link vigente, lida do banco; null se não há. */
    public function presenteEm(UnidadeDaAssembleia $unidade): ?\DateTimeImmutable
    {
        $hora = $this->em->getConnection()->fetchOne(
            'SELECT presente_em FROM voto.assembleia_unidade WHERE id = :id AND tenant_id = :tenant AND token_hash = :hash',
            self::chaves($unidade),
        );

        return \is_string($hora) ? new \DateTimeImmutable($hora) : null;
    }

    /** Alguma unidade da assembleia tem presença registrada pela cédula. Sem nenhuma, lista e ata saem como antes da presença. */
    public function temRegistrada(Assembleia $assembleia): bool
    {
        return false !== $this->em->getConnection()->fetchOne(
            'SELECT 1 FROM voto.assembleia_unidade WHERE assembleia_id = :assembleia AND tenant_id = :tenant AND presente_em IS NOT NULL LIMIT 1',
            ['assembleia' => $assembleia->getId(), 'tenant' => $assembleia->getTenant()->getId()],
        );
    }

    /**
     * "Gerar novo link" com a assembleia em andamento: a presença pelo link antigo não é confiável. Devolve se havia. A
     * assembleia arquivada no mesmo instante fica como terminou: a lista final não muda.
     */
    public function apagarPresenca(UnidadeDaAssembleia $unidade): bool
    {
        return 1 === (int) $this->em->getConnection()->executeStatement(
            'UPDATE voto.assembleia_unidade SET presente_em = NULL
                WHERE id = :id AND tenant_id = :tenant AND token_hash = :hash AND presente_em IS NOT NULL AND ' . self::NAO_ARQUIVADA,
            self::chaves($unidade),
        );
    }

    private function executar(string $sql, UnidadeDaAssembleia $unidade, \DateTimeImmutable $agora): int
    {
        return (int) $this->em->getConnection()->executeStatement($sql, ['agora' => $agora->format(self::FORMATO)] + self::chaves($unidade));
    }

    /** @return array{id: int|null, tenant: int|null, hash: string} */
    private static function chaves(UnidadeDaAssembleia $unidade): array
    {
        return ['id' => $unidade->getId(), 'tenant' => $unidade->getTenant()->getId(), 'hash' => $unidade->getTokenHash()];
    }
}
