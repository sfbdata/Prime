<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\Enum\ModalidadeDoAtendimento;
use App\MasterMed\Enum\PapelDoUsuario;
use App\MasterMed\Enum\SituacaoDaAgenda;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\SituacaoDaIndicacao;
use App\MasterMed\Enum\SituacaoDoArtigo;
use App\MasterMed\Enum\SituacaoDoChamado;
use App\MasterMed\Enum\SituacaoDoSite;
use App\MasterMed\Enum\SituacaoDoUsuario;
use App\MasterMed\Enum\TipoDoChamado;
use App\MasterMed\Exception\FatoRecusado;

/**
 * A lista fechada das chaves de `dados` na API 1 (spec master-med 8, "Chaves dos dados na API 1", v1 de 08/12). Cada
 * tipo leva TODAS as suas chaves (retrato completo); `null` só onde a regra diz. Chave a mais, chave a menos, valor de
 * tipo, opção ou tamanho errado e objeto aninhado recusam a mensagem inteira com {@see FatoRecusado}.
 *
 * Os limites dos números e dos textos seguem as colunas do espelho quando elas são menores que o contrato (o tamanho
 * da coluna manda). A lista de proibidos (seção 8) só escolhe o código do erro: qualquer chave fora da lista do tipo
 * recusa a mensagem de todo jeito.
 */
final class ListaFechadaDosFatos
{
    private const INTEIRO = 2147483647;
    private const PEQUENO = 32767;

    private const PADRAO_DO_CODIGO = '/^[a-z0-9_]{1,40}$/D';
    private const PADRAO_DO_MOTIVO = '/^[a-z0-9_]{1,60}$/D';

    /** Nomes proibidos já normalizados (sem acento, minúsculos, sem `_`). */
    private const PROIBIDOS = [
        'cpf', 'rg', 'documento', 'nascimento', 'datadenascimento', 'telefone', 'celular', 'whatsapp', 'email',
        'endereco', 'cep', 'convenio', 'foto', 'paciente', 'pacienteid', 'prontuario', 'anamnese', 'queixa',
        'examefisico', 'hipotese', 'diagnostico', 'cid', 'conduta', 'evolucao', 'prescricao', 'receita', 'atestado',
        'laudo', 'exame', 'anexo', 'arquivo', 'imagem', 'consulta', 'horario', 'agendamento', 'observacao', 'mensagem',
        'sala', 'link', 'gravacao', 'consentimento', 'valordaconsulta', 'recibo', 'cobranca', 'pix', 'chavepix', 'banco',
        'agencia', 'contabancaria', 'senha', 'hash', 'segredo', 'token', 'totp', 'ip', 'useragent', 'navegador',
        'termopesquisado', 'pagina', 'corpo', 'texto', 'conteudo', 'resposta', 'receitas', 'atestados', 'laudos',
    ];

    /** Verdadeiro para um tipo com chaves fechadas na v1. */
    public function conhece(string $tipo): bool
    {
        return $this->camposDo($tipo) !== null;
    }

    /**
     * Confere os dados do tipo e os devolve como chegaram.
     *
     * @return array<string, mixed>
     */
    public function validar(string $tipo, \stdClass $dados): array
    {
        $campos = $this->camposDo($tipo) ?? throw new FatoRecusado(FatoRecusado::TIPO_DESCONHECIDO, 'tipo');
        $recebidos = get_object_vars($dados);
        $this->exigirSemChaveAMais($campos, $recebidos);
        $this->exigirTodasAsChaves($campos, $recebidos);
        foreach ($campos as $campo => $regra) {
            if (!$this->valorCabe($regra, $recebidos[$campo])) {
                throw new FatoRecusado(FatoRecusado::VALOR_INVALIDO, $campo);
            }
        }

        return $recebidos;
    }

    /** Verdadeiro quando o nome, sem acento, em minúsculas e sem `_`, está na lista de proibidos da seção 8. */
    public static function ehProibido(string $nome): bool
    {
        $semAcento = (string) preg_replace('/\p{Mn}/u', '', (string) \Normalizer::normalize($nome, \Normalizer::FORM_D));

        return \in_array(str_replace('_', '', mb_strtolower($semAcento)), self::PROIBIDOS, true);
    }

    /**
     * @param array<string, array{0: string, 1: bool, 2?: mixed, 3?: mixed}> $campos
     * @param array<array-key, mixed>                                         $recebidos
     */
    private function exigirSemChaveAMais(array $campos, array $recebidos): void
    {
        $aMais = array_map('strval', array_keys(array_diff_key($recebidos, $campos)));
        foreach ($aMais as $nome) {
            if (self::ehProibido($nome)) {
                throw new FatoRecusado(FatoRecusado::CAMPO_PROIBIDO, $nome);
            }
        }
        if ($aMais !== []) {
            throw new FatoRecusado(FatoRecusado::CAMPO_DESCONHECIDO, $aMais[0]);
        }
    }

