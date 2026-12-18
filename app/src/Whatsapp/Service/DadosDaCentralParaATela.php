<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Whatsapp\Controller\CentralDoWhatsappController;
use App\Whatsapp\UseCase\EnviarArquivosDaCentralUseCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * O que a tela da central recebe nos `data-*` da raiz (`templates/whatsapp/_central.html.twig`): as URLs das rotas da
 * {@see CentralDoWhatsappController} (com `__ID__` no lugar do id da conversa ou da mensagem), o token CSRF e quem está usando.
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
     * @return array{urlConversas: string, urlConversa: string, urlLida: string, urlResponder: string, urlNota: string, urlArquivos: string, urlContato: string, urlEncaminhar: string, urlImportante: string, urlDestaque: string, urlApagar: string, urlSalvarContato: string, urlApagarArquivo: string, limiteArquivo: int, csrf: string, eu: array{id: ?int, nome: string, primario: bool}, ehPrimario: bool}
     */
    public function para(User $usuario, bool $ehPrimario): array
    {
        return [
            'urlConversas' => $this->urls->generate('whatsapp_central_conversas'),
            'urlConversa' => $this->modelo('whatsapp_central_conversa'),
            'urlLida' => $this->modelo('whatsapp_central_lida'),
            'urlResponder' => $this->modelo('whatsapp_central_responder'),
            'urlNota' => $this->modelo('whatsapp_central_nota'),
            'urlArquivos' => $this->modelo('whatsapp_central_arquivos'),
            'urlContato' => $this->modelo('whatsapp_central_enviar_contato'),
            'urlEncaminhar' => $this->modelo('whatsapp_central_encaminhar'),
            'urlImportante' => $this->modelo('whatsapp_central_importante'),
            'urlDestaque' => $this->modelo('whatsapp_central_destaque'),
            'urlApagar' => $this->modelo('whatsapp_central_apagar_mensagem'),
            'urlSalvarContato' => $this->modelo('whatsapp_central_salvar_contato'),
            'urlApagarArquivo' => $this->modelo('whatsapp_central_apagar_arquivo'),
            // Um número só: o mesmo que o servidor usa para recusar o documento grande.
            'limiteArquivo' => EnviarArquivosDaCentralUseCase::LIMITE_DOCUMENTO,
            'csrf' => $this->csrf->getToken(CentralDoWhatsappController::CSRF)->getValue(),
            'eu' => ['id' => $usuario->getId(), 'nome' => (string) $usuario->getFullName(), 'primario' => $ehPrimario],
            'ehPrimario' => $ehPrimario,
        ];
    }

    private function modelo(string $rota): string
    {
        return str_replace((string) self::ID_MODELO, '__ID__', $this->urls->generate($rota, ['id' => self::ID_MODELO]));
    }
}
