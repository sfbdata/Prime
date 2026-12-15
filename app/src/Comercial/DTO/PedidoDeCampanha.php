<?php

declare(strict_types=1);

namespace App\Comercial\DTO;

use App\Comercial\Entity\CampanhaDeEmail;
use App\Comercial\Enum\BaseLegalDoEnvio;
use App\Comercial\Enum\CentralDaCampanha;
use App\Comercial\Exception\CampanhaRecusada;

/**
 * O "Enviar campanha" confirmado na tela (dc L.560; spec §8.1 e §8.4): a chave de idempotência gerada pela tela, o
 * modelo em edição (a cópia que a campanha congela), o público, a frequência (dc L.253) e a data de "Agendar" ou
 * "Primeiro envio" (dc L.254, `datetime-local`, hora local). `rastrearLeitura` é a chave "Confirmação de leitura" (F3g,
 * dc L291): ausente = não; só rastreia de fato com as duas chaves globais. `baseLegal` é a base legal que o Master
 * declara na confirmação (pedido do Farlei M1, C1): obrigatória, fora da lista é recusada.
 *
 * No modo venda (F3h, seção Indicações; dc 05 VS 21.10.26 L627) o modelo tem de ser um dos quatro fixos que a venda
 * usa ou um modelo próprio (`cu<id>`); os outros são recusados no servidor.
 *
 * `central` é a abertura do /master pelo Master Med (PR 9c): só `med` é aceito (lista fechada), e não combina com o modo
 * venda. Nula: a central de sempre, decidida pelo modo.
 */
final class PedidoDeCampanha
{
    public const DATA_INVALIDA = 'Data de agendamento inválida.';
    /** dc L627: `['convite', 'vagas', 'news', 'novidades']`, mais os modelos do usuário. */
    public const MODELOS_DA_VENDA = ['convite', 'vagas', 'news', 'novidades'];
    private const PADRAO_DA_CHAVE = '/^[A-Za-z0-9-]{16,64}$/';
    private const PADRAO_DO_PROPRIO = '/^cu[1-9]\d{0,18}$/';

    public function __construct(
        public readonly string $chave,
        public readonly MensagemDaCampanha $mensagem,
        public readonly PedidoDePublico $publico,
        public readonly string $frequencia,
        public readonly ?\DateTimeImmutable $agendarPara,
        public readonly BaseLegalDoEnvio $baseLegal,
        public readonly bool $rastrearLeitura = false,
        public readonly ?CentralDaCampanha $central = null,
    ) {
        if (preg_match(self::PADRAO_DA_CHAVE, $chave) !== 1) {
            throw new CampanhaRecusada('Pedido inválido.');
        }
        if (!\in_array($frequencia, CampanhaDeEmail::FREQUENCIAS, true)) {
            throw new CampanhaRecusada('Frequência inválida.');
        }
        if ($publico->ehVenda() && !self::modeloDaVenda($mensagem->chave)) {
            throw new CampanhaRecusada('Modelo inválido para a seção Indicações.');
        }
        if ($central === CentralDaCampanha::Med && $publico->ehVenda()) {
            throw new CampanhaRecusada('Pedido inválido.');
        }
    }

    /** A Central pedida: ausente é a de sempre (nula); `med` é a única aceita, qualquer outro valor é recusado. */
    public static function central(mixed $valor): ?CentralDaCampanha
    {
        if ($valor === null) {
            return null;
        }

        return $valor === CentralDaCampanha::Med->value ? CentralDaCampanha::Med : throw new CampanhaRecusada('Pedido inválido.');
    }

    public static function modeloDaVenda(string $chave): bool
    {
        return \in_array($chave, self::MODELOS_DA_VENDA, true) || preg_match(self::PADRAO_DO_PROPRIO, $chave) === 1;
    }

    /** @param array<mixed> $dados */
    public static function deArray(array $dados): self
    {
        $modelo = $dados['modelo'] ?? null;
        $mensagem = MensagemDaCampanha::deArray(\is_array($modelo) ? $modelo : throw new CampanhaRecusada('Pedido inválido.'));

        return new self(
            \is_string($dados['chave'] ?? null) ? $dados['chave'] : '',
            $mensagem,
            PedidoDePublico::deArray($dados, $mensagem->chave),
            \is_string($dados['frequencia'] ?? null) ? $dados['frequencia'] : CampanhaDeEmail::UNICA,
            self::data($dados['agendar'] ?? ''),
            self::baseLegal($dados['baseLegal'] ?? null),
            ($dados['rastrearLeitura'] ?? false) === true,
            self::central($dados['central'] ?? null),
        );
    }

    /** A base legal escolhida na confirmação; ausente ou fora da lista, recusa. Também usada pelo conector. */
    public static function baseLegal(mixed $valor): BaseLegalDoEnvio
    {
        return (\is_string($valor) ? BaseLegalDoEnvio::tryFrom($valor) : null) ?? throw new CampanhaRecusada(BaseLegalDoEnvio::RECUSA);
    }

    /** A data de "Agendar" (`datetime-local`): vazio é sem data; fora do formato, recusa. Também usada pela edição. */
    public static function data(mixed $valor): ?\DateTimeImmutable
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        // O `datetime-local` manda "AAAA-MM-DDTHH:MM" (com os segundos, se o navegador incluir).
        foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s'] as $formato) {
            $data = \is_string($valor) ? \DateTimeImmutable::createFromFormat('!' . $formato, $valor) : false;
            if ($data !== false && $data->format($formato) === $valor) {
                return $data;
            }
        }

        throw new CampanhaRecusada(self::DATA_INVALIDA);
    }
}
