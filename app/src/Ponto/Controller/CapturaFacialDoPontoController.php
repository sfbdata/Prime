<?php

declare(strict_types=1);

namespace App\Ponto\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\CapturaFacialInput;
use App\Ponto\DTO\CapturaFacialOutput;
use App\Ponto\Exception\CadastroFacialRecusadoException;
use App\Ponto\Facial\AjustesDaFacial;
use App\Ponto\Facial\CadastroFacialRecemFeito;
use App\Ponto\Facial\DesafioDaFacial;
use App\Ponto\Facial\MotorFacial;
use App\Ponto\Facial\PoseDoRosto;
use App\Ponto\Facial\QuadrosDaCaptura;
use App\Ponto\Facial\ResultadoFacial;
use App\Ponto\Repository\CadastroFacialDoPontoRepository;
use App\Ponto\Service\AcessoAoCadastroFacial;
use App\Ponto\UseCase\CadastrarFacialPelaCameraUseCase;
use App\Ponto\UseCase\ConferirRegistroSemFacialUseCase;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use App\Shared\Trait\ValidaCsrfAjaxTrait;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A captura da câmera do cadastro facial (M19.1, spec facial-sem-fornecedor-m19-1, seções 2, 5 e 6):
 *
 * - `POST /ponto/facial/desafio`: sorteia o lado do giro (esquerda ou direita), guarda na sessão por 120 s e devolve
 *   `{id, lado, quadros}` (`quadros`: quantos a câmera captura, ajustado pelo Master). Uso único.
 * - `POST /ponto/facial/pose` `{desafio, quadro}`: a pose do rosto num quadro, para a tela guiar a pessoa ao vivo. Confere
 *   o desafio sem o gastar. Responde `{pose, rosto}` (`rosto`: onde ele está, só com exatamente um no quadro) ou
 *   `{motivo}`: `desafio` ou `quadros_invalidos` (422), `limite` (429) ou `indisponivel` (503, e a tela volta à captura por
 *   tempo). O nginx deixa no máximo 2 ao mesmo tempo, no sistema inteiro. A sessão fica aberta até o fim (2 s no máximo):
 *   soltá-la antes faria a resposta regravar o login, e um "Sair" em outra aba poderia ser desfeito.
 * - `POST /ponto/facial/cadastrar` `{desafio, quadros}`: consome o desafio, confere a prova de vida no motor e grava o
 *   template. De 6 a 12 quadros JPEG em base64, de até 60 KB cada. No máximo 5 por pessoa a cada 10 minutos. Gravou:
 *   deixa na sessão a marca do cadastro recém-feito ({@see CadastroFacialRecemFeito}), que leva a batida seguinte pela
 *   facial obrigatória como "Registro no sistema" (PR 4, decisão (c)).
 * - `POST /ponto/facial/nao-conferida`: só confere se o "Registrar sem facial" (P2) vale agora (as falhas seguidas que o
 *   servidor conta). Nada grava: o evento "Facial não conferida" entra no COMMIT da batida, ligado a ela (PR 4).
 *
 * Todas com o token `ajax` no `X-CSRF-Token`. A pessoa e o escritório são SEMPRE os da sessão. Sem o módulo do ponto, 403
 * antes do CSRF (a falha de autorização tem prioridade e fica testável). O BlueJus não guarda os quadros
 * ({@see QuadrosDaCaptura}). A batida normal sempre vale: motor fora do ar (503), limite de tentativas (429) e desafio
 * vencido trazem `batidaNormal: true` ou o texto para tentar de novo, e a tela oferece o registro pelo sistema.
 */
