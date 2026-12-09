<?php

declare(strict_types=1);

namespace App\Profile\Preferencia;

/**
 * Estado do acesso guiado (M11.1; 3 níveis no desenho bj-guia-v3.js de 09/12/26), gravado em `guia.estado`:
 *
 * - `nao` = "Não quero ver mais"; `fonte` = tamanho do texto (0, 1, 2);
 * - `trat` = como o guia chama a pessoa: `Dr.`, `Dra.`, `nome` (só pelo nome) ou `''` (ainda não escolheu);
 * - um progresso por nível: `base` (Conhecer o sistema), `av` (Simulação de atendimento) e, em `pro` (Domínio por
 *   módulo), um por fase (`exp`, `dem`, `met`, `push`, `ass`, `age`, `ext`). Cada progresso é `{fim, passo, vezes}`:
 *   concluiu, passo em que parou (0 = início) e quantas vezes concluiu;
 * - `sessao` = onde o guia está aberto agora (`{tr, passo, fase}`), para retomar depois de trocar de tela, ou null;
 * - `fim` = o mesmo que `base.fim` (nome antigo, de antes dos níveis; continua aceito e devolvido).
 *
 * @phpstan-type Progresso array{fim: bool, passo: int, vezes: int}
 * @phpstan-type Estado array{nao: bool, fim: bool, fonte: int, trat: string, base: Progresso, av: Progresso,
 *     pro: array<string, Progresso>, sessao: array{tr: string, passo: int, fase: string}|null}
 */
final class EstadoDoGuia
{
    public const NIVEIS = ['base', 'av'];
    public const FASES = ['exp', 'dem', 'met', 'push', 'ass', 'age', 'ext'];
    public const TRATAMENTOS = ['', 'Dr.', 'Dra.', 'nome'];
    public const PASSO_MAXIMO = 99;
    public const VEZES_MAXIMO = 9999;

    /** @return Estado */
    public static function padrao(): array
    {
        return [
            'nao' => false,
            'fim' => false,
            'fonte' => 0,
            'trat' => '',
            'base' => self::progressoVazio(),
            'av' => self::progressoVazio(),
            'pro' => array_fill_keys(self::FASES, self::progressoVazio()),
            'sessao' => null,
        ];
    }

    /**
     * Leitura tolerante: campo ausente ou de tipo errado vale o padrão. O estado antigo `{fim: true}` (sem níveis)
     * vira `base.fim`.
     *
     * @return Estado
     */
    public static function normalizar(mixed $valor): array
    {
        $estado = self::padrao();
        if (!is_array($valor)) {
            return $estado;
        }
        if (is_bool($valor['nao'] ?? null)) {
            $estado['nao'] = $valor['nao'];
        }
        if (self::fonteValida($valor['fonte'] ?? null)) {
            /** @var int $fonte */
            $fonte = $valor['fonte'];
            $estado['fonte'] = $fonte;
        }
        if (in_array($valor['trat'] ?? null, self::TRATAMENTOS, true)) {
            /** @var string $trat */
            $trat = $valor['trat'];
            $estado['trat'] = $trat;
        }
        $estado['base'] = self::progresso($valor['base'] ?? null);
        $estado['av'] = self::progresso($valor['av'] ?? null);
        $base = is_array($valor['base'] ?? null) ? $valor['base'] : [];
        if (!is_bool($base['fim'] ?? null) && is_bool($valor['fim'] ?? null)) {
            $estado['base']['fim'] = $valor['fim'];
        }
        $pro = is_array($valor['pro'] ?? null) ? $valor['pro'] : [];
        foreach (self::FASES as $fase) {
            $estado['pro'][$fase] = self::progresso($pro[$fase] ?? null);
        }
        $sessao = $valor['sessao'] ?? null;
        $estado['sessao'] = is_array($sessao) && self::sessaoValida($sessao) ? self::sessao($sessao) : null;
        $estado['fim'] = $estado['base']['fim'];

        return $estado;
    }

    /**
     * Validação estrita do patch parcial: cada campo com o tipo certo, nada de chave desconhecida. Nos níveis e nas
     * fases o patch também é parcial (`{"base": {"passo": 3}}` só muda o passo).
     *
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException
     */
    public static function exigirPatchValido(mixed $patch): array
    {
        if (!is_array($patch) || !self::objeto($patch)) {
            throw new \InvalidArgumentException('patch');
        }
        foreach ($patch as $campo => $valor) {
            $ok = match ($campo) {
                'nao', 'fim' => is_bool($valor),
                'fonte' => self::fonteValida($valor),
                'trat' => in_array($valor, self::TRATAMENTOS, true),
                'base', 'av' => self::patchDeProgressoValido($valor),
                'pro' => self::patchDasFasesValido($valor),
                'sessao' => null === $valor || self::sessaoValida($valor),
                default => false,
            };
            if (!$ok) {
                throw new \InvalidArgumentException('campo');
            }
        }

        /** @var array<string, mixed> $patch */
        return $patch;
    }

