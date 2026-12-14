<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\Exception\OrdemInvalida;

/**
 * A lista fechada dos `dados` de cada ordem do Master ao Med (spec master-med 7.3, tabela "Ordens", v1 de 09/12), com
 * teto de tamanho (auditoria de segurança, PR #1120). Cada tipo leva TODAS as suas chaves; `null` só onde a regra diz.
 * Chave a mais ou a menos, valor de tipo ou tamanho errado, conta onde não cabe e `dados` acima do teto recusam a
 * ordem inteira com {@see OrdemInvalida}: nada é gravado nem enviado.
 *
 * A conta é obrigatória em todos os tipos, menos `aviso.publicar` (opcional: `null` é todas as contas) e
 * `patrocinio.*` e `configuracao.definir` (proibida: valem para todas as contas). As chaves de `configuracao.definir`
 * são proposta do BlueJus (P7b) e o PR do Med precisa confirmá-las. Texto: contado em caracteres (`mb_strlen`), UTF-8 válido e sem caractere de controle; só o
 * `texto` de `chamado.responder` e de `aviso.publicar` aceita quebra de linha. Todo padrão tem o modificador `D`: um
 * "\n" no fim não passa.
 */
final class ListaFechadaDasOrdens
{
    /** O teto do JSON de `dados`, em bytes. */
    public const TETO_DOS_DADOS = 8192;

    public const FLAGS_DO_JSON = \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR;

    public const PADRAO_DO_CODIGO = '/^[a-z0-9_]{1,60}$/D';

    private const PADRAO_DA_UF = '/^[A-Z]{2}$/D';

    private const INTEIRO = 2147483647;

    private const CONTA_OBRIGATORIA = 'obrigatoria';
    private const CONTA_OPCIONAL = 'opcional';
    private const CONTA_PROIBIDA = 'proibida';

    private const RECOMPENSAS = ['destaque_na_vitrine', 'fila_prioritaria', 'identidade_visual_revisada'];

    public function __construct(private readonly int $tetoEmBytes = self::TETO_DOS_DADOS)
    {
    }

    /** Verdadeiro para um tipo de ordem com chaves fechadas na v1. */
    public function conhece(string $tipo): bool
    {
        return $this->camposDo($tipo) !== null;
    }

    /**
     * Confere a ordem e devolve os `dados` em JSON (objeto; `{}` quando vazio), o texto que vai cifrado para o banco.
     *
     * @param array<array-key, mixed> $dados
     */
    public function validar(string $tipo, ?int $idDaConta, array $dados): string
    {
        $campos = $this->camposDo($tipo) ?? throw new OrdemInvalida(OrdemInvalida::TIPO_DESCONHECIDO, 'tipo');
        $this->exigirContaDoTipo($tipo, $idDaConta);
        $this->exigirAsMesmasChaves($campos, $dados);
        foreach ($campos as $campo => $regra) {
            if (!$this->valorCabe($regra, $dados[$campo])) {
                throw new OrdemInvalida(OrdemInvalida::VALOR_INVALIDO, $campo);
            }
        }

        return $this->dentroDoTeto($dados);
    }

    /**
     * Os `dados` em JSON, sempre como objeto (`{}` e nunca `[]` quando vazio).
     *
     * @param array<array-key, mixed> $dados
     */
    public static function codificar(array $dados): string
    {
        return json_encode($dados === [] ? new \stdClass() : $dados, self::FLAGS_DO_JSON);
    }

    /**
     * O envelope interno que vai cifrado para a coluna `med_ordem.dados`: `{"contaNoMed": <id ou null>, "dados": {...}}`.
     * Nunca é enviado assim ao Med: guarda a conta do pedido para o envio conferir com a relação (que o SET NULL pode
     * apagar). O teto vale só sobre o JSON de `dados` ({@see validar()}).
     */
    public static function envelope(?int $contaNoMed, string $dadosEmJson): string
    {
        return '{"contaNoMed":' . ($contaNoMed === null ? 'null' : (string) $contaNoMed) . ',"dados":' . $dadosEmJson . '}';
    }

