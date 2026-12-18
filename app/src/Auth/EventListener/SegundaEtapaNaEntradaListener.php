<?php

declare(strict_types=1);

namespace App\Auth\EventListener;

use App\Auth\DoisFatores\CodigoPorEmail;
use App\Auth\DoisFatores\EnvioDoCodigoRecusado;
use App\Auth\DoisFatores\ForaDeOrdem;
use App\Auth\DoisFatores\PendenciaDaSegundaEtapa;
use App\Auth\DoisFatores\SegundaEtapaPendente;
use App\Auth\DTO\IdentidadeDoGoogle;
use App\Auth\Enum\FormaDaSegundaEtapa;
use App\Auth\UseCase\EnviarCodigoPorEmailUseCase;
use App\Entity\Auth\User;
use App\Security\GoogleAuthenticator;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Debug\TraceableAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\RememberMeAuthenticator;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A entrada de quem tem a verificação em duas etapas ativa (spec duas-etapas, "Entrada: a sessão só nasce depois do
 * código"). Vale para os três autenticadores do firewall `main` (senha, Google e Facebook), senão o login social seria
 * um atalho.
 *
 * 1. `CheckPassportEvent`, prioridade -16 (depois do CheckCredentialsListener, 0): a senha já foi conferida. Com a
 *    verificação ativa, guarda a pendência na sessão (com id novo) e lança {@see SegundaEtapaPendente}: nenhum token,
 *    nenhum cookie, nenhum `LoginSuccessEvent` (aviso de acesso novo, acesso diário, monitor, marca da sessão).
 *    Na forma e-mail, o código sai nesse momento, depois da senha ou do Google conferidos (spec
 *    entrada-google-apple-codigo-por-email): nenhuma tela diz "enviamos um código" antes disso. A falha do envio vira
 *    aviso dentro da janela, que oferece reenviar ou o código de recuperação.
 * 2. `LoginFailureEvent`, prioridade 64 (antes dos outros): responde com o /login, tira o erro que o autenticador
 *    gravou e para a propagação. Assim o monitor do Master não conta falha de senha e o limitador do login não gasta
 *    tentativa: a senha estava certa.
 */
final class SegundaEtapaNaEntradaListener
{
    private const MANTER_CONECTADO = '_remember_me';

    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly ClockInterface $relogio,
        private readonly RequestStack $requestStack,
        private readonly EnviarCodigoPorEmailUseCase $enviarCodigo,
        private readonly TranslatorInterface $tradutor,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[AsEventListener(event: CheckPassportEvent::class, priority: -16, dispatcher: 'security.event_dispatcher.main')]
    public function aoConferirPassaporte(CheckPassportEvent $event): void
    {
        $passaporte = $event->getPassport();
        $usuario = $passaporte->getUser();
        if (!$usuario instanceof User || !$usuario->temDoisFatores() || !self::credenciaisConferidas($passaporte)) {
            return;
        }
        // A volta pelo cookie de "Manter conectado" não pede o código: o cookie só nasce depois dele, e ativar a
        // verificação apaga as séries antigas (spec duas-etapas, "Manter conectado").
        if (RememberMeAuthenticator::class === self::classeDo($event->getAuthenticator())) {
            return;
        }
        // Conta "a confirmar" segue o caminho de hoje: o UserChecker a recusa depois, com o aviso dela.
        if (!$usuario->isEmailConfirmado()) {
            return;
        }

        $request = $this->requestStack->getMainRequest();
        if (null !== $request && $request->hasSession()) {
            $this->guardarPendencia($request, $usuario, $event->getAuthenticator(), $passaporte);
        }

        throw new SegundaEtapaPendente();
    }

    #[AsEventListener(event: LoginFailureEvent::class, priority: 64, dispatcher: 'security.event_dispatcher.main')]
    public function aoFalharEntrada(LoginFailureEvent $event): void
    {
        if (!$event->getException() instanceof SegundaEtapaPendente) {
            return;
        }
        $request = $event->getRequest();
        if ($request->hasSession()) {
            $request->getSession()->remove(SecurityRequestAttributes::AUTHENTICATION_ERROR);
        }

        $event->setResponse(new RedirectResponse($this->urlGenerator->generate('app_login')));
        $event->stopPropagation();
    }

    private function guardarPendencia(Request $request, User $usuario, AuthenticatorInterface $autenticador, Passport $passaporte): void
    {
        $sessao = $request->getSession();
        // Id de sessão novo: quem conhecia o id antigo não herda a entrada que espera o código.
        $sessao->migrate(true);
        $identidade = $request->attributes->get(GoogleAuthenticator::IDENTIDADE);
        $porEmail = FormaDaSegundaEtapa::Email === $usuario->getFormaDaSegundaEtapa();

        $pendencia = new PendenciaDaSegundaEtapa(
            (int) $usuario->getId(),
            $this->relogio->now()->getTimestamp(),
            self::marcouManterConectado($request, $passaporte),
            self::classeDo($autenticador),
            $identidade instanceof IdentidadeDoGoogle ? $identidade->paraSessao() : null,
            $usuario->getFormaDaSegundaEtapa(),
            $porEmail ? CodigoPorEmail::mascarar((string) $usuario->getEmail()) : '',
        );
        // O código de uma entrada anterior não vale nesta, mesmo que o envio novo seja recusado.
        CodigoPorEmail::esquecerDaEntrada($sessao);
        $pendencia->guardar($sessao);
        if ($porEmail) {
            $this->enviarCodigoDaEntrada($request, $usuario, $pendencia);
        }
    }

    /** A falha não barra a pendência: a janela abre com o aviso e oferece reenviar ou o código de recuperação. */
    private function enviarCodigoDaEntrada(Request $request, User $usuario, PendenciaDaSegundaEtapa $pendencia): void
    {
        try {
            $this->enviarCodigo->executar($usuario, CodigoPorEmail::ENTRADA, $pendencia->validaAte());

            return;
        } catch (EnvioDoCodigoRecusado $e) {
            $aviso = EnvioDoCodigoRecusado::LIMITE === $e->motivo
                ? $this->tradutor->trans('entrada.duas_etapas.envio_limite', ['minutos' => $e->minutos()])
                : $this->tradutor->trans('entrada.duas_etapas.envio_falhou');
        } catch (ForaDeOrdem|\RuntimeException $e) {
            $this->logger->error('Código por e-mail da entrada indisponível.', ['exception' => $e]);
            $aviso = $this->tradutor->trans('entrada.duas_etapas.envio_falhou');
        }
        $sessao = $request->getSession();
        if ($sessao instanceof FlashBagAwareSessionInterface) {
            $sessao->getFlashBag()->add('error', $aviso);
        }
    }

    /** Todas as credenciais do passaporte conferidas (senha, CSRF); sem isso a entrada falha pelo caminho de hoje. */
    private static function credenciaisConferidas(Passport $passaporte): bool
    {
        foreach ($passaporte->getBadges() as $badge) {
            if (!$badge->isResolved()) {
                return false;
            }
        }

        return true;
    }

    /**
     * "Manter conectado" como o CheckRememberMeConditionsListener decide: o valor explícito do badge (Google e Facebook)
     * ou o campo `_remember_me` do formulário de senha.
     */
    private static function marcouManterConectado(Request $request, Passport $passaporte): bool
    {
        $badge = $passaporte->getBadge(RememberMeBadge::class);
        if (!$badge instanceof RememberMeBadge) {
            return false;
        }
        $valor = $badge->parameters[self::MANTER_CONECTADO] ?? $request->request->all()[self::MANTER_CONECTADO] ?? null;

        return true === filter_var($valor, \FILTER_VALIDATE_BOOL);
    }

    private static function classeDo(AuthenticatorInterface $autenticador): string
    {
        return $autenticador instanceof TraceableAuthenticator ? $autenticador->getAuthenticator()::class : $autenticador::class;
    }
}
