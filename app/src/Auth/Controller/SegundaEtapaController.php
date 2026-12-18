<?php

declare(strict_types=1);

namespace App\Auth\Controller;

use App\Auth\DoisFatores\CodigoPorEmail;
use App\Auth\DoisFatores\ConclusaoDaEntrada;
use App\Auth\DoisFatores\ConferenciaDoCodigo;
use App\Auth\DoisFatores\EnvioDoCodigoRecusado;
use App\Auth\DoisFatores\ForaDeOrdem;
use App\Auth\DoisFatores\PendenciaDaSegundaEtapa;
use App\Auth\DoisFatores\TentativasDemais;
use App\Auth\Enum\FormaDaSegundaEtapa;
use App\Auth\UseCase\ConferirSegundaEtapaUseCase;
use App\Auth\UseCase\EnviarCodigoPorEmailUseCase;
use App\Entity\Auth\User;
use App\Repository\UserRepository;
use App\Security\PedidoDeNavegacao;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A segunda etapa da entrada (spec duas-etapas, "Entrada"): o código do aplicativo ou o enviado por e-mail (campo
 * `codigo`, pela forma da conta) ou um código de recuperação (campo `recuperacao`), contra a pendência que a senha
 * deixou na sessão. Na forma e-mail, "Reenviar código" pede outro (spec entrada-google-apple-codigo-por-email). Público no access_control (o
 * `^/login`): quem chega aqui ainda não está logado, e só a pendência da sessão diz quem é.
 *
 * CSRF próprio, `segunda_etapa`, no campo `_token` ou no cabeçalho X-CSRF-Token. Formulário (navegação) recebe
 * redirecionamento e aviso no /login; pedido de dados (fetch) recebe JSON: `{ok, destino}` ou `{erro, mensagem}`.
 */
final class SegundaEtapaController extends AbstractController
{
    public const TOKEN = 'segunda_etapa';

