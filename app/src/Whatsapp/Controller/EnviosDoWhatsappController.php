<?php

declare(strict_types=1);

namespace App\Whatsapp\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\AndamentoDaCampanhaOutput;
use App\Whatsapp\DTO\PedidoDaAbaDeEnvios;
use App\Whatsapp\DTO\PlanilhaExportada;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Exception\SoOPrimarioConectaOWhatsappException;
use App\Whatsapp\Exception\WhatsappDesconectado;
use App\Whatsapp\Importacao\PlanilhaDeContatos;
use App\Whatsapp\Service\GuardaDaConexaoDoWhatsapp;
use App\Whatsapp\Service\RecusaDaConexaoEmJson;
use App\Whatsapp\UseCase\ConsultarCampanhaDoWhatsappUseCase;
use App\Whatsapp\UseCase\ControlarCampanhaDoWhatsappUseCase;
use App\Whatsapp\UseCase\CriarCampanhaDoWhatsappUseCase;
use App\Whatsapp\UseCase\EnviarTesteDoModeloDoWhatsappUseCase;
use App\Whatsapp\UseCase\ExportarContatosDoWhatsappUseCase;
use App\Whatsapp\UseCase\ImportarContatosDoWhatsappUseCase;
use App\Whatsapp\UseCase\ObterAbaDeEnviosUseCase;
use App\Whatsapp\UseCase\PreverEnvioDoWhatsappUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Aba Envios do WhatsApp (PR 3.1; desenho 22, F105 a F115, F113 e as planilhas F35 a F37): o HTML da aba, a prévia,
 * criar (ou agendar) o envio em fila, acompanhar, pausar, retomar e cancelar, o envio de teste, importar a planilha e
 * baixar as planilhas. As regras são dos casos de uso do PR 3.1; aqui só a borda HTTP.
 *
 * Mesmas travas da aba Conexão ({@see GuardaDaConexaoDoWhatsapp}: chave do Master, liberação, `modules.whatsapp.view`
 * e o primário), conferidas de novo em cada caso de uso. Os POST levam o token `whatsapp_envios` no cabeçalho
 * `X-CSRF-Token`. Recusa: `{erro}` em texto simples (403 trava, primário ou CSRF; 409 sem conexão; 422 pedido).
 */
#[Route('/whatsapp/envios')]
final class EnviosDoWhatsappController extends AbstractController
{
    public const TOKEN = 'whatsapp_envios';
    public const SEM_TELEFONE_DO_ESCRITORIO = 'Cadastre o telefone do escritório em Meu Escritório para enviar o teste.';
    public const SEM_PLANILHA = 'Escolha a planilha em CSV.';

