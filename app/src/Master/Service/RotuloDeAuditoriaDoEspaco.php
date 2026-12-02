<?php

declare(strict_types=1);

namespace App\Master\Service;

use App\Contribua\Entity\ConfiguracaoDoEspaco;
use App\Contribua\Entity\EspacoDoEscritorio;
use App\Contribua\Entity\Plano;

/**
 * Rótulo e detalhe da trilha "Segurança e auditoria" para as entidades da Contribua (spec
 * perfis-1.2-planos-e-limites P7; desenho 05 - Perfis 1.2, linha 732):
 *  - limite da conta: "Limite de armazenamento" ou "Limite de usuários", pelo campo que mudou no diff,
 *    com "anterior → novo · justificativa";
 *  - catálogo: "Plano alterado", com cada campo que mudou;
 *  - configuração: "Faixas de alerta alteradas" ou, quando só a chave do Pix recorrente mudou (caixa "Compra de espaço",
 *    desenho 05 v136), "Pagamento do espaço" com "Pix recorrente ativado/desativado".
 *
 * Quando o anterior é o limite do plano (cota ou limite nulos no diff), o detalhe mostra o valor do plano da
 * conta, como o desenho ("10 GB → 12 GB"). É o valor de HOJE do plano (o `audit_log` não guarda o de então),
 * passado por quem chama; sem ele, sai "limite do plano".
 *
 * Diferente do resto da trilha, aqui o detalhe leva os VALORES: limites, preços e faixas não são dado
 * sensível, e o desenho pede "15 GB → 20 GB · cliente contratou ampliação". Só lê o `changes` do
 * `audit_log`; nunca consulta a tabela do espaço.
 */
final class RotuloDeAuditoriaDoEspaco
{
    private const DO_PLANO = 'limite do plano';
    private const SEM_LIMITE = 'sem limite';
    private const SEM_DETALHE = 'Alteração sem detalhe registrado';

    private const FAIXAS = ['faixaAtencao' => 'Atenção', 'faixaAlerta' => 'Alerta', 'faixaCritico' => 'Crítico', 'faixaBloqueio' => 'Bloqueio'];

    /** A linha é de limite de uma conta? Quem lista a trilha só busca o plano da conta nesse caso. */
    public static function ehLimiteDaConta(string $entidade): bool
    {
        return $entidade === EspacoDoEscritorio::class;
    }

    /**
     * @param array<string, mixed>                          $mudancas     o `changes` decodificado
     * @param array{cotaGb: int, limiteUsuarios: ?int}|null $planoDaConta valores de hoje do plano da conta
     *
     * @return array{acao: string, detalhe: string}|null nulo quando a entidade não é da Contribua
     */
    public static function traduzir(string $acao, string $entidade, array $mudancas, ?array $planoDaConta = null): ?array
    {
        return match ($entidade) {
            EspacoDoEscritorio::class => self::limite($acao, $mudancas, $planoDaConta),
            Plano::class => ['acao' => ['create' => 'Plano criado', 'delete' => 'Plano excluído'][$acao] ?? 'Plano alterado', 'detalhe' => self::detalheDoPlano(self::diff($mudancas))],
            ConfiguracaoDoEspaco::class => self::configuracao(self::diff($mudancas)),
            default => null,
        };
    }

    /**
     * Na criação (primeira mudança de limite da conta) não há "anterior" gravado: era o limite do plano.
     *
     * @param array<string, mixed>                          $mudancas
     * @param array{cotaGb: int, limiteUsuarios: ?int}|null $plano
     *
     * @return array{acao: string, detalhe: string}
     */
    private static function limite(string $acao, array $mudancas, ?array $plano): array
    {
        if ($acao === 'create') {
            $depois = is_array($mudancas['diff']['after'] ?? null) ? $mudancas['diff']['after'] : [];
            $diff = [
                'cotaGb' => ['from' => null, 'to' => $depois['cotaGb'] ?? null],
                'semLimite' => ['from' => false, 'to' => $depois['semLimite'] ?? false],
                'justificativa' => ['to' => $depois['justificativa'] ?? null],
            ];
            if (($depois['limiteUsuarios'] ?? null) !== null) {
                $diff = ['limiteUsuarios' => ['from' => null, 'to' => $depois['limiteUsuarios']], 'justificativa' => $diff['justificativa']];
            }

            return self::limiteAlterado($diff, $plano);
        }

        return self::limiteAlterado(self::diff($mudancas), $plano);
    }

    /**
     * @param array<string, mixed>                          $diff
     * @param array{cotaGb: int, limiteUsuarios: ?int}|null $plano
     *
     * @return array{acao: string, detalhe: string}
     */
    private static function limiteAlterado(array $diff, ?array $plano): array
    {
        $justificativa = is_string($diff['justificativa']['to'] ?? null) ? ' · ' . $diff['justificativa']['to'] : '';

        if (isset($diff['limiteUsuarios'])) {
            $doPlano = $plano === null ? self::DO_PLANO : ($plano['limiteUsuarios'] === null ? self::SEM_LIMITE : $plano['limiteUsuarios'] . ' usuários');
            $usuarios = static fn (mixed $v): string => is_int($v) ? $v . ' usuários' : $doPlano;

            return ['acao' => 'Limite de usuários', 'detalhe' => $usuarios($diff['limiteUsuarios']['from'] ?? null) . ' → ' . $usuarios($diff['limiteUsuarios']['to'] ?? null) . $justificativa];
        }

        if (isset($diff['cotaGb']) || isset($diff['semLimite'])) {
            return ['acao' => 'Limite de armazenamento', 'detalhe' => self::armazenamento($diff, 'from', $plano) . ' → ' . self::armazenamento($diff, 'to', $plano) . $justificativa];
        }

        if (isset($diff['plano'])) {
            return ['acao' => 'Plano da conta alterado', 'detalhe' => 'Mudança de plano' . $justificativa];
        }

        // Mesmo valor de antes com justificativa nova (o desenho permite "Diferença: +0").
        return ['acao' => 'Limite mantido', 'detalhe' => 'valor sem mudança' . $justificativa];
    }