    public function __construct(
        private readonly UserRepository $usuarios,
        private readonly ConferirSegundaEtapaUseCase $conferir,
        private readonly EnviarCodigoPorEmailUseCase $enviarCodigo,
        private readonly ConclusaoDaEntrada $conclusao,
        private readonly TranslatorInterface $tradutor,
        private readonly ClockInterface $relogio,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/login/segunda-etapa', name: 'app_login_segunda_etapa', methods: ['POST'])]
    public function conferir(Request $request): Response
    {
        if (!$this->tokenValido($request)) {
            return $this->recusar($request, 'token', $this->tradutor->trans('entrada.duas_etapas.token'), Response::HTTP_FORBIDDEN);
        }
        $pendencia = $this->pendenciaValida($request);
        $usuario = null === $pendencia ? null : $this->usuarios->find($pendencia->usuarioId);
        if (null === $pendencia || !$usuario instanceof User) {
            return $this->encerrar($request, 'expirada', $this->tradutor->trans('entrada.duas_etapas.expirada'), Response::HTTP_CONFLICT);
        }

        [$codigo, $porRecuperacao] = ConferenciaDoCodigo::escolher(self::campo($request, 'codigo'), self::campo($request, 'recuperacao'));
        try {
            $valeu = $this->conferir->executar($usuario, $codigo, $porRecuperacao);
        } catch (TentativasDemais $e) {
            return $this->encerrar($request, 'tentativas', $this->tradutor->trans('entrada.duas_etapas.tentativas', ['minutos' => $e->minutos]), Response::HTTP_TOO_MANY_REQUESTS);
        } catch (ForaDeOrdem) {
            return $this->encerrar($request, 'expirada', $this->tradutor->trans('entrada.duas_etapas.expirada'), Response::HTTP_CONFLICT);
        } catch (\RuntimeException $e) {
            // A chave do servidor faltou ou não abriu o segredo: falha fechada, ninguém entra.
            $this->logger->error('Verificação em duas etapas indisponível na entrada.', ['exception' => $e]);

            return $this->recusar($request, 'indisponivel', $this->tradutor->trans('entrada.duas_etapas.indisponivel'), Response::HTTP_SERVICE_UNAVAILABLE);
        }
        if (!$valeu) {
            return $porRecuperacao
                ? $this->recusar($request, 'recuperacao', $this->tradutor->trans('entrada.duas_etapas.recuperacao_errada'), Response::HTTP_UNPROCESSABLE_ENTITY)
                : $this->recusar($request, 'codigo', $this->tradutor->trans(FormaDaSegundaEtapa::Email === $usuario->getFormaDaSegundaEtapa() ? 'entrada.duas_etapas.codigo_errado_email' : 'entrada.duas_etapas.codigo_errado'), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->entrar($request, $usuario, $pendencia);
    }

    /**
     * "Reenviar código" na forma e-mail: um código novo, que anula o anterior, sem renovar o prazo da pendência. JSON
     * `{ok, mensagem, reenvioFalta, podeReenviar}` ou a recusa `{erro, mensagem, reenvioFalta?}`; a recusa do envio
     * não acaba com a pendência.
     */
    #[Route('/login/segunda-etapa/reenviar', name: 'app_login_segunda_etapa_reenviar', methods: ['POST'])]
    public function reenviar(Request $request): Response
    {
        if (!$this->tokenValido($request)) {
            return $this->recusar($request, 'token', $this->tradutor->trans('entrada.duas_etapas.token'), Response::HTTP_FORBIDDEN);
        }
        $pendencia = $this->pendenciaValida($request);
        $usuario = null === $pendencia ? null : $this->usuarios->find($pendencia->usuarioId);
        if (null === $pendencia || !$usuario instanceof User) {
            return $this->encerrar($request, 'expirada', $this->tradutor->trans('entrada.duas_etapas.expirada'), Response::HTTP_CONFLICT);
        }

        $agora = $this->relogio->now()->getTimestamp();
        try {
            $livreEm = $this->enviarCodigo->executar($usuario, CodigoPorEmail::ENTRADA, $pendencia->validaAte());
        } catch (ForaDeOrdem) {
            // A forma mudou ou a verificação foi desligada enquanto a entrada esperava: a senha é pedida de novo.
            return $this->encerrar($request, 'expirada', $this->tradutor->trans('entrada.duas_etapas.expirada'), Response::HTTP_CONFLICT);
        } catch (EnvioDoCodigoRecusado $e) {
            return $this->recusarEnvio($request, $e);
        } catch (\RuntimeException $e) {
            $this->logger->error('Código por e-mail da entrada indisponível.', ['exception' => $e]);

            return $this->recusar($request, 'indisponivel', $this->tradutor->trans('entrada.duas_etapas.indisponivel'), Response::HTTP_SERVICE_UNAVAILABLE);
        }
        $mensagem = $this->tradutor->trans('entrada.duas_etapas.reenviado', ['destino' => $pendencia->destino]);
        if (PedidoDeNavegacao::eNavegacao($request)) {
            return $this->redirectToRoute('app_login');
        }
        $situacao = CodigoPorEmail::situacao($request->getSession(), (int) $usuario->getId(), CodigoPorEmail::ENTRADA);

        return new JsonResponse(['ok' => true, 'mensagem' => $mensagem, 'reenvioFalta' => max(0, $livreEm - $agora), 'podeReenviar' => $situacao['podeReenviar']]);
    }

    private function recusarEnvio(Request $request, EnvioDoCodigoRecusado $e): Response
    {
        [$erro, $mensagem, $status] = match ($e->motivo) {
            EnvioDoCodigoRecusado::ESPERE => ['espere', $this->tradutor->trans('entrada.duas_etapas.envio_espere', ['segundos' => $e->segundos]), Response::HTTP_TOO_MANY_REQUESTS],
            EnvioDoCodigoRecusado::LIMITE => ['limite', $this->tradutor->trans('entrada.duas_etapas.envio_limite', ['minutos' => $e->minutos()]), Response::HTTP_TOO_MANY_REQUESTS],
            default => ['envio', $this->tradutor->trans('entrada.duas_etapas.envio_falhou'), Response::HTTP_SERVICE_UNAVAILABLE],
        };
        if (!PedidoDeNavegacao::eNavegacao($request)) {
            return new JsonResponse(['erro' => $erro, 'mensagem' => $mensagem, 'reenvioFalta' => EnvioDoCodigoRecusado::ESPERE === $e->motivo ? $e->segundos : 0], $status);
        }

        return $this->recusar($request, $erro, $mensagem, $status);
    }

    /** "Cancelar" na janela do código: a entrada não acontece e o login mostra o aviso do desenho. */
    #[Route('/login/segunda-etapa/cancelar', name: 'app_login_segunda_etapa_cancelar', methods: ['POST'])]
    public function cancelar(Request $request): Response
    {
        if (!$this->tokenValido($request)) {
            return $this->recusar($request, 'token', $this->tradutor->trans('entrada.duas_etapas.token'), Response::HTTP_FORBIDDEN);
        }
        PendenciaDaSegundaEtapa::esquecer($request->getSession());
        $mensagem = $this->tradutor->trans('entrada.duas_etapas.cancelada');
        if (!PedidoDeNavegacao::eNavegacao($request)) {
            return new JsonResponse(['ok' => true, 'mensagem' => $mensagem]);
        }
        $this->addFlash('warning', $mensagem);

        return $this->redirectToRoute('app_login');
    }

    private function entrar(Request $request, User $usuario, PendenciaDaSegundaEtapa $pendencia): Response
    {
        try {
            $resposta = $this->conclusao->concluir($request, $usuario, $pendencia);
        } catch (AuthenticationException $e) {
            // A conta foi desativada enquanto a entrada esperava: o login mostra a recusa de sempre.
            $request->getSession()->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, $e);

            return $this->recusar($request, 'recusada', $this->tradutor->trans($e->getMessageKey(), $e->getMessageData(), 'security'), Response::HTTP_FORBIDDEN, false);
        }
        if (null === $resposta) {
            return $this->recusar($request, 'google', $this->tradutor->trans('entrada.duas_etapas.google_falhou'), Response::HTTP_CONFLICT);
        }
        if (PedidoDeNavegacao::eNavegacao($request)) {
            return $resposta;
        }

        return new JsonResponse(['ok' => true, 'destino' => $resposta->headers->get('Location')]);
    }

    /** A pendência da sessão, se ainda vale; a vencida sai da sessão. */
    private function pendenciaValida(Request $request): ?PendenciaDaSegundaEtapa
    {
        $pendencia = PendenciaDaSegundaEtapa::daSessao($request->getSession());
        if (null !== $pendencia && $pendencia->vencida($this->relogio->now()->getTimestamp())) {
            return null;
        }

        return $pendencia;
    }

    /** Recusa que acaba com a pendência: a senha é pedida de novo. */
    private function encerrar(Request $request, string $erro, string $mensagem, int $status): Response
    {
        PendenciaDaSegundaEtapa::esquecer($request->getSession());

        return $this->recusar($request, $erro, $mensagem, $status);
    }

    private function recusar(Request $request, string $erro, string $mensagem, int $status, bool $comAviso = true): Response
    {
        if (!PedidoDeNavegacao::eNavegacao($request)) {
            return new JsonResponse(['erro' => $erro, 'mensagem' => $mensagem], $status);
        }
        if ($comAviso) {
            $this->addFlash('error', $mensagem);
        }

        return $this->redirectToRoute('app_login');
    }

    private function tokenValido(Request $request): bool
    {
        $token = $request->headers->get('X-CSRF-Token') ?? $request->request->get('_token');

        return $request->hasSession() && $this->isCsrfTokenValid(self::TOKEN, \is_string($token) ? $token : '');
    }

    /** Texto curto do formulário ou do corpo JSON; ausente ou qualquer outra coisa vira nulo. */
    private static function campo(Request $request, string $nome): ?string
    {
        $valor = $request->request->all()[$nome] ?? null;
        if (null === $valor && str_contains((string) $request->headers->get('Content-Type'), 'json')) {
            $corpo = json_decode($request->getContent(), true);
            $valor = \is_array($corpo) ? ($corpo[$nome] ?? null) : null;
        }

        return \is_string($valor) ? mb_substr($valor, 0, 64) : null;
    }
}
