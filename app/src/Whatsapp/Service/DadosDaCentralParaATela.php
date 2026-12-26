<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Controller\AtendimentoDoWhatsappController;
use App\Whatsapp\Controller\CentralDoWhatsappController;
use App\Whatsapp\Enum\AcaoNaConversa;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * O que a tela da central recebe nos `data-*` da raiz (`templates/whatsapp/_central.html.twig`): as URLs das rotas da
 * {@see CentralDoWhatsappController} e, desde o PR 2.3, as da {@see AtendimentoDoWhatsappController} (com `__ID__` no
 * lugar do id e `__ACAO__` no lugar da ação), o token CSRF (o mesmo nas duas), quem está usando e o nome do
 * escritório, que troca o marcador `{escritorio}` das respostas rápidas na hora de inserir o texto.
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
     * @return array<string, mixed>
     */
    public function para(User $usuario, bool $ehPrimario, Tenant $tenant, bool $vendoComo = false): array
    {
        return [
            'urlConversas' => $this->urls->generate('whatsapp_central_conversas'),
            'urlConversa' => $this->modelo('whatsapp_central_conversa'),
            'urlLida' => $this->modelo('whatsapp_central_lida'),
            'urlResponder' => $this->modelo('whatsapp_central_responder'),
            'urlNota' => $this->modelo('whatsapp_central_nota'),
            'urlDigitando' => $this->modelo('whatsapp_central_digitando'),
            'csrf' => $this->csrf->getToken(CentralDoWhatsappController::CSRF)->getValue(),
            'eu' => ['id' => $usuario->getId(), 'nome' => (string) $usuario->getFullName(), 'primario' => $ehPrimario],
            'ehPrimario' => $ehPrimario,
            'vendoComo' => $vendoComo ? (string) $usuario->getFullName() : null,
            'urlVerComo' => $this->urls->generate('whatsapp_central_ver_como'),
            'urlVerComoColaboradores' => $this->urls->generate('whatsapp_central_ver_como_colaboradores'),
            'urlVerComoSair' => $this->urls->generate('whatsapp_central_ver_como_sair'),
            'escritorio' => (string) $tenant->getName(),
        ] + $this->doAtendimento();
    }

    /** @return array<string, string> */
    private function doAtendimento(): array
    {
        // A rota da ação termina no valor do enum; o modelo troca esse final por `__ACAO__`.
        $acao = AcaoNaConversa::Fixar->value;
        $urlAcao = $this->modelo('whatsapp_conversa_acao', ['acao' => $acao]);

        return [
            'urlAcao' => substr($urlAcao, 0, -\strlen($acao)) . '__ACAO__',
            'urlTransferir' => $this->modelo('whatsapp_conversa_transferir'),
            'urlEtiquetarConversa' => $this->modelo('whatsapp_conversa_etiquetas'),
            'urlTodasLidas' => $this->urls->generate('whatsapp_conversas_lidas'),
            'urlEtiquetas' => $this->urls->generate('whatsapp_etiquetas'),
            'urlRespostas' => $this->urls->generate('whatsapp_respostas_rapidas'),
            'urlResposta' => $this->modelo('whatsapp_resposta_rapida_editar'),
            'urlRespostaExcluir' => $this->modelo('whatsapp_resposta_rapida_excluir'),
            'urlEquipe' => $this->urls->generate('whatsapp_equipe'),
        ];
    }

    /** @param array<string, string> $outros */
    private function modelo(string $rota, array $outros = []): string
    {
        return str_replace((string) self::ID_MODELO, '__ID__', $this->urls->generate($rota, ['id' => self::ID_MODELO] + $outros));
    }
}
