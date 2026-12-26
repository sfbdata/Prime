<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Inteligencia\DTO\ConversaDoWhatsappParaAIa;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Exception\ConversaComSegredoDeJustica;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;

/**
 * O que sai de uma conversa do WhatsApp para a IA (PR 2.7, spec whatsapp-api-oficial-1812, B12; recomendações da revisão de
 * segurança de 18/12, item 5). Só a conversa aberta, nunca a lista.
 *
 * - Conversa ligada a pasta com processo em segredo de justiça: nada sai ({@see ConversaComSegredoDeJustica}).
 * - Do contato, só o primeiro nome (nunca o telefone; sem nome, "Contato").
 * - As últimas {@see MAXIMO_DE_MENSAGENS} mensagens recebidas e enviadas, cada uma cortada em {@see TAMANHO_MAXIMO};
 *   ficam de fora as notas internas, as apagadas, as de sistema e as reações. O anexo vai só como rótulo
 *   ("[imagem]", com a legenda se houver): o arquivo nunca sai. Contato compartilhado e localização vão só como rótulo.
 *
 * Quem chama já conferiu as travas e a visibilidade ({@see PortaoDasConversasParaAIa}).
 */
final readonly class ConversaParaAIa
{
    public const MAXIMO_DE_MENSAGENS = 40;
    public const TAMANHO_MAXIMO = 600;

    /** Lido a mais do banco para sobrar {@see MAXIMO_DE_MENSAGENS} depois de tirar notas, apagadas e sistema. */
    private const LEITURA = 120;

    private const ROTULOS = [
        'imagem' => '[imagem]', 'documento' => '[documento]', 'audio' => '[áudio]', 'video' => '[vídeo]',
        'figurinha' => '[figurinha]', 'contato' => '[contato compartilhado]', 'localizacao' => '[localização]',
    ];

    public function __construct(
        private MensagemDoWhatsappRepository $mensagens,
    ) {
    }

    /** @throws ConversaComSegredoDeJustica */
    public function montar(ConversaDoWhatsapp $conversa): ConversaDoWhatsappParaAIa
    {
        $this->exigirSemSegredo($conversa);

        $saida = [];
        foreach ($this->mensagens->ultimasDaConversa($conversa, self::LEITURA) as $mensagem) {
            $texto = self::textoDe($mensagem);
            if (null !== $texto) {
                $saida[] = [
                    'de' => DirecaoDaMensagem::Entrada === $mensagem->getDirecao() ? 'contato' : 'escritorio',
                    'quando' => $mensagem->getMomento()->format('d/m/Y H:i'),
                    'texto' => $texto,
                ];
            }
        }

        return new ConversaDoWhatsappParaAIa(
            (int) $conversa->getId(),
            self::primeiroNome($conversa),
            \array_slice($saida, -self::MAXIMO_DE_MENSAGENS),
            $conversa->getPasta()?->getId(),
        );
    }

    /** @throws ConversaComSegredoDeJustica */
    public function exigirSemSegredo(ConversaDoWhatsapp $conversa): void
    {
        $pasta = $conversa->getPasta();
        if (null === $pasta) {
            return;
        }
        $tenantId = $conversa->getTenant()?->getId();
        foreach ($pasta->getProcessos() as $processo) {
            if ($processo->getTenant()?->getId() === $tenantId && $processo->emSegredoDeJustica()) {
                throw new ConversaComSegredoDeJustica();
            }
        }
    }

    /** O texto que pode sair, ou null para a mensagem que fica de fora. */
    private static function textoDe(MensagemDoWhatsapp $mensagem): ?string
    {
        $tipo = $mensagem->getTipo();
        if (DirecaoDaMensagem::Nota === $mensagem->getDirecao() || null !== $mensagem->getApagadaEm()
            || TipoDeMensagem::Sistema === $tipo || TipoDeMensagem::Reacao === $tipo) {
            return null;
        }
        $texto = trim((string) $mensagem->getTexto());
        if (\in_array($tipo, [TipoDeMensagem::Contato, TipoDeMensagem::Localizacao], true)) {
            $texto = '';
        }
        $rotulo = self::ROTULOS[$tipo->value] ?? null;
        if (null !== $rotulo) {
            $texto = trim($rotulo . ' ' . $texto);
        }
        if ('' === $texto) {
            return null;
        }

        return mb_strlen($texto) > self::TAMANHO_MAXIMO ? mb_substr($texto, 0, self::TAMANHO_MAXIMO - 1) . '…' : $texto;
    }

    /** Do contato, só o primeiro nome (nunca o telefone; sem nome, "Contato"). Também usado pelo conector de I.A. (PR 2.8). */
    public static function primeiroNome(ConversaDoWhatsapp $conversa): string
    {
        $contato = $conversa->getContato();
        $nome = trim((string) ($contato->getNome() ?? $contato->getNomeNoWhatsapp()));
        $primeiro = '' === $nome ? '' : (string) preg_split('/\s+/u', $nome)[0];

        return '' === $primeiro || 1 === preg_match('/\d{4,}/', $primeiro) ? 'Contato' : $primeiro;
    }
}
