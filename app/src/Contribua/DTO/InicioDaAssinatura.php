<?php

declare(strict_types=1);

namespace App\Contribua\DTO;

use App\Contribua\Gateway\QrDoPix;

/**
 * O que o checkout da tela faz depois do "Assinar": ir à página do gateway, mostrar o formulário de cartão ou, no Pix
 * recorrente, mostrar o QR de autorização (`MODO_PIX`).
 */
final readonly class InicioDaAssinatura
{
    /** Pix recorrente: a tela mostra o QR (passo 2 do desenho) em vez de sair da janela. */
    public const MODO_PIX = 'pix';

    public function __construct(
        public int $pedidoId,
        /** `InicioDoCheckout::REDIRECIONAR` ou `InicioDoCheckout::FORMULARIO`. */
        public string $modo,
        public ?string $url,
        public ?string $chavePublica,
        public string $gateway,
        /** Só no Pix: o QR da primeira cobrança; null se o gateway ainda não o gerou (a tela pede de novo). */
        public ?QrDoPix $qr = null,
        /** Só no Pix: segundos que faltam do tempo limite, contados no servidor (a tela não confia no relógio do computador). */
        public ?int $segundosRestantes = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function paraJson(): array
    {
        if ($this->modo === self::MODO_PIX) {
            return ['modo' => self::MODO_PIX, 'id' => $this->pedidoId, 'qr' => self::qrParaJson($this->qr), 'segundosRestantes' => $this->segundosRestantes];
        }

        return ['pedido' => $this->pedidoId, 'modo' => $this->modo, 'url' => $this->url, 'chavePublica' => $this->chavePublica, 'gateway' => $this->gateway];
    }

    /** @return array{copiaECola: string, imagem: string, expiraEm: ?string}|null */
    public static function qrParaJson(?QrDoPix $qr): ?array
    {
        return $qr === null ? null : ['copiaECola' => $qr->copiaECola, 'imagem' => $qr->imagemBase64, 'expiraEm' => $qr->expiraEm?->format(\DATE_ATOM)];
    }
}
