<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Whatsapp\Controller\CentralDoWhatsappController;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * O que a tela da central recebe nos `data-*` da raiz (`templates/whatsapp/_central.html.twig`): as URLs das rotas da
 * {@see CentralDoWhatsappController} (com `__ID__` no lugar do id da conversa), o token CSRF e quem está usando.
 */
final readonly class DadosDaCentralParaATela
{
    private const ID_MODELO = 999999999;

    public function __construct(
        private UrlGeneratorInterface $urls,
        private CsrfTokenManagerInterface $csrf,
    ) {
    }

    /**
     * `$vendoComo`: a tela é a do colaborador que o primário escolheu no "Ver como colaborador" (F41); `eu` é ele.
     *
     * @return array{urlConversas: string, urlConversa: string, urlLida: string, urlResponder: string, urlNota: string, csrf: string, eu: array{id: ?int, nome: string, primario: bool}, ehPrimario: bool, vendoComo: ?string, urlVerComo: string, urlVerComoColaboradores: string, urlVerComoSair: string}
     */
    public function para(User $usuario, bool $ehPrimario, bool $vendoComo = false): array
    {
        return [
            'urlConversas' => $this->urls->generate('whatsapp_central_conversas'),
            'urlConversa' => $this->modelo('whatsapp_central_conversa'),
            'urlLida' => $this->modelo('whatsapp_central_lida'),
            'urlResponder' => $this->modelo('whatsapp_central_responder'),
            'urlNota' => $this->modelo('whatsapp_central_nota'),
            'csrf' => $this->csrf->getToken(CentralDoWhatsappController::CSRF)->getValue(),
            'eu' => ['id' => $usuario->getId(), 'nome' => (string) $usuario->getFullName(), 'primario' => $ehPrimario],
            'ehPrimario' => $ehPrimario,
            'vendoComo' => $vendoComo ? (string) $usuario->getFullName() : null,
            'urlVerComo' => $this->urls->generate('whatsapp_central_ver_como'),
            'urlVerComoColaboradores' => $this->urls->generate('whatsapp_central_ver_como_colaboradores'),
            'urlVerComoSair' => $this->urls->generate('whatsapp_central_ver_como_sair'),
        ];
    }

    private function modelo(string $rota): string
    {
        return str_replace((string) self::ID_MODELO, '__ID__', $this->urls->generate($rota, ['id' => self::ID_MODELO]));
    }
}
