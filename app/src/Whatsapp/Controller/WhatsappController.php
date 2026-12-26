<?php

declare(strict_types=1);

namespace App\Whatsapp\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use App\Whatsapp\DTO\AceitarTermosDoWhatsappInput;
use App\Whatsapp\Exception\AceiteDoWhatsappRecusadoException;
use App\Whatsapp\Exception\ConexaoDoWhatsappEmAndamentoException;
use App\Whatsapp\Exception\SoOPrimarioConectaOWhatsappException;
use App\Whatsapp\Service\DadosDaCentralParaATela;
use App\Whatsapp\Service\LiberacaoDoWhatsappNoEscritorio;
use App\Whatsapp\Service\MasterNaoLeConversas;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\VerComoColaborador;
use App\Whatsapp\UseCase\AceitarTermosDoWhatsappUseCase;
use App\Whatsapp\UseCase\ObterTelaDoWhatsappUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * WhatsApp pela API oficial da Meta, tela do escritório (desenho docs/design/whatsapp-17-12-26/22 - WhatsApp - VS
 * 17.12.26.dc.html, spec docs/specs/whatsapp-api-oficial-1812.md). PR 1.1: a tela "Conectar WhatsApp" (F11 a F13, C02)
 * e o aceite. As abas Atendimento, Envios, Conexão e Alerta chegam nos PRs seguintes.
 *
 * Três travas, como no Voto: a chave `whatsapp` de Telas e recursos (o guarda de rota devolve "em preparação" com ela
 * desligada; só o Master passa), a liberação do escritório pelo Master ({@see LiberacaoDoWhatsappNoEscritorio}) e a
 * permissão `modules.whatsapp.view`. Dar o aceite é só do primário ({@see PrimarioDoWhatsapp}), conferido aqui e no
 * caso de uso.
 */