    private function exigirContaDoTipo(string $tipo, ?int $idDaConta): void
    {
        $regra = $this->regraDaConta($tipo);
        if ($idDaConta === null && $regra === self::CONTA_OBRIGATORIA) {
            throw new OrdemInvalida(OrdemInvalida::CONTA_OBRIGATORIA, 'conta');
        }
        if ($idDaConta !== null && $regra === self::CONTA_PROIBIDA) {
            throw new OrdemInvalida(OrdemInvalida::CONTA_PROIBIDA, 'conta');
        }
        if ($idDaConta !== null && $idDaConta < 1) {
            throw new OrdemInvalida(OrdemInvalida::VALOR_INVALIDO, 'conta');
        }
    }

    private function regraDaConta(string $tipo): string
    {
        return match (true) {
            $tipo === 'aviso.publicar' => self::CONTA_OPCIONAL,
            str_starts_with($tipo, 'patrocinio.'), $tipo === 'configuracao.definir' => self::CONTA_PROIBIDA,
            default => self::CONTA_OBRIGATORIA,
        };
    }

    /**
     * @param array<string, array{0: string, 1: bool, 2?: mixed, 3?: mixed}> $campos
     * @param array<array-key, mixed>                                         $dados
     */
    private function exigirAsMesmasChaves(array $campos, array $dados): void
    {
        foreach (array_keys($dados) as $chave) {
            if (!\is_string($chave) || !\array_key_exists($chave, $campos)) {
                throw new OrdemInvalida(OrdemInvalida::CAMPO_DESCONHECIDO, (string) $chave);
            }
        }
        foreach (array_keys($campos) as $campo) {
            if (!\array_key_exists($campo, $dados)) {
                throw new OrdemInvalida(OrdemInvalida::CAMPO_AUSENTE, $campo);
            }
        }
    }

    /** @param array<array-key, mixed> $dados */
    private function dentroDoTeto(array $dados): string
    {
        try {
            $json = self::codificar($dados);
        } catch (\JsonException) {
            throw new OrdemInvalida(OrdemInvalida::VALOR_INVALIDO, 'dados');
        }
        if (\strlen($json) > $this->tetoEmBytes) {
            throw new OrdemInvalida(OrdemInvalida::DADOS_GRANDES, 'dados');
        }

        return $json;
    }

    /** @param array{0: string, 1: bool, 2?: mixed, 3?: mixed} $regra */
    private function valorCabe(array $regra, mixed $valor): bool
    {
        if ($valor === null) {
            return $regra[1];
        }

        return match ($regra[0]) {
            'inteiro' => \is_int($valor) && $valor >= $regra[2] && $valor <= $regra[3],
            'texto' => $this->textoCabe($valor, (int) $regra[2], (int) $regra[3], false),
            'texto_com_quebra' => $this->textoCabe($valor, (int) $regra[2], (int) $regra[3], true),
            'codigo' => \is_string($valor) && preg_match(self::PADRAO_DO_CODIGO, $valor) === 1,
            'opcao' => \is_string($valor) && \in_array($valor, (array) $regra[2], true),
            'data' => \is_string($valor) && InstanteDoMed::data($valor) !== null,
            'booleano' => \is_bool($valor),
            'dominio' => \is_string($valor) && DominioDosSites::normalizar($valor) === $valor,
            'instante' => \is_string($valor) && InstanteDoMed::instante($valor) !== null,
            'ufs' => \is_array($valor) && $this->ufsCabem($valor),
            default => false,
        };
    }

    private function textoCabe(mixed $valor, int $minimo, int $maximo, bool $aceitaQuebra): bool
    {
        if (!\is_string($valor) || !mb_check_encoding($valor, 'UTF-8')) {
            return false;
        }
        $tamanho = mb_strlen($valor);
        $semQuebra = $aceitaQuebra ? str_replace("\n", '', $valor) : $valor;

        return $tamanho >= $minimo && $tamanho <= $maximo && preg_match('/\p{Cc}/u', $semQuebra) === 0;
    }