    /**
     * Mescla um patch já validado no estado: os níveis e as fases campo a campo (sem apagar os irmãos), a sessão
     * inteira. `fim` e `base.fim` andam juntos. O resultado passa por {@see normalizar()}.
     *
     * @param Estado               $estado
     * @param array<string, mixed> $patch  validado por {@see exigirPatchValido()}
     *
     * @return Estado
     */
    public static function mesclar(array $estado, array $patch): array
    {
        $novo = $estado;
        foreach ($patch as $campo => $valor) {
            if (('base' === $campo || 'av' === $campo) && is_array($valor)) {
                $novo[$campo] = array_merge($estado[$campo], $valor);
            } elseif ('pro' === $campo && is_array($valor)) {
                foreach ($valor as $fase => $progresso) {
                    $novo['pro'][$fase] = array_merge($estado['pro'][$fase] ?? self::progressoVazio(), (array) $progresso);
                }
            } elseif ('fim' !== $campo) {
                $novo[$campo] = $valor;
            }
        }
        // `fim` (nome antigo) e `base.fim` andam juntos; no mesmo patch, `fim` vence (igual ao JS).
        if (array_key_exists('fim', $patch)) {
            $novo['base']['fim'] = $patch['fim'];
        }
        unset($novo['fim']);

        return self::normalizar($novo);
    }

    /** @return Progresso */
    private static function progressoVazio(): array
    {
        return ['fim' => false, 'passo' => 0, 'vezes' => 0];
    }

    /** @return Progresso */
    private static function progresso(mixed $valor): array
    {
        $progresso = self::progressoVazio();
        if (!is_array($valor)) {
            return $progresso;
        }
        if (is_bool($valor['fim'] ?? null)) {
            $progresso['fim'] = $valor['fim'];
        }
        $passo = $valor['passo'] ?? null;
        if (is_int($passo) && self::inteiroEntre($passo, self::PASSO_MAXIMO)) {
            $progresso['passo'] = $passo;
        }
        $vezes = $valor['vezes'] ?? null;
        if (is_int($vezes) && self::inteiroEntre($vezes, self::VEZES_MAXIMO)) {
            $progresso['vezes'] = $vezes;
        }

        return $progresso;
    }

    private static function patchDeProgressoValido(mixed $valor): bool
    {
        if (!is_array($valor) || !self::objeto($valor)) {
            return false;
        }
        foreach ($valor as $campo => $v) {
            $ok = match ($campo) {
                'fim' => is_bool($v),
                'passo' => self::inteiroEntre($v, self::PASSO_MAXIMO),
                'vezes' => self::inteiroEntre($v, self::VEZES_MAXIMO),
                default => false,
            };
            if (!$ok) {
                return false;
            }
        }

        return true;
    }

    private static function patchDasFasesValido(mixed $valor): bool
    {
        if (!is_array($valor) || !self::objeto($valor)) {
            return false;
        }
        foreach ($valor as $fase => $progresso) {
            if (!in_array($fase, self::FASES, true) || !self::patchDeProgressoValido($progresso)) {
                return false;
            }
        }

        return true;
    }

    private static function sessaoValida(mixed $valor): bool
    {
        if (!is_array($valor) || array_is_list($valor)) {
            return false;
        }
        foreach (array_keys($valor) as $campo) {
            if (!in_array($campo, ['tr', 'passo', 'fase'], true)) {
                return false;
            }
        }

        return in_array($valor['tr'] ?? null, ['base', 'av', 'pro'], true)
            && self::inteiroEntre($valor['passo'] ?? null, self::PASSO_MAXIMO)
            && (!array_key_exists('fase', $valor) || in_array($valor['fase'], self::FASES, true));
    }

    /**
     * @param array<mixed> $valor validado por {@see sessaoValida()}
     *
     * @return array{tr: string, passo: int, fase: string}
     */
    private static function sessao(array $valor): array
    {
        /** @var array{tr: string, passo: int, fase?: string} $valor */
        return ['tr' => $valor['tr'], 'passo' => $valor['passo'], 'fase' => $valor['fase'] ?? self::FASES[0]];
    }

    /**
     * Objeto JSON: array associativo; `{}` chega do json_decode como lista vazia e vale como objeto vazio.
     *
     * @param array<mixed> $valor
     */
    private static function objeto(array $valor): bool
    {
        return !array_is_list($valor) || [] === $valor;
    }

    private static function fonteValida(mixed $valor): bool
    {
        return self::inteiroEntre($valor, 2);
    }

    private static function inteiroEntre(mixed $valor, int $maximo): bool
    {
        return is_int($valor) && $valor >= 0 && $valor <= $maximo;
    }
}
