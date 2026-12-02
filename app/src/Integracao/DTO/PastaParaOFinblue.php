<?php

declare(strict_types=1);

namespace App\Integracao\DTO;

use App\Cliente\Entity\Cliente;
use App\Integracao\Service\InstanteDaApi;
use App\Pasta\Entity\Pasta;

/**
 * Uma pasta como o FinBlue a lê (contrato §4.1, item 2): só os campos de identificação, nunca documento.
 *
 * De onde vem cada campo:
 *  - `id`: o id interno da pasta (estável). `numero`: o número que a tela mostra (`pasta.nup`, a coluna "NUP" do
 *    Expediente). `nup`: o número CNJ do processo principal da pasta, ou nulo.
 *  - `cliente`: o cliente principal ({@see Pasta::getClientePrincipal()}); sem cliente cadastrado, o nome livre da pasta
 *    (`nome_cliente`); sem os dois, texto vazio (o contrato pede texto). `clientes`: todos os cadastrados, pela ordem do
 *    cadastro (id); sem cadastrado, o nome livre, se houver.
 *  - `acao`: o nome da ação da pasta ou, sem ele, a classe do processo principal (como a Lista do Expediente); senão nulo.
 *    `responsavel`: o nome do responsável, ou nulo.
 *  - `abertura`: a data de abertura (`Y-m-d`). `alterada_em`: a última alteração, ou a criação se nunca alterada.
 *  - `situacao`: a situação da pasta, que já usa os quatro valores do contrato. Mapeamento: `ativo` → `ativo`,
 *    `suspenso` → `suspenso`, `cancelado` → `cancelado`, `arquivado` → `arquivado`; qualquer outro valor (legado fora
 *    da lista da entidade) → `ativo`, que é o padrão da coluna. A pasta excluída nem chega aqui.
 */
final class PastaParaOFinblue
{
    private const SITUACOES = [
        Pasta::SITUACAO_ATIVA => 'ativo',
        Pasta::SITUACAO_SUSPENSA => 'suspenso',
        Pasta::SITUACAO_CANCELADA => 'cancelado',
        Pasta::SITUACAO_ARQUIVADA => 'arquivado',
    ];

    public static function alteradaEm(Pasta $pasta): \DateTimeImmutable
    {
        return $pasta->getModificadoEm() ?? $pasta->getCriadoEm();
    }

    /** @return array<string, mixed> */
    public static function paraResposta(Pasta $pasta): array
    {
        $processo = $pasta->getProcessoPrincipal();
        $clientes = self::clientes($pasta);

        return [
            'id' => (int) $pasta->getId(),
            'numero' => (string) $pasta->getNup(),
            'nup' => self::ouNulo($processo?->getNumeroProcesso()),
            'cliente' => self::clientePrincipal($pasta, $clientes),
            'clientes' => $clientes,
            'acao' => self::ouNulo($pasta->getNomeAcao()) ?? self::ouNulo($processo?->getClasseProcessual()),
            'responsavel' => self::ouNulo($pasta->getResponsavel()?->getFullName()),
            'abertura' => $pasta->getDataAbertura()->format('Y-m-d'),
            'situacao' => self::SITUACOES[$pasta->getSituacao()] ?? 'ativo',
            'alterada_em' => InstanteDaApi::escrever(self::alteradaEm($pasta)),
        ];
    }

    /** @return list<string> */
    private static function clientes(Pasta $pasta): array
    {
        $cadastrados = $pasta->getClientes()->toArray();
        usort($cadastrados, static fn (Cliente $a, Cliente $b): int => $a->getId() <=> $b->getId());
        $nomes = array_values(array_filter(array_map(static fn (Cliente $c): ?string => self::ouNulo($c->getNomeExibicao()), $cadastrados)));
        $livre = self::ouNulo($pasta->getNomeCliente());

        return $nomes === [] && $livre !== null ? [$livre] : $nomes;
    }

    /** @param list<string> $clientes */
    private static function clientePrincipal(Pasta $pasta, array $clientes): string
    {
        return self::ouNulo($pasta->getClientePrincipal()?->getNomeExibicao()) ?? $clientes[0] ?? '';
    }

    private static function ouNulo(?string $texto): ?string
    {
        $limpo = trim((string) $texto);

        return $limpo === '' ? null : $limpo;
    }
}
