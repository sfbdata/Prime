<?php

declare(strict_types=1);

namespace App\Ponto\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\CapturaFacialInput;
use App\Ponto\DTO\CapturaFacialOutput;
use App\Ponto\Exception\CadastroFacialRecusadoException;
use App\Ponto\Facial\DesafioDaFacial;
use App\Ponto\Facial\MotorFacial;
use App\Ponto\Repository\CadastroFacialDoPontoRepository;
use App\Ponto\Service\AcessoAoCadastroFacial;
use App\Ponto\UseCase\CadastrarFacialPelaCameraUseCase;
use App\Ponto\UseCase\RegistrarFacialNaoConferidaUseCase;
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
 * - `POST /ponto/facial/desafio`: sorteia o lado do giro (esquerda ou direita), guarda na sessão por 90 s e devolve
 *   `{id, lado}`. Uso único.
 * - `POST /ponto/facial/cadastrar` `{desafio, quadros}`: consome o desafio, confere a prova de vida no motor e grava o
 *   template. De 6 a 12 quadros JPEG em base64, de até 60 KB cada. No máximo 5 por pessoa a cada 10 minutos.
 * - `POST /ponto/facial/nao-conferida`: o evento "Facial não conferida" do "Registrar sem facial" (P2), que só vale
 *   depois das falhas seguidas que o servidor conta.
 *
 * Todas com o token `ajax` no `X-CSRF-Token`. A pessoa e o escritório são SEMPRE os da sessão. Sem o módulo do ponto, 403
 * antes do CSRF (a falha de autorização tem prioridade e fica testável). Os quadros não vão a disco nem a log. A batida
 * normal sempre vale: motor fora do ar (503), limite de tentativas (429) e desafio vencido trazem `batidaNormal: true`
 * ou o texto para tentar de novo, e a tela oferece o registro pelo sistema.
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
    ) {
    }

    #[Route('/ponto/facial/desafio', name: 'ponto_facial_desafio', methods: ['POST'])]
    public function desafio(Request $request): JsonResponse
    {
        return $this->responder($request, function (User $eu, Tenant $escritorio) use ($request): JsonResponse {
            $this->acesso->exigir($eu, $escritorio);

            return $this->json($this->desafios->sortear($request->getSession(), (int) $escritorio->getId()));
        });
    }

    #[Route('/ponto/facial/cadastrar', name: 'ponto_facial_cadastrar', methods: ['POST'])]
    public function cadastrar(Request $request, CadastrarFacialPelaCameraUseCase $cadastrar): JsonResponse
    {
        return $this->responder($request, function (User $eu, Tenant $escritorio) use ($request, $cadastrar): JsonResponse {
            $corpo = $this->corpo($request);
            $quadros = $this->quadros($corpo['quadros'] ?? null);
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
                return $this->json($resultado->paraJson());
            }

            return $this->recusaDeCaptura(CapturaFacialOutput::grupoDoMotivo($resultado->motivo), (string) $resultado->motivo, $resultado->falhasSeguidas);
        });
    }

    #[Route('/ponto/facial/nao-conferida', name: 'ponto_facial_nao_conferida', methods: ['POST'])]
    public function naoConferida(Request $request, RegistrarFacialNaoConferidaUseCase $registrar): JsonResponse
    {
        return $this->responder($request, fn (User $eu, Tenant $escritorio): JsonResponse => $this->json($registrar->executar($eu, $escritorio)->paraJson()));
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

    /**
     * Os quadros em bytes: de 6 a 12, base64 válido, JPEG (começa em FF D8 FF) e de até 60 KB cada. Qualquer desvio
     * recusa o conjunto inteiro (null): o serviço facial confere de novo, mas o PHP não repassa lixo.
     *
     * @return list<string>|null
     */
    private function quadros(mixed $bruto): ?array
    {
        if (!\is_array($bruto) || !array_is_list($bruto) || \count($bruto) < MotorFacial::QUADROS_MINIMOS || \count($bruto) > MotorFacial::QUADROS_MAXIMOS) {
            return null;
        }
        $quadros = [];
        foreach ($bruto as $quadro) {
            // O base64 de 60 KB tem até 80 KB de texto; acima disso nem decodifica.
            if (!\is_string($quadro) || $quadro === '' || \strlen($quadro) > (int) ceil(MotorFacial::QUADRO_MAXIMO * 4 / 3) + 4) {
                return null;
            }
            $bytes = base64_decode($quadro, true);
            if ($bytes === false || $bytes === '' || \strlen($bytes) > MotorFacial::QUADRO_MAXIMO || !str_starts_with($bytes, "\xFF\xD8\xFF")) {
                return null;
            }
            $quadros[] = $bytes;
        }

        return $quadros;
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
