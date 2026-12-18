<?php

declare(strict_types=1);

namespace App\Whatsapp\Webhook;

/**
 * O que a Meta disse de um modelo de mensagem: situação (`message_template_status_update`), qualidade
 * (`message_template_quality_update`) ou categoria (`template_category_update`). Nunca traz o texto do modelo.
 */
final readonly class MudancaNoModelo
{
    public const SITUACAO = 'message_template_status_update';
    public const QUALIDADE = 'message_template_quality_update';
    public const CATEGORIA = 'template_category_update';

    public function __construct(
        public string $wabaId,
        /** Impressão do aviso (campo, conta, hora e conteúdo): o reenvio da Meta não grava duas vezes. */
        public string $idDoAviso,
        public string $campo,
        /** A situação (APPROVED, PAUSED...), a qualidade nova (GREEN, YELLOW, RED, UNKNOWN) ou a categoria nova. */
        public string $valor,
        public ?string $idDoModelo,
        public ?string $nome,
        public ?string $idioma,
        /** O `reason` da situação, a qualidade anterior ou a categoria anterior. */
        public ?string $detalhe,
    ) {
    }
}