    /**
     * @param array<string, array{0: string, 1: bool, 2?: mixed, 3?: mixed}> $campos
     * @param array<array-key, mixed>                                         $recebidos
     */
    private function exigirTodasAsChaves(array $campos, array $recebidos): void
    {
        foreach (array_keys($campos) as $campo) {
            if (!\array_key_exists($campo, $recebidos)) {
                throw new FatoRecusado(FatoRecusado::CAMPO_AUSENTE, $campo);
            }
        }
    }

    /** @param array{0: string, 1: bool, 2?: mixed, 3?: mixed} $regra */
    private function valorCabe(array $regra, mixed $valor): bool
    {
        if ($valor === null) {
            return $regra[1];
        }

        return match ($regra[0]) {
            'inteiro' => \is_int($valor) && $valor >= $regra[2] && $valor <= $regra[3],
            'texto' => \is_string($valor) && $this->textoCabe($valor, (int) $regra[2], (int) $regra[3]),
            'opcao' => \is_string($valor) && \in_array($valor, (array) $regra[2], true),
            'padrao' => \is_string($valor) && preg_match((string) $regra[2], $valor) === 1,
            'data' => \is_string($valor) && InstanteDoMed::data($valor) !== null,
            'instante' => \is_string($valor) && InstanteDoMed::instante($valor) !== null,
            'mes' => \is_string($valor) && InstanteDoMed::mesValido($valor),
            'logico' => \is_bool($valor),
            'codigos' => \is_array($valor) && $this->codigosCabem($valor),
            default => false,
        };
    }

    private function textoCabe(string $valor, int $minimo, int $maximo): bool
    {
        $tamanho = mb_strlen($valor);

        return $tamanho >= $minimo && $tamanho <= $maximo && preg_match('/\p{Cc}/u', $valor) !== 1;
    }

