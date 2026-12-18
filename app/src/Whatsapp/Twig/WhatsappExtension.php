<?php

declare(strict_types=1);

namespace App\Whatsapp\Twig;

use App\Whatsapp\Service\LiberacaoDoWhatsappNoEscritorio;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Funções Twig do WhatsApp:
 *
 *  - `whatsapp_liberado()`: o Master liberou o WhatsApp para o escritório da sessão (o Master passa sempre). Fica no
 *    `{% if %}` do item do menu lateral e do atalho do topo, junto de `can_access_module('whatsapp')` e
 *    `recurso_visivel('whatsapp')`.
 */
final class WhatsappExtension extends AbstractExtension
{
    public function __construct(
        private readonly LiberacaoDoWhatsappNoEscritorio $liberacao,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('whatsapp_liberado', $this->liberacao->liberadoParaOUsuarioAtual(...)),
        ];
    }
}