#[Route('/whatsapp')]
final class WhatsappController extends AbstractController
{
    private const MODULO = 'whatsapp';
    public const CSRF_ACEITE = 'whatsapp_aceite';

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly PermissionChecker $permissionChecker,
        private readonly LiberacaoDoWhatsappNoEscritorio $liberacao,
        private readonly PrimarioDoWhatsapp $primario,
        private readonly ObterTelaDoWhatsappUseCase $obterTela,
        private readonly AceitarTermosDoWhatsappUseCase $aceitarTermos,
        private readonly TranslatorInterface $tradutor,
        private readonly MasterNaoLeConversas $masterNaoLe,
        private readonly DadosDaCentralParaATela $dadosDaCentral,
        private readonly VerComoColaborador $verComo,
    ) {
    }

    #[Route('', name: 'whatsapp_index', methods: ['GET'])]
    public function index(): Response
    {
        [$usuario, $tenant] = $this->assertAcesso();

        return $this->tela($usuario, $tenant);
    }

    /**
     * "Li e aceito. Conectar WhatsApp." (F13). Do formulário comum volta para a tela; com `Accept: application/json`
     * (o cadastro na Meta do PR 1.2 posta por fetch e depois abre o login da Meta) responde `{ok: true}` ou
     * `{ok: false, erro}` com 4xx.
     */
    #[Route('/aceite', name: 'whatsapp_aceite', methods: ['POST'])]
    public function aceite(Request $request): Response
    {
        [$usuario, $tenant] = $this->assertAcesso();
        $json = \in_array('application/json', $request->getAcceptableContentTypes(), true);

        if (!$this->primario->ehPrimario($usuario, $tenant)) {
            return $this->recusa($request, $usuario, $tenant, 'whatsapp.recusa.so_primario', Response::HTTP_FORBIDDEN, $json);
        }
        if (!$this->isCsrfTokenValid(self::CSRF_ACEITE, $request->request->getString('_token'))) {
            return $this->recusa($request, $usuario, $tenant, 'whatsapp.recusa.sessao_expirada', Response::HTTP_FORBIDDEN, $json);
        }

        try {
            $this->aceitarTermos->executar(self::input($request, $usuario, $tenant));
        } catch (SoOPrimarioConectaOWhatsappException $e) {
            return $this->recusa($request, $usuario, $tenant, $e->getMessage(), Response::HTTP_FORBIDDEN, $json);
        } catch (AceiteDoWhatsappRecusadoException $e) {
            return $this->recusa($request, $usuario, $tenant, $e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, $json);
        } catch (ConexaoDoWhatsappEmAndamentoException $e) {
            return $this->corridaPerdida($e, $json);
        }

        return $json ? new JsonResponse(['ok' => true]) : $this->redirectToRoute('whatsapp_index');
    }

    private static function input(Request $request, User $usuario, Tenant $tenant): AceitarTermosDoWhatsappInput
    {
        $termos = array_values(array_filter($request->request->all('termos'), 'is_string'));
        $agente = $request->headers->get('User-Agent');

        return new AceitarTermosDoWhatsappInput(
            $usuario,
            $tenant,
            $request->request->getString('numero'),
            $termos,
            (string) $request->getClientIp(),
            $agente === null ? null : mb_substr($agente, 0, 255),
        );
    }

    /**
     * O outro aceite ganhou e o EntityManager desta requisição fechou: a tela não é montada aqui. O formulário volta
     * para a tela, que já mostra a conexão do outro aceite; o fetch recebe 409 com o aviso.
     */
    private function corridaPerdida(ConexaoDoWhatsappEmAndamentoException $e, bool $json): Response
    {
        if ($json) {
            return new JsonResponse(['ok' => false, 'erro' => $this->tradutor->trans($e->getMessage())], Response::HTTP_CONFLICT);
        }

        return $this->redirectToRoute('whatsapp_index');
    }

    /** A recusa vai na nota ao lado do botão (`.waNota` do desenho), com o que a pessoa já tinha preenchido. */
    private function recusa(Request $request, User $usuario, Tenant $tenant, string $chave, int $status, bool $json): Response
    {
        $erro = $this->tradutor->trans($chave);
        if ($json) {
            return new JsonResponse(['ok' => false, 'erro' => $erro], $status);
        }

        return $this->tela($usuario, $tenant, $status, [
            'erro' => $erro,
            'numero' => $request->request->getString('numero'),
            'termosMarcados' => $request->request->all('termos'),
        ]);
    }

    /** @param array<string, mixed> $preenchido */
    private function tela(User $usuario, Tenant $tenant, int $status = Response::HTTP_OK, array $preenchido = []): Response
    {
        // "Ver como colaborador" (F41): a tela sai como o colaborador escolhido a veria, sem os itens do primário.
        $visto = $this->verComo->colaboradorVisto($usuario, $tenant);
        $tela = $this->obterTela->executar($visto ?? $usuario, $tenant);
        if (null !== $visto && !$tela->conectada()) {
            // Sem a central não há a faixa para sair: o número caiu e a visão acaba, a tela volta a ser do primário.
            $this->verComo->sair($tenant);
            $visto = null;
            $tela = $this->obterTela->executar($usuario, $tenant);
        }
        // A central (PR 2.2) só com o número conectado, e nunca para o Master que não é membro do escritório (B5).
        $central = $tela->conectada() && !$this->masterNaoLe->soMaster($usuario, $tenant)
            ? $this->dadosDaCentral->para($visto ?? $usuario, $tela->ehPrimario, $tenant, null !== $visto)
            : null;

        return $this->render('whatsapp/index.html.twig', [
            'tela' => $tela,
            'central' => $central,
            'termos' => AceitarTermosDoWhatsappUseCase::TERMOS,
            'erro' => $preenchido['erro'] ?? null,
            'numero' => $preenchido['numero'] ?? '',
            'termosMarcados' => $preenchido['termosMarcados'] ?? [],
        ], new Response(status: $status));
    }

    /** @return array{User, Tenant} */
    private function assertAcesso(): array
    {
        $usuario = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        if (!$usuario instanceof User || $tenant === null || !$this->permissionChecker->canAccessModule($usuario, $tenant, self::MODULO)) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->liberacao->liberadoParaOUsuarioAtual()) {
            throw $this->createAccessDeniedException($this->tradutor->trans('whatsapp.recusa.nao_liberado'));
        }
        // B5 na área inteira: o Master que não é membro do escritório não abre a tela nem a aba Conexão daqui; ele
        // acompanha o escritório pela aba WhatsApp do painel do Master.
        $this->masterNaoLe->exigirQueNaoSejaSoMaster($usuario, $tenant);

        return [$usuario, $tenant];
    }
}
