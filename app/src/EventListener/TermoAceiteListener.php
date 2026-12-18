<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Auth\User;
use App\Termo\Repository\AceiteTermoRepository;
use App\Termo\TermoVigente;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\RouterInterface;

/**
 * Gate de aceite dos Termos de Uso.
 *
 * Ordem em kernel.request: firewall do Symfony (prioridade 8) → este gate (7) →
 * TenantContextValidatorListener (6). Precisa rodar DEPOIS do firewall (senão getUser()
 * é null numa request real baseada em sessão) e ANTES do gate de tenant — o aceite da
 * plataforma vem antes da seleção de escritório. Sem bypass de super admin: vale para todos.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 7)]
final class TermoAceiteListener
{
    /** Marcador de sessão que evita consultar o banco a cada request. */
    public const SESSION_KEY = 'termo_aceito_versao';

    private const ROTAS_IGNORADAS = [
        'app_login',
        // Entrar com o Google: a ida e a volta acontecem antes de haver escritório ou aceite.
        'app_login_google',
        'app_login_google_volta',
        // Continuar com Facebook (PR B): a ida e a volta também acontecem antes de haver escritório ou aceite.
        'app_login_facebook',
        'app_login_facebook_volta',
        // Conferência ao vivo do cupom do Criar conta (spec login-cupom-ao-vivo): pública, vale a anônimo e a logado sem escritório.
        'auth_cadastro_cupom_conferir',
        'app_logout',
        'tenant_selecionar',
        'termo_aceite',
        'termo_aceite_registrar',
        'auth_aceite_convite',
        'auth_aceite_convite_plataforma',
        'auth_aceite_convite_criar_conta',
        'auth_aceite_convite_aceitar',
        'auth_aceite_convite_recusar',
        'auth_meu_convite',
        'auth_meu_convite_aceitar',
        'auth_meu_convite_recusar',
        // Quem está sendo parado para aceitar os Termos precisa poder ler a Política de
        // Privacidade antes de decidir. São rotas públicas e somente de leitura: liberá-las
        // aqui não afrouxa o portão do aceite, só deixa de transformar o link em beco sem saída.
        'legal_politica_privacidade',
        'legal_politica_privacidade_pdf',
        // Convite do Trabalho Externo: a criação de conta registra o aceite do termo junto.
        'trabalho_externo_convite',
        'trabalho_externo_convite_criar_conta',
        'trabalho_externo_convite_aceitar',
        // Descadastro de e-mail: link assinado aberto por quem pode nem ter conta (ou estar logado
        // em outro escritório). Não depende de termo nem de escritório; a guarda é a assinatura.
        'email_descadastro',
        'comercial_confirmar_endereco',
        'comercial_confirmar_endereco_gravar',
        'comercial_rastreio_abertura',
        'comercial_rastreio_clique',
        // Link externo do Push: página pública de terceiro, não depende de termo nem de escritório.
        'push_compartilhado',
        'push_compartilhado_codigo',
        'push_compartilhado_renovacao',
        // Link do signatário da Assinatura de documentos: página pública de terceiro, não depende de termo nem de
        // escritório (o escritório sai do documento achado pelo hash do token).
        'assinatura_eletronica_publica',
        'assinatura_eletronica_publica_codigo',
        'assinatura_eletronica_publica_assinar',
        'assinatura_eletronica_publica_recusa',
        'assinatura_eletronica_publica_arquivo',
        'assinatura_eletronica_publica_logo',
        'assinatura_eletronica_publica_rubrica',
        'assinatura_eletronica_publica_pdf',
        'assinatura_eletronica_publica_invalido',
        // Validação pública do código BJA (etapa 3): quem lê o QR do PDF pode estar logado sem escritório ou sem aceite.
        'assinatura_eletronica_publica_validar',
        'assinatura_eletronica_publica_validar_codigo',
        'assinatura_eletronica_publica_validar_consulta',
        // Cédula da assembleia de condomínio (Voto): página pública do morador, não depende de termo nem de escritório.
        'voto_assembleia_portal',
        'voto_assembleia_portal_localizar',
        'voto_assembleia_portal_solicitar',
        'voto_assembleia_portal_confirmar',
        'voto_assembleia_portal_reiniciar',
        'voto_assembleia_portal_sair_terminal',
        'voto_assembleia_cedula',
        'voto_assembleia_cedula_votar',
        'voto_assembleia_cedula_comprovante_email',
        'voto_assembleia_cedula_comprovante_pdf',
        'voto_assembleia_cedula_foto',
        'voto_assembleia_cedula_participacao',
        'voto_assembleia_cedula_presenca',
        // Página pública de vagas: sem login por desenho; quem está logado lê igual a quem não está.
        'trabalho_externo_vagas_publicas',
        'trabalho_externo_vagas_link',
        'trabalho_externo_vagas_alertas',
        'trabalho_externo_vagas_atalho', // /vagas: 301 para a página pública (AtalhoDasVagasController)
        'vagas_publicas_cta',
        // Validação do comprovante do ponto (E15, P50): a página do QR Code e a consulta da janela, abertas a quem
        // está logado sem escritório na sessão como a quem não tem conta.
        'validacao_comprovante_ponto',
        'validacao_comprovante_ponto_codigo',
        // Validação da lista de presença (Voto, M6): o QR do documento, aberto a quem está logado sem escritório ou sem aceite.
        'validacao_lista_de_presenca',
        'validacao_lista_de_presenca_codigo',
        // WhatsApp (PR 2.6): a validação do registro exportado e o download do pacote, abertos a quem está logado
        // sem escritório ou sem aceite como a quem não tem conta.
        'publico_whatsapp_validar',
        'publico_whatsapp_validar_consulta',
        'publico_whatsapp_validar_token',
        'publico_whatsapp_pacote',
        // Token e metadado do conector de I.A. (spec mcp-remoto-oauth 8): servidor para servidor, sem sessão; um 302
        // para termo_aceite quebraria a conexão. O /oauth/authorize NÃO entra: quem não aceitou os Termos aceita antes de
        // conectar.
        'conector_oauth_token',
        'conector_oauth_metadado',
        // O /mcp (os Termos são conferidos pelo PortaoDoConector a cada requisição, 5.2) e o metadado do recurso.
        'conector_mcp',
        'conector_metadado_do_recurso',
        'conector_metadado_do_recurso_raiz',
    ];

    public function __construct(
        private readonly Security $security,
        private readonly AceiteTermoRepository $aceiteTermoRepository,
        private readonly TermoVigente $termoVigente,
        private readonly RouterInterface $router,
    ) {}

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $route = (string) $request->attributes->get('_route', '');

        if ($this->deveIgnorar($route)) {
            return;
        }

        $user = $this->security->getUser();

        if (!$user instanceof User) {
            return;
        }

        $versao = $this->termoVigente->getVersao();

        if ($request->getSession()->get(self::SESSION_KEY) === $versao) {
            return;
        }

        if ($this->aceiteTermoRepository->existeAceiteVigente($user, $versao)) {
            $request->getSession()->set(self::SESSION_KEY, $versao);

            return;
        }

        $event->setResponse($this->respostaBloqueio($request));
    }

    private function deveIgnorar(string $route): bool
    {
        if (in_array($route, self::ROTAS_IGNORADAS, true)) {
            return true;
        }

        return str_starts_with($route, '_');
    }

    /**
     * Redireciona para a tela de aceite — exceto em requisições que esperam JSON (AJAX),
     * onde um 302 quebraria a chamada; nesse caso responde 403.
     */
    private function respostaBloqueio(Request $request): Response
    {
        if ($request->isXmlHttpRequest() || $request->getPreferredFormat() === 'json') {
            return new JsonResponse(
                ['erro' => 'É necessário aceitar os Termos de Uso para continuar.'],
                Response::HTTP_FORBIDDEN,
            );
        }

        return new RedirectResponse($this->router->generate('termo_aceite'));
    }
}
