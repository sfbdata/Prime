<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Enum\MotivoDaRecusaDoEnvio;
use App\Whatsapp\Enum\SituacaoDoModelo;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use Psr\Clock\ClockInterface;

/**
 * A guarda única de todo envio do escritório ao cliente pelo WhatsApp (spec whatsapp-api-oficial-1812, §9 O2). Roda
 * antes de CADA envio, também no worker da fila, logo antes de chamar a Meta: o que valia quando a mensagem entrou na
 * fila pode não valer mais (o cliente pediu para sair, a janela fechou).
 *
 * A ordem das recusas é a da tela: primeiro o que trava a conversa inteira, depois o que depende do tipo do envio.
 *
 * 1. Contato bloqueado pelo escritório: nada sai.
 * 2. Texto livre (resposta, arquivo, contato, encaminhar, mensagem automática): só com a janela de 24 horas aberta.
 * 3. Modelo: só aprovado pela Meta. Com a janela aberta, sai como resposta. Fora dela, é o escritório quem abre a
 *    conversa: precisa de vaga no limite de destinatários em 24 horas da conta.
 *
 * O consentimento e o descadastro não travam a conversa individual (decisões B14 e B15 do Samuel, 18/12/2026: o
 * cliente tem contrato com o escritório). O descadastro só tira o contato do envio em massa (3.1), e "SAIR" é uma
 * mensagem comum.
 *
 * Não confere a conexão, a chave do Master nem a permissão de quem envia: isso é de quem chama.
 */
final readonly class GuardaDeEnvioDoWhatsapp
{
    /** A janela de atendimento da Meta: 24 horas desde a última mensagem do cliente. */
    public const JANELA = '+24 hours';

    public function __construct(
        private MensagemDoWhatsappRepository $mensagens,
        private ConexaoWhatsappRepository $conexoes,
        private ClockInterface $relogio,
    ) {
    }

    /** Se a janela de 24 horas está aberta: o cliente escreveu há menos de 24 horas. */
    public function janelaAberta(ConversaDoWhatsapp $conversa): bool
    {
        $fecha = $this->janelaFechaEm($conversa);

        return null !== $fecha && $this->agora() < $fecha;
    }

    /** Quando a janela fecha (ou fechou); nulo se o cliente nunca escreveu. */
    public function janelaFechaEm(ConversaDoWhatsapp $conversa): ?\DateTimeImmutable
    {
        return $conversa->getUltimaDoClienteEm()?->modify(self::JANELA);
    }

    /** Por que o texto livre não pode sair agora, ou nulo se pode. */
    public function motivoParaTexto(ConversaDoWhatsapp $conversa): ?MotivoDaRecusaDoEnvio
    {
        return $this->motivoDaConversa($conversa)
            ?? ($this->janelaAberta($conversa) ? null : MotivoDaRecusaDoEnvio::ForaDaJanela);
    }

    /** Por que o modelo, na situação que tem agora, não pode sair, ou nulo se pode. */
    public function motivoParaModelo(ConversaDoWhatsapp $conversa, SituacaoDoModelo $situacao): ?MotivoDaRecusaDoEnvio
    {
        $bloqueio = $this->motivoDaConversa($conversa);
        if (null !== $bloqueio) {
            return $bloqueio;
        }
        if (!$situacao->podeSerEnviado()) {
            return MotivoDaRecusaDoEnvio::ModeloNaoAprovado;
        }
        if ($this->janelaAberta($conversa)) {
            return null;
        }

        return $this->temVagaNoLimite($conversa) ? null : MotivoDaRecusaDoEnvio::CotaEsgotada;
    }

    /** @throws EnvioRecusado */
    public function exigirTexto(ConversaDoWhatsapp $conversa): void
    {
        $motivo = $this->motivoParaTexto($conversa);
        if (null !== $motivo) {
            throw new EnvioRecusado($motivo);
        }
    }

    /** @throws EnvioRecusado */
    public function exigirModelo(ConversaDoWhatsapp $conversa, SituacaoDoModelo $situacao): void
    {
        $motivo = $this->motivoParaModelo($conversa, $situacao);
        if (null !== $motivo) {
            throw new EnvioRecusado($motivo);
        }
    }

    /**
     * Trava a cota de destinatários do escritório da conversa até o fim da transação aberta por quem chama (B5): a
     * conferência da vaga ({@see motivoParaModelo()}) e a gravação da pendente ficam sob a mesma trava.
     */
    public function travarACota(ConversaDoWhatsapp $conversa): void
    {
        $tenant = $conversa->getTenant();
        if (null !== $tenant) {
            $this->mensagens->travarACotaDoEscritorio($tenant);
        }
    }

    private function motivoDaConversa(ConversaDoWhatsapp $conversa): ?MotivoDaRecusaDoEnvio
    {
        return $conversa->getContato()->estaBloqueado() ? MotivoDaRecusaDoEnvio::Bloqueado : null;
    }

    /**
     * O limite de destinatários da Meta conta pessoas diferentes em 24 horas corridas. Quem já recebeu modelo nesse
     * período não ocupa vaga nova. Sem o limite lido da Meta, não segura: a própria Meta recusa (erro 131056/130429) e
     * o erro aparece na mensagem.
     */
    private function temVagaNoLimite(ConversaDoWhatsapp $conversa): bool
    {
        $tenant = $conversa->getTenant();
        $limite = null === $tenant ? null : $this->conexoes->doEscritorio($tenant)?->getLimiteDeDestinatarios();
        if (null === $tenant || null === $limite) {
            return true;
        }
        $desde = $this->agora()->modify('-24 hours');
        if ($this->mensagens->conversaRecebeuModeloDesde($conversa, $desde)) {
            return true;
        }

        return $this->mensagens->conversasComModeloDesde($tenant, $desde) < $limite;
    }

    private function agora(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->relogio->now());
    }
}