    public function __construct(
        private readonly GuardaDaConexaoDoWhatsapp $guarda,
        private readonly RecusaDaConexaoEmJson $recusas,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    /** O HTML da aba, pedido por `whatsapp/_aba_envios.html.twig` com `render()`. Recusada, sai vazia (como a Conexão). */
    #[Route('/aba', name: 'whatsapp_envios_aba', methods: ['GET'])]
    public function aba(ObterAbaDeEnviosUseCase $obter, RequestStack $pilha): Response
    {
        $resposta = $this->proteger(null, fn (User $u, Tenant $t): Response => $this->render('whatsapp/_aba_envios_conteudo.html.twig', [
            'aba' => $obter->executar($u, $t),
        ]));
        if ($resposta->isSuccessful()) {
            return $resposta;
        }

        // Dentro do render() da página, o FragmentHandler transforma status fora de 2xx em exceção: sai vazia com 200.
        return new Response('', null !== $pilha->getParentRequest() ? Response::HTTP_OK : $resposta->getStatusCode());
    }

    /** `?modelo=ID`: os KPIs, o "Fora da lista" e a prévia do modelo com o primeiro contato elegível. */
    #[Route('/previa', name: 'whatsapp_envios_previa', methods: ['GET'])]
    public function previa(Request $request, PreverEnvioDoWhatsappUseCase $prever): Response
    {
        return $this->proteger(null, fn (User $u, Tenant $t): JsonResponse => $this->json($prever->executar(
            $u,
            $t,
            $request->query->getInt('modelo') ?: null,
        )));
    }

    /** Corpo `{modelo, valores, agendadaPara}`; sem `agendadaPara`, entra na fila agora. Devolve o andamento. */
    #[Route('/campanhas', name: 'whatsapp_envios_criar', methods: ['POST'])]
    public function criar(Request $request, CriarCampanhaDoWhatsappUseCase $criar, ConsultarCampanhaDoWhatsappUseCase $consultar): Response
    {
        return $this->proteger($request, function (User $u, Tenant $t) use ($request, $criar, $consultar): JsonResponse {
            $corpo = self::corpo($request);
            $campanha = $criar->executar($u, $t, PedidoDaAbaDeEnvios::campanha($corpo, \array_key_exists('agendadaPara', $corpo)));

            return $this->andamento($consultar->executar($u, $t, (int) $campanha->getId()));
        });
    }

    #[Route('/campanhas/{id}', name: 'whatsapp_envios_campanha', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function campanha(int $id, ConsultarCampanhaDoWhatsappUseCase $consultar): Response
    {
        return $this->proteger(null, fn (User $u, Tenant $t): JsonResponse => $this->andamento($consultar->executar($u, $t, $id)));
    }

    /** Pausar, retomar ou cancelar o envio (F115). Devolve o andamento depois da mudança. */
    #[Route('/campanhas/{id}/{acao}', name: 'whatsapp_envios_controlar', requirements: ['id' => '\d+', 'acao' => 'pausar|retomar|cancelar'], methods: ['POST'])]
    public function controlar(int $id, string $acao, Request $request, ControlarCampanhaDoWhatsappUseCase $controlar, ConsultarCampanhaDoWhatsappUseCase $consultar): Response
    {
        return $this->proteger($request, function (User $u, Tenant $t) use ($id, $acao, $controlar, $consultar): JsonResponse {
            match ($acao) {
                'pausar' => $controlar->pausar($u, $t, $id),
                'retomar' => $controlar->retomar($u, $t, $id),
                default => $controlar->cancelar($u, $t, $id),
            };

            return $this->andamento($consultar->executar($u, $t, $id));
        });
    }

    /** "Enviar teste" (F111): o modelo vai ao número do escritório (o telefone do cadastro em Meu Escritório). */
    #[Route('/teste', name: 'whatsapp_envios_teste', methods: ['POST'])]
    public function teste(Request $request, EnviarTesteDoModeloDoWhatsappUseCase $enviar): Response
    {
        return $this->proteger($request, function (User $u, Tenant $t) use ($request, $enviar): JsonResponse {
            // A tela escolhe o destino (o telefone de Meu Escritório) e, sem ele, diz onde cadastrar. O caso de uso
            // recebe qualquer telefone e já recusa o vazio ou torto ("Confira o telefone do teste").
            $telefone = trim((string) $t->getTelefone());
            if ('' === $telefone) {
                throw new PedidoRecusadoNoWhatsapp(self::SEM_TELEFONE_DO_ESCRITORIO);
            }
            $corpo = self::corpo($request);
            $enviar->executar($u, $t, PedidoDaAbaDeEnvios::modelo($corpo), PedidoDaAbaDeEnvios::valores($corpo), $telefone);

            return $this->json(['ok' => true]);
        });
    }

    /** Multipart: `planilha` (CSV até 2 MB) e `declaracao` = 1 (F113). Devolve as contagens da importação. */
    #[Route('/importar', name: 'whatsapp_envios_importar', methods: ['POST'])]
    public function importar(Request $request, ImportarContatosDoWhatsappUseCase $importar): Response
    {
        return $this->proteger($request, function (User $u, Tenant $t) use ($request, $importar): JsonResponse {
            $arquivo = $request->files->get('planilha');
            if (!$arquivo instanceof UploadedFile || !$arquivo->isValid()) {
                throw new PedidoRecusadoNoWhatsapp(self::SEM_PLANILHA);
            }
            // A regra dos 2 MB mora em PlanilhaDeContatos (o caso de uso recusa com o mesmo texto); aqui ela só evita ler
            // para a memória um envio maior (o PHP aceita até o upload_max_filesize).
            if ($arquivo->getSize() > PlanilhaDeContatos::BYTES) {
                throw new PedidoRecusadoNoWhatsapp(PlanilhaDeContatos::GRANDE);
            }

            return $this->json(['resultado' => $importar->confirmar($u, $t, $arquivo->getContent(), '1' === $request->request->get('declaracao'))]);
        });
    }

    /** As planilhas CSV: todos os contatos (F35), elegíveis (F36), excluídos (F37) e o modelo de importação (F113). */
    #[Route('/exportar/{tipo}', name: 'whatsapp_envios_exportar', requirements: ['tipo' => 'contatos|elegiveis|excluidos|modelo'], methods: ['GET'])]
    public function exportar(string $tipo, ExportarContatosDoWhatsappUseCase $exportar): Response
    {
        return $this->proteger(null, fn (User $u, Tenant $t): Response => self::planilha(match ($tipo) {
            'contatos' => $exportar->contatos($u, $t),
            'elegiveis' => $exportar->elegiveis($u, $t),
            'excluidos' => $exportar->excluidos($u, $t),
            default => $exportar->modelo(),
        }));
    }

    /**
     * Porta comum: as travas e o primário, o CSRF dos POST (`$request` não nulo) e as recusas como JSON.
     *
     * @param \Closure(User, Tenant): Response $acao
     */
    private function proteger(?Request $request, \Closure $acao): Response
    {
        try {
            [$usuario, $tenant] = $this->guarda->exigir();
            if (null !== $request && !$this->isCsrfTokenValid(self::TOKEN, (string) $request->headers->get('X-CSRF-Token', ''))) {
                return $this->recusas->recusa(RecusaDaConexaoEmJson::TOKEN_INVALIDO, Response::HTTP_FORBIDDEN);
            }

            return $acao($usuario, $tenant);
        } catch (PedidoRecusadoNoWhatsapp $e) {
            return new JsonResponse(['erro' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (WhatsappDesconectado $e) {
            return new JsonResponse(['erro' => $e->getMessage()], Response::HTTP_CONFLICT);
        } catch (SoOPrimarioConectaOWhatsappException $e) {
            return new JsonResponse(['erro' => $this->tradutor->trans($e->getMessage())], Response::HTTP_FORBIDDEN);
        } catch (\Throwable $erro) {
            return $this->recusas->resposta($erro) ?? throw $erro;
        }
    }

    /** @param array{campanha: \App\Whatsapp\Entity\CampanhaDoWhatsapp, feitos: int, total: int, numeros: array<string, mixed>} $consulta */
    private function andamento(array $consulta): JsonResponse
    {
        return $this->json(['andamento' => AndamentoDaCampanhaOutput::daConsulta($consulta)->paraArray()]);
    }

    private static function planilha(PlanilhaExportada $planilha): Response
    {
        return new Response($planilha->conteudo, Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $planilha->nomeDoArquivo),
            'Cache-Control' => 'no-store',
        ]);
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