final class CapturaFacialDoPontoController extends AbstractController
{
    use ValidaCsrfAjaxTrait;

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly PermissionChecker $permissoes,
        private readonly AcessoAoCadastroFacial $acesso,
        private readonly CadastroFacialDoPontoRepository $cadastros,
        private readonly DesafioDaFacial $desafios,
        private readonly RateLimiterFactoryInterface $pontoFacialTentativasLimiter,
        private readonly TranslatorInterface $tradutor,
        private readonly CadastroFacialRecemFeito $cadastroRecemFeito,
    ) {
    }

    #[Route('/ponto/facial/desafio', name: 'ponto_facial_desafio', methods: ['POST'])]
    public function desafio(Request $request, AjustesDaFacial $ajustes): JsonResponse
    {
        return $this->responder($request, function (User $eu, Tenant $escritorio) use ($request, $ajustes): JsonResponse {
            $this->acesso->exigir($eu, $escritorio);

            return $this->json($this->desafios->sortear($request->getSession(), (int) $escritorio->getId()) + ['quadros' => $ajustes->quadros()]);
        });
    }

    #[Route('/ponto/facial/pose', name: 'ponto_facial_pose', methods: ['POST'])]
    public function pose(Request $request, MotorFacial $motor, RateLimiterFactoryInterface $pontoFacialPoseLimiter): JsonResponse
    {
        return $this->responder($request, function (User $eu, Tenant $escritorio) use ($request, $motor, $pontoFacialPoseLimiter): JsonResponse {
            $corpo = $this->corpo($request);
            $quadro = QuadrosDaCaptura::umQuadro($corpo['quadro'] ?? null);
            if ($quadro === null) {
                return $this->json(['motivo' => ResultadoFacial::MOTIVO_QUADROS_INVALIDOS], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (!$pontoFacialPoseLimiter->create(\sprintf('ponto_facial_%d_%d', $escritorio->getId(), $eu->getId()))->consume()->isAccepted()) {
                return $this->json(['motivo' => 'limite'], Response::HTTP_TOO_MANY_REQUESTS);
            }
            $lado = $this->desafios->conferir($request->getSession(), \is_string($corpo['desafio'] ?? null) ? $corpo['desafio'] : '', (int) $escritorio->getId());
            if ($lado === null) {
                return $this->json(['motivo' => 'desafio'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            return $this->respostaDaPose($motor->pose($lado, $quadro));
        });
    }

    #[Route('/ponto/facial/cadastrar', name: 'ponto_facial_cadastrar', methods: ['POST'])]
    public function cadastrar(Request $request, CadastrarFacialPelaCameraUseCase $cadastrar): JsonResponse
    {
        return $this->responder($request, function (User $eu, Tenant $escritorio) use ($request, $cadastrar): JsonResponse {
            $corpo = $this->corpo($request);
            $quadros = QuadrosDaCaptura::doPedido($corpo['quadros'] ?? null);
            $idDoDesafio = \is_string($corpo['desafio'] ?? null) ? $corpo['desafio'] : '';
            if ($quadros === null) {
                // As falhas seguidas que valem são as da pessoa neste escritório (a tela decide o "Registrar sem facial" por elas).
                $falhasSeguidas = $this->cadastros->daPessoa($escritorio, $eu)?->getFalhasSeguidas() ?? 0;

                return $this->recusaDeCaptura(CapturaFacialOutput::grupoDoMotivo('quadros_invalidos'), 'quadros_invalidos', $falhasSeguidas);
            }

            $limite = $this->pontoFacialTentativasLimiter->create(\sprintf('ponto_facial_%d_%d', $escritorio->getId(), $eu->getId()))->consume();
            if (!$limite->isAccepted()) {
                return $this->json(['erro' => $this->tradutor->trans('ponto_servidor.facial.erro.limite'), 'batidaNormal' => true], Response::HTTP_TOO_MANY_REQUESTS);
            }

            $lado = $this->desafios->consumir($request->getSession(), $idDoDesafio, (int) $escritorio->getId());
            if ($lado === null) {
                return $this->json(['erro' => $this->tradutor->trans('ponto_servidor.facial.erro.desafio_vencido'), 'motivo' => 'desafio'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $resultado = $cadastrar->executar(new CapturaFacialInput($eu, $escritorio, $lado, $quadros));
            if ($resultado->ok) {
                $this->cadastroRecemFeito->marcar($request->getSession(), (int) $escritorio->getId(), (int) $eu->getId());

                return $this->json($resultado->paraJson());
            }

            return $this->recusaDeCaptura(CapturaFacialOutput::grupoDoMotivo($resultado->motivo), (string) $resultado->motivo, $resultado->falhasSeguidas);
        });
    }

    #[Route('/ponto/facial/nao-conferida', name: 'ponto_facial_nao_conferida', methods: ['POST'])]
    public function naoConferida(Request $request, ConferirRegistroSemFacialUseCase $conferir): JsonResponse
    {
        return $this->responder($request, fn (User $eu, Tenant $escritorio): JsonResponse => $this->json($conferir->executar($eu, $escritorio)->paraJson()));
    }

    /** @param \Closure(User, Tenant): JsonResponse $acao */
    private function responder(Request $request, \Closure $acao): JsonResponse
    {
        $eu = $this->getUser();
        $escritorio = $this->tenantContext->getCurrentTenant();
        if (!$eu instanceof User || $escritorio === null || !$this->permissoes->canAccessModule($eu, $escritorio, 'ponto')) {
            return $this->json(['erro' => $this->tradutor->trans(CadastroFacialRecusadoException::semModulo()->chave())], Response::HTTP_FORBIDDEN);
        }

        $this->validarCsrfAjax($request);

        try {
            return $acao($eu, $escritorio);
        } catch (CadastroFacialRecusadoException $e) {
            $status = match ($e->motivo) {
                CadastroFacialRecusadoException::SEM_MODULO => Response::HTTP_FORBIDDEN,
                CadastroFacialRecusadoException::INDISPONIVEL => Response::HTTP_SERVICE_UNAVAILABLE,
                default => Response::HTTP_UNPROCESSABLE_ENTITY,
            };

            // O motivo vai junto: com `desligada` ou `ja_cadastrado` a tela tira a facial e volta à batida de sempre.
            return $this->json(['erro' => $this->tradutor->trans($e->chave(), $e->parametros()), 'motivo' => $e->motivo, 'batidaNormal' => $e->motivo === CadastroFacialRecusadoException::INDISPONIVEL], $status);
        }
    }

    private function respostaDaPose(PoseDoRosto $pose): JsonResponse
    {
        return match ($pose->situacao) {
            ResultadoFacial::MOTIVO_INDISPONIVEL => $this->json(['motivo' => $pose->situacao], Response::HTTP_SERVICE_UNAVAILABLE),
            ResultadoFacial::MOTIVO_QUADROS_INVALIDOS => $this->json(['motivo' => $pose->situacao], Response::HTTP_UNPROCESSABLE_ENTITY),
            default => $this->json($pose->paraJson()),
        };
    }

    /** A recusa da prova de vida ou do rosto: o título e o detalhe do grupo, o motivo e as falhas seguidas. */
    private function recusaDeCaptura(string $grupo, string $motivo, int $falhasSeguidas): JsonResponse
    {
        return $this->json([
            'ok' => false,
            'erro' => $this->tradutor->trans('ponto_servidor.facial.erro.' . $grupo . '.titulo'),
            'detalhe' => $this->tradutor->trans('ponto_servidor.facial.erro.' . $grupo . '.detalhe'),
            'motivo' => $motivo,
            'falhasSeguidas' => $falhasSeguidas,
            'semFacial' => AcessoAoCadastroFacial::podeRegistrarSemFacial($falhasSeguidas),
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /** @return array<mixed> */
    private function corpo(Request $request): array
    {
        try {
            $dados = json_decode($request->getContent(), true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($dados) ? $dados : [];
    }
}