    /**
     * Um lado do limite de armazenamento. Campo fora do diff não mudou; como `semLimite` sempre zera a
     * cota, a cota fora do diff só pode ser nula, e o `semLimite` fora do diff só pode ser falso.
     *
     * @param array<string, mixed>                          $diff
     * @param array{cotaGb: int, limiteUsuarios: ?int}|null $plano
     */
    private static function armazenamento(array $diff, string $lado, ?array $plano): string
    {
        if (($diff['semLimite'][$lado] ?? false) === true) {
            return self::SEM_LIMITE;
        }
        $cota = $diff['cotaGb'][$lado] ?? null;

        if (is_int($cota)) {
            return $cota . ' GB';
        }

        return $plano === null ? self::DO_PLANO : $plano['cotaGb'] . ' GB';
    }

    /** @param array<string, mixed> $diff */
    private static function detalheDoPlano(array $diff): string
    {
        $formatos = [
            'nome' => ['nome', static fn (mixed $v): string => (string) $v],
            'cotaGb' => ['espaço', static fn (mixed $v): string => $v . ' GB'],
            'precoCentavos' => ['preço', static fn (mixed $v): string => self::reais((int) $v)],
            'limiteUsuarios' => ['usuários', static fn (mixed $v): string => $v === null ? self::SEM_LIMITE : (string) $v],
            'descricao' => ['descrição', static fn (mixed $v): string => (string) $v],
            'ativo' => ['situação', static fn (mixed $v): string => $v === true ? 'ativo' : 'inativo'],
        ];

        $partes = [];
        foreach ($formatos as $campo => [$rotulo, $formatar]) {
            if (isset($diff[$campo]) && is_array($diff[$campo])) {
                $partes[] = $rotulo . ': ' . $formatar($diff[$campo]['from'] ?? null) . ' → ' . $formatar($diff[$campo]['to'] ?? null);
            }
        }

        return $partes === [] ? self::SEM_DETALHE : implode('; ', $partes);
    }

    /**
     * @param array<string, mixed> $diff
     *
     * @return array{acao: string, detalhe: string}
     */
    private static function configuracao(array $diff): array
    {
        $soOPix = isset($diff['pixRecorrente']) && is_array($diff['pixRecorrente'])
            && array_diff(array_keys($diff), ['pixRecorrente', 'atualizadoEm']) === [];
        $pix = isset($diff['pixRecorrente']) && is_array($diff['pixRecorrente'])
            ? 'Pix recorrente ' . (($diff['pixRecorrente']['to'] ?? null) === true ? 'ativado' : 'desativado')
            : null;
        if ($soOPix) {
            return ['acao' => 'Pagamento do espaço', 'detalhe' => (string) $pix];
        }
        $detalhe = self::detalheDasFaixas($diff);
        // A chave do Pix mudou junto com outra coisa: o detalhe cita as duas, para a troca do Pix não sumir da trilha.
        if ($pix !== null) {
            $detalhe = $detalhe === self::SEM_DETALHE ? $pix : $detalhe . '; ' . $pix;
        }

        return ['acao' => 'Faixas de alerta alteradas', 'detalhe' => $detalhe];
    }

    /** @param array<string, mixed> $diff */
    private static function detalheDasFaixas(array $diff): string
    {
        $partes = [];
        foreach (self::FAIXAS as $campo => $rotulo) {
            if (isset($diff[$campo]) && is_array($diff[$campo])) {
                $partes[] = sprintf('%s: %s%% → %s%%', $rotulo, (string) ($diff[$campo]['from'] ?? ''), (string) ($diff[$campo]['to'] ?? ''));
            }
        }
        if (isset($diff['bloqueioAtivo']) && is_array($diff['bloqueioAtivo'])) {
            $chave = static fn (mixed $v): string => $v === true ? 'ligado' : 'desligado';
            $partes[] = 'bloqueio de envio: ' . $chave($diff['bloqueioAtivo']['from'] ?? null) . ' → ' . $chave($diff['bloqueioAtivo']['to'] ?? null);
        }

        return $partes === [] ? self::SEM_DETALHE : implode('; ', $partes);
    }

    /** "R$ 0", "R$ 189", "R$ 19,90": o formato dos cartões de plano. */
    public static function reais(int $centavos): string
    {
        $casas = $centavos % 100 === 0 ? 0 : 2;

        return 'R$ ' . number_format($centavos / 100, $casas, ',', '.');
    }

    /**
     * @param array<string, mixed> $mudancas
     *
     * @return array<string, mixed>
     */
    private static function diff(array $mudancas): array
    {
        $diff = $mudancas['diff']['changes'] ?? null;

        return is_array($diff) ? $diff : [];
    }
}
