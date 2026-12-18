<?php

declare(strict_types=1);

namespace App\Whatsapp\Controller;

use App\Entity\Auth\User;
use App\Whatsapp\DTO\ConexaoDoWhatsappOutput;
use App\Whatsapp\DTO\DesconectarWhatsappInput;
use App\Whatsapp\Service\RecusaDaConexaoEmJson;
use App\Whatsapp\UseCase\ConectarManualmenteUseCase;
use App\Whatsapp\UseCase\DesconectarWhatsappUseCase;
use App\Whatsapp\UseCase\VerConexaoParaOMasterUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Plano B do WhatsApp no Painel do Master (spec whatsapp-api-oficial-1812, §2.2): o Master vê a conexão de um
 * escritório, liga (e liga de novo) colando o token, o `waba_id` e o `phone_number_id`, e desconecta. Só
 * `ROLE_SUPER_ADMIN`; os casos de uso conferem o Master de novo.
 *
 * B5: a resposta traz só estado, origem, número, identificadores da Meta e datas ({@see ConexaoDoWhatsappOutput::paraOMaster()}),
 * nunca token, conversa, texto ou anexo. Os POST levam o token CSRF `master_whatsapp` (o mesmo da aba "WhatsApp" do
 * painel) no cabeçalho `X-CSRF-Token`.
 */
#[IsGranted('ROLE_SUPER_ADMIN')]
final class PlanoBDoMasterController extends AbstractController
{
    public const TOKEN = 'master_whatsapp';

    public function __construct(
        private readonly RecusaDaConexaoEmJson $recusas,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    /** `{conexao: {...}|null}`. */
    #[Route('/master/whatsapp/escritorios/{tenantId}/conexao', name: 'master_whatsapp_conexao_ver', requirements: ['tenantId' => '\d+'], methods: ['GET'])]
    public function ver(int $tenantId, VerConexaoParaOMasterUseCase $ver): Response
    {
        return $this->proteger(null, fn (User $master): JsonResponse => $this->json(['conexao' => $ver->executar($master, $tenantId)?->paraOMaster()]));
    }

    /** Corpo `{token, waba_id, phone_number_id}`. Liga ou liga de novo o mesmo número. */
    #[Route('/master/whatsapp/escritorios/{tenantId}/conexao-manual', name: 'master_whatsapp_conexao_manual', requirements: ['tenantId' => '\d+'], methods: ['POST'])]
    public function conectar(int $tenantId, Request $request, ConectarManualmenteUseCase $conectar): Response
    {
        return $this->proteger($request, function (User $master) use ($tenantId, $request, $conectar): JsonResponse {
            $corpo = self::corpo($request);
            $texto = static fn (string $chave): string => \is_string($corpo[$chave] ?? null) ? $corpo[$chave] : '';

            return $this->conexao($conectar->executar($master, $tenantId, $texto('token'), $texto('waba_id'), $texto('phone_number_id')), 'whatsapp.conexao.ok.conectado');
        });
    }

    #[Route('/master/whatsapp/escritorios/{tenantId}/conexao/desconectar', name: 'master_whatsapp_conexao_desconectar', requirements: ['tenantId' => '\d+'], methods: ['POST'])]
    public function desconectar(int $tenantId, Request $request, DesconectarWhatsappUseCase $desconectar): Response
    {
        return $this->proteger($request, fn (User $master): JsonResponse => $this->conexao(
            $desconectar->executar(DesconectarWhatsappInput::peloMaster($master, $tenantId)),
            'whatsapp.conexao.ok.desconectado',
        ));
    }

    /** @param \Closure(User): JsonResponse $acao */
    private function proteger(?Request $request, \Closure $acao): Response
    {
        $master = $this->getUser();
        if (!$master instanceof User) {
            throw $this->createAccessDeniedException();
        }
        if (null !== $request && !$this->isCsrfTokenValid(self::TOKEN, (string) $request->headers->get('X-CSRF-Token', ''))) {
            return $this->recusas->recusa(RecusaDaConexaoEmJson::TOKEN_INVALIDO, Response::HTTP_FORBIDDEN);
        }
        try {
            return $acao($master);
        } catch (\Throwable $erro) {
            return $this->recusas->resposta($erro) ?? throw $erro;
        }
    }

    private function conexao(ConexaoDoWhatsappOutput $saida, string $mensagem): JsonResponse
    {
        return $this->json(['conexao' => $saida->paraOMaster(), 'mensagem' => $this->tradutor->trans($mensagem)]);
    }

    /** @return array<mixed> */
    private static function corpo(Request $request): array
    {
        try {
            $dados = json_decode($request->getContent(), true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($dados) ? $dados : [];
    }
}