    /** @param array<array-key, mixed> $valor */
    private function ufsCabem(array $valor): bool
    {
        if (!array_is_list($valor) || $valor === [] || \count($valor) > 27) {
            return false;
        }
        foreach ($valor as $uf) {
            if (!\is_string($uf) || preg_match(self::PADRAO_DA_UF, $uf) !== 1) {
                return false;
            }
        }

        return \count(array_unique($valor)) === \count($valor);
    }

    /** @return array<string, array{0: string, 1: bool, 2?: mixed, 3?: mixed}>|null */
    private function camposDo(string $tipo): ?array
    {
        return match ($tipo) {
            'conta.suspender', 'site.reter' => ['motivo' => ['codigo', false]],
            'conta.reativar', 'site.liberar', 'conta.excluir' => [],
            'conta.definir_limite' => ['usuarios' => self::inteiro(1, 50)],
            'aviso.publicar' => $this->camposDoAviso(),
            'chamado.responder' => ['chamado' => self::id(), 'texto' => ['texto_com_quebra', false, 1, 2000]],
            'chamado.orcar' => ['chamado' => self::id(), 'minutos' => self::id(), 'valorDaHoraCentavos' => self::id()],
            'chamado.concluir' => ['chamado' => self::id()],
            'artigo.liberar' => ['artigo' => self::id()],
            'artigo.bloquear' => ['artigo' => self::id(), 'motivo' => ['codigo', false]],
            'patrocinio.publicar' => $this->camposDoPatrocinio(),
            'patrocinio.pausar' => ['id' => self::id()],
            'recompensa.conceder' => ['recompensa' => ['opcao', false, self::RECOMPENSAS]],
            'configuracao.definir' => $this->camposDaConfiguracao(),
            default => null,
        };
    }

    /** @return array<string, array{0: string, 1: bool, 2?: mixed, 3?: mixed}> */
    private function camposDoAviso(): array
    {
        return [
            'titulo' => self::texto(1, 80),
            'texto' => ['texto_com_quebra', false, 1, 500],
            'expiraEm' => ['instante', true],
        ];
    }

    /** @return array<string, array{0: string, 1: bool, 2?: mixed, 3?: mixed}> */
    private function camposDaConfiguracao(): array
    {
        return [
            'dominio' => ['dominio', false],
            'modelo' => ['opcao', false, ['fabrica', 'neutro']],
            'armazenamentoPadraoBytes' => self::inteiro(1, \PHP_INT_MAX),
            'usuariosPorConta' => self::inteiro(1, 50),
            'agendaPadrao' => ['opcao', false, ['aberta', 'fechada']],
            'exigeQuestionario' => ['booleano', false],
            'exigeConferenciaDeCrm' => ['booleano', false],
        ];
    }

    /** @return array<string, array{0: string, 1: bool, 2?: mixed, 3?: mixed}> */
    private function camposDoPatrocinio(): array
    {
        return [
            'id' => self::id(),
            'patrocinador' => self::texto(1, 80),
            'segmento' => self::texto(1, 60),
            'peca' => self::texto(1, 160),
            'inicio' => ['data', false],
            'fim' => ['data', true],
            'ufs' => ['ufs', true],
        ];
    }

    /** @return array{0: string, 1: bool, 2: int, 3: int} */
    private static function id(): array
    {
        return self::inteiro(1, self::INTEIRO);
    }

    /** @return array{0: string, 1: bool, 2: int, 3: int} */
    private static function inteiro(int $minimo, int $maximo): array
    {
        return ['inteiro', false, $minimo, $maximo];
    }

    /** @return array{0: string, 1: bool, 2: int, 3: int} */
    private static function texto(int $minimo, int $maximo): array
    {
        return ['texto', false, $minimo, $maximo];
    }
}