    /** @param array<array-key, mixed> $valor */
    private function codigosCabem(array $valor): bool
    {
        if (!array_is_list($valor) || \count($valor) > 20) {
            return false;
        }
        foreach ($valor as $codigo) {
            if (!\is_string($codigo) || preg_match(self::PADRAO_DO_CODIGO, $codigo) !== 1) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, array{0: string, 1: bool, 2?: mixed, 3?: mixed}>|null */
    private function camposDo(string $tipo): ?array
    {
        return match ($tipo) {
            'conta.criada', 'conta.atualizada' => $this->camposDaConta(),
            'usuario.criado', 'usuario.atualizado', 'usuario.removido' => $this->camposDoUsuario(),
            'ordem.confirmada', 'ordem.recusada' => $this->camposDaOrdem(),
            'chamado.aberto', 'chamado.atualizado' => $this->camposDoChamado(),
            'orcamento.respondido' => $this->camposDoOrcamento(),
            'artigo.enviado', 'artigo.atualizado' => $this->camposDoArtigo(),
            'indicacao.criada', 'indicacao.atualizada' => $this->camposDaIndicacao(),
            'consumo.do_mes' => $this->camposDoConsumo(),
            'site.visitas_do_dia' => $this->camposDasVisitas(),
            default => null,
        };
    }

    /** @return array<string, array{0: string, 1: bool, 2?: mixed, 3?: mixed}> */
    private function camposDaConta(): array
    {
        return [
            'id' => self::inteiro(1, self::INTEIRO),
            'nomeDoMedico' => self::texto(1, 160),
            'especialidade' => self::texto(0, 120, true),
            'cidade' => self::texto(0, 120, true),
            'uf' => self::padrao('/^[A-Z]{2}$/D', true),
            'modalidade' => self::opcao(self::valores(ModalidadeDoAtendimento::cases()), true),
            'agenda' => self::opcao(self::valores(SituacaoDaAgenda::cases()), true),
            'enderecoDoSite' => self::texto(0, 190, true),
            'situacaoDoSite' => self::opcao(self::valores(SituacaoDoSite::cases())),
            'motivosDoSite' => ['codigos', false],
            'situacaoDaConta' => self::opcao(self::valores(SituacaoDaConta::cases())),
            'questionario' => self::inteiro(0, 100, true),
            'criadaEm' => ['data', false],
            'ultimoAcesso' => ['data', true],
        ];
    }

    /** @return array<string, array{0: string, 1: bool, 2?: mixed, 3?: mixed}> */
    private function camposDoUsuario(): array
    {
        return [
            'id' => self::inteiro(1, self::INTEIRO),
            'conta' => self::inteiro(1, self::INTEIRO),
            'nome' => self::texto(1, 160),
            'papel' => self::opcao(self::valores(PapelDoUsuario::cases())),
            'situacao' => self::opcao(self::valores(SituacaoDoUsuario::cases())),
        ];
    }

    /** @return array<string, array{0: string, 1: bool, 2?: mixed, 3?: mixed}> */
    private function camposDaOrdem(): array
    {
        return [
            'ordem' => self::padrao('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D'),
            'tipo' => self::padrao('/^(?=.{3,40}$)[a-z_]+\.[a-z_]+$/D'),
            'conta' => self::inteiro(1, self::INTEIRO, true),
            'motivo' => self::padrao(self::PADRAO_DO_MOTIVO, true),
        ];
    }

    /** @return array<string, array{0: string, 1: bool, 2?: mixed, 3?: mixed}> */
    private function camposDoChamado(): array
    {
        return [
            'id' => self::inteiro(1, self::INTEIRO),
            'conta' => self::inteiro(1, self::INTEIRO),
            'tipo' => self::opcao(self::valores(TipoDoChamado::cases())),
            'assunto' => self::texto(1, 120),
            'abertoEm' => ['instante', false],
            'situacao' => self::opcao(self::valores(SituacaoDoChamado::cases())),
            'minutos' => self::inteiro(0, self::INTEIRO, true),
            'valorDaHoraCentavos' => self::inteiro(0, PHP_INT_MAX, true),
            'aprovadoEm' => ['instante', true],
        ];
    }

    /** @return array<string, array{0: string, 1: bool, 2?: mixed, 3?: mixed}> */
    private function camposDoOrcamento(): array
    {
        return [
            'chamado' => self::inteiro(1, self::INTEIRO),
            'aceito' => ['logico', false],
            'respondidoEm' => ['instante', false],
        ];
    }

    /** @return array<string, array{0: string, 1: bool, 2?: mixed, 3?: mixed}> */
    private function camposDoArtigo(): array
    {
        return [
            'id' => self::inteiro(1, self::INTEIRO),
            'conta' => self::inteiro(1, self::INTEIRO),
            'titulo' => self::texto(1, 160),
            'autor' => self::texto(1, 120),
            'data' => ['data', false],
            'resultadoDaConferencia' => self::padrao(self::PADRAO_DO_CODIGO, true),
            'motivo' => self::padrao(self::PADRAO_DO_MOTIVO, true),
            'situacao' => self::opcao(self::valores(SituacaoDoArtigo::cases())),
        ];
    }

    /** @return array<string, array{0: string, 1: bool, 2?: mixed, 3?: mixed}> */
    private function camposDaIndicacao(): array
    {
        return [
            'id' => self::inteiro(1, self::INTEIRO),
            'conta' => self::inteiro(1, self::INTEIRO),
            'nomeDoIndicado' => self::texto(1, 120),
            'data' => ['data', false],
            'situacao' => self::opcao(self::valores(SituacaoDaIndicacao::cases())),
        ];
    }

    /** @return array<string, array{0: string, 1: bool, 2?: mixed, 3?: mixed}> */
    private function camposDoConsumo(): array
    {
        return [
            'conta' => self::inteiro(1, self::INTEIRO),
            'mes' => ['mes', false],
            'atendimentos' => self::inteiro(0, self::INTEIRO),
            'documentos' => self::inteiro(0, self::INTEIRO),
            'armazenamentoUsadoBytes' => self::inteiro(0, PHP_INT_MAX),
            'armazenamentoLimiteBytes' => self::inteiro(0, PHP_INT_MAX, true),
            'usuarios' => self::inteiro(0, self::PEQUENO),
            'limiteDeUsuarios' => self::inteiro(0, self::PEQUENO, true),
        ];
    }

    /** @return array<string, array{0: string, 1: bool, 2?: mixed, 3?: mixed}> */
    private function camposDasVisitas(): array
    {
        return [
            'conta' => self::inteiro(1, self::INTEIRO),
            'dia' => ['data', false],
            'origem' => self::opcao(['site', 'instagram', 'whatsapp', 'google', 'facebook', 'outro']),
            'visitas' => self::inteiro(0, self::INTEIRO),
            'contatos' => self::inteiro(0, self::INTEIRO),
        ];
    }

    /** @return array{0: string, 1: bool, 2: int, 3: int} */
    private static function inteiro(int $minimo, int $maximo, bool $nulo = false): array
    {
        return ['inteiro', $nulo, $minimo, $maximo];
    }

    /** @return array{0: string, 1: bool, 2: int, 3: int} */
    private static function texto(int $minimo, int $maximo, bool $nulo = false): array
    {
        return ['texto', $nulo, $minimo, $maximo];
    }

    /**
     * @param list<string> $valores
     *
     * @return array{0: string, 1: bool, 2: list<string>}
     */
    private static function opcao(array $valores, bool $nulo = false): array
    {
        return ['opcao', $nulo, $valores];
    }

    /** @return array{0: string, 1: bool, 2: string} */
    private static function padrao(string $padrao, bool $nulo = false): array
    {
        return ['padrao', $nulo, $padrao];
    }

    /**
     * @param list<\BackedEnum> $casos
     *
     * @return list<string>
     */
    private static function valores(array $casos): array
    {
        return array_map(static fn (\BackedEnum $caso): string => (string) $caso->value, $casos);
    }
}
