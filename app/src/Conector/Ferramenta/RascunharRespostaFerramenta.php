<?php

declare(strict_types=1);

namespace App\Conector\Ferramenta;

use App\Conector\DTO\ChamadaDoConector;
use App\Conector\DTO\RespostaDaFerramenta;
use App\Conector\Service\ConversasDoWhatsappNoConector;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Service\GuardaDeEnvioDoWhatsapp;
use App\Whatsapp\Service\VisibilidadeDasConversas;

/**
 * `rascunhar_resposta` (`docs/specs/mcp-remoto-oauth.md`, 6.10; PR 2.8 da spec whatsapp-api-oficial-1812, B12). Leitura,
 * por decisão do Coordenador: NÃO grava nada. Confere o acesso à conversa (as travas, a B4 e o segredo de toda
 * ferramenta do WhatsApp) e devolve o rascunho conferido (até {@see MensagemDoWhatsapp::MAX_TEXTO} caracteres, o mesmo
 * teto da resposta da central), se a resposta poderia sair agora e, se não, por quê: a guarda única de envio
 * ({@see GuardaDeEnvioDoWhatsapp::motivoParaTexto()}: contato bloqueado, janela de 24 horas fechada) ou a conversa com
 * outro responsável ({@see VisibilidadeDasConversas::ehDeOutro()}). Para enviar, a `enviar_mensagem`, com confirmação.
 */
final class RascunharRespostaFerramenta implements FerramentaDoConector
{
    public const NOME = 'rascunhar_resposta';

    public const AVISO = 'O rascunho não foi salvo nem enviado. Mostre o texto à pessoa; para enviar ao cliente, use enviar_mensagem com o mesmo texto, que pede a confirmação dela pelo confirmar_acao.';

    public function __construct(
        private readonly ConversasDoWhatsappNoConector $whatsapp,
        private readonly GuardaDeEnvioDoWhatsapp $guardaDeEnvio,
        private readonly VisibilidadeDasConversas $visibilidade,
    ) {
    }

    public function nome(): string
    {
        return self::NOME;
    }

    public function titulo(): string
    {
        return 'Rascunhar a resposta do WhatsApp';
    }

    public function descricao(): string
    {
        return 'Confere um rascunho de resposta para uma conversa do WhatsApp (conversa_id e texto, até ' . MensagemDoWhatsapp::MAX_TEXTO . ' caracteres), sem salvar e sem enviar. '
            . 'Diz se a resposta poderia sair agora e, se não, por quê (por exemplo, a janela de 24 horas desde a última mensagem do cliente está fechada). '
            . 'Para enviar, use enviar_mensagem: uma pessoa confirma pelo confirmar_acao.';
    }

    public function esquemaDeEntrada(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'conversa_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'O id da conversa (veja ler_conversas).'],
                'texto' => ['type' => 'string', 'minLength' => 1, 'maxLength' => MensagemDoWhatsapp::MAX_TEXTO, 'description' => 'O texto da resposta.'],
            ],
            'required' => ['conversa_id', 'texto'],
            'additionalProperties' => false,
        ];
    }

    public function executar(array $argumentos, ChamadaDoConector $chamada): RespostaDaFerramenta
    {
        ConversasDoWhatsappNoConector::exigirCampos($argumentos, ['conversa_id', 'texto']);
        $conversaId = ConversasDoWhatsappNoConector::conversaId($argumentos);
        $texto = ConversasDoWhatsappNoConector::textoDaEntrada($argumentos);
        $conversa = $this->whatsapp->conversa($chamada, self::NOME, $conversaId);

        $deOutro = $this->visibilidade->ehDeOutro($chamada->contexto->pessoa, $chamada->contexto->escritorio, $conversa);
        $motivo = $this->guardaDeEnvio->motivoParaTexto($conversa);

        return new RespostaDaFerramenta(
            [
                'conversa_id' => $conversaId,
                'contato' => $this->whatsapp->contato($conversa, $chamada->contexto->escritorio),
                'rascunho' => $texto,
                'tamanho' => mb_strlen($texto),
                'tamanho_maximo' => MensagemDoWhatsapp::MAX_TEXTO,
                'salvo' => false,
                'enviado' => false,
                'pode_enviar_agora' => !$deOutro && $motivo === null,
                'motivo' => $deOutro ? ConversasDoWhatsappNoConector::DE_OUTRO_RESPONSAVEL : $motivo?->texto(),
                'janela_de_24_horas_aberta' => $this->guardaDeEnvio->janelaAberta($conversa),
                'janela_fecha_em' => ConversasDoWhatsappNoConector::data($this->guardaDeEnvio->janelaFechaEm($conversa)),
                'aviso' => self::AVISO,
            ],
            ids: ['conversa' => [$conversaId]],
        );
    }
}
