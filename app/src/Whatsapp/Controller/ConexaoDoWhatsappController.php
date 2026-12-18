<?php

declare(strict_types=1);

namespace App\Whatsapp\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\ConexaoDoWhatsappOutput;
use App\Whatsapp\DTO\ConfiguracaoDoWhatsappOutput;
use App\Whatsapp\DTO\DefinirAutomaticasDoWhatsappInput;
use App\Whatsapp\DTO\DefinirHorarioDoWhatsappInput;
use App\Whatsapp\DTO\DesconectarWhatsappInput;
use App\Whatsapp\DTO\EnviarFotoDoPerfilInput;
use App\Whatsapp\DTO\PedirNomeDoPerfilInput;
use App\Whatsapp\Service\GuardaDaConexaoDoWhatsapp;
use App\Whatsapp\Service\RecusaDaConexaoEmJson;
use App\Whatsapp\UseCase\ConcluirCadastroNaMetaUseCase;
use App\Whatsapp\UseCase\DefinirAutomaticasDoWhatsappUseCase;
use App\Whatsapp\UseCase\DefinirHorarioDoWhatsappUseCase;
use App\Whatsapp\UseCase\DesconectarWhatsappUseCase;
use App\Whatsapp\UseCase\EnviarFotoDoPerfilUseCase;
use App\Whatsapp\UseCase\LerPerfilDoWhatsappUseCase;
use App\Whatsapp\UseCase\ObterAbaDaConexaoUseCase;
use App\Whatsapp\UseCase\ObterCadastroNaMetaUseCase;
use App\Whatsapp\UseCase\PedirNomeDoPerfilUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Aba Conexão do WhatsApp (spec whatsapp-api-oficial-1812, PR 1.2; desenho 22, C01 a C12): Embedded Signup, desconectar,
 * horário, mensagens automáticas, nome e foto do perfil (a foto mora só na Meta, decisão A20). JSON. Só o usuário primário (qualquer primário, B3), conferido
 * aqui e de novo em cada caso de uso, depois das travas do WhatsApp (a chave `whatsapp` do Master pelo prefixo da rota,
 * a liberação do escritório e a permissão `modules.whatsapp.view`; {@see GuardaDaConexaoDoWhatsapp}).
 *
 * Os POST levam o token CSRF `whatsapp_conexao` no cabeçalho `X-CSRF-Token`. Sucesso: o estado novo e `mensagem`.
 * Recusa: `{erro}` (403 trava, primário ou CSRF; 409 situação; 422 pedido; 502 Meta; 503 servidor sem configuração).
 */
#[Route('/whatsapp/conexao')]
final class ConexaoDoWhatsappController extends AbstractController
{
    public const TOKEN = 'whatsapp_conexao';

    public function __construct(
        private readonly GuardaDaConexaoDoWhatsapp $guarda,
        private readonly RecusaDaConexaoEmJson $recusas,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    /**
     * O HTML da aba "Conexão e conformidade" (C01 a C12), pedido pelo `whatsapp/_aba_conexao.html.twig` com
     * `render()`. As mesmas travas e o primário das outras rotas; a recusa sai com o corpo vazio.
     */
    #[Route('/aba', name: 'whatsapp_conexao_aba', methods: ['GET'])]
    public function aba(ObterAbaDaConexaoUseCase $obter, RequestStack $pilha): Response
    {
        $resposta = $this->proteger(null, fn (User $u, Tenant $t): Response => $this->render('whatsapp/_aba_conexao_conteudo.html.twig', [
            'aba' => $obter->executar($u, $t),
        ]));
        if ($resposta->isSuccessful()) {
            return $resposta;
        }

        // Recusada, a aba sai vazia: o JSON `{erro}` não pode cair cru dentro da página. Dentro do render() da página
        // (sub-pedido) sai com 200, porque o FragmentHandler transforma qualquer status fora de 2xx em exceção e a
        // página inteira daria erro 500; pedida direto, mantém o status da recusa.
        return new Response('', null !== $pilha->getParentRequest() ? Response::HTTP_OK : $resposta->getStatusCode());
    }

    /** `{appId, configId, versao}` para o SDK da Meta abrir o Embedded Signup. Nunca o App Secret. */
    #[Route('/cadastro', name: 'whatsapp_conexao_cadastro', methods: ['GET'])]
    public function cadastro(ObterCadastroNaMetaUseCase $obter): Response
    {
        return $this->proteger(null, fn (User $u, Tenant $t): JsonResponse => $this->json($obter->executar($u, $t)->paraArray()));
    }

    /** Corpo `{code, waba_id, phone_number_id, pin}`, o que a janela da Meta devolveu e o PIN de 6 dígitos. */
    #[Route('/concluir', name: 'whatsapp_conexao_concluir', methods: ['POST'])]
    public function concluir(Request $request, ConcluirCadastroNaMetaUseCase $concluir): Response
    {
        return $this->proteger($request, function (User $u, Tenant $t) use ($request, $concluir): JsonResponse {
            $corpo = self::corpo($request);
            $saida = $concluir->executar($u, $t, self::texto($corpo, 'code'), self::texto($corpo, 'waba_id'), self::texto($corpo, 'phone_number_id'), self::texto($corpo, 'pin'));

            return $this->conexao($saida, 'whatsapp.conexao.ok.conectado');
        });
    }

    #[Route('/desconectar', name: 'whatsapp_conexao_desconectar', methods: ['POST'])]
    public function desconectar(Request $request, DesconectarWhatsappUseCase $desconectar): Response
    {
        return $this->proteger($request, fn (User $u, Tenant $t): JsonResponse => $this->conexao(
            $desconectar->executar(DesconectarWhatsappInput::peloPrimario($u, $t)),
            'whatsapp.conexao.ok.desconectado',
        ));
    }

    /** Corpo `{dias, inicio, fim}`: `seg_sex`, `seg_sab` ou `todos`; horas em "HH:MM". */
    #[Route('/horario', name: 'whatsapp_conexao_horario', methods: ['POST'])]
    public function horario(Request $request, DefinirHorarioDoWhatsappUseCase $definir): Response
    {
        return $this->proteger($request, fn (User $u, Tenant $t): JsonResponse => $this->configuracao(
            $definir->executar(DefinirHorarioDoWhatsappInput::doCorpo($u, $t, self::corpo($request))),
            'whatsapp.conexao.ok.horario',
        ));
    }

    /** Corpo `{boasVindasLigada, boasVindasTexto, ausenciaLigada, ausenciaTexto}`. */
    #[Route('/automaticas', name: 'whatsapp_conexao_automaticas', methods: ['POST'])]
    public function automaticas(Request $request, DefinirAutomaticasDoWhatsappUseCase $definir): Response
    {
        return $this->proteger($request, fn (User $u, Tenant $t): JsonResponse => $this->configuracao(
            $definir->executar(DefinirAutomaticasDoWhatsappInput::doCorpo($u, $t, self::corpo($request))),
            'whatsapp.conexao.ok.automaticas',
        ));
    }

    /** Corpo `{nome}`, de 3 a 120 caracteres: vira pedido à Meta, "em análise". */
    #[Route('/nome', name: 'whatsapp_conexao_nome', methods: ['POST'])]
    public function nome(Request $request, PedirNomeDoPerfilUseCase $pedir): Response
    {
        return $this->proteger($request, fn (User $u, Tenant $t): JsonResponse => $this->conexao(
            $pedir->executar(PedirNomeDoPerfilInput::doCorpo($u, $t, self::corpo($request))),
            'whatsapp.conexao.ok.nome',
        ));
    }

    /** Multipart com o campo `arquivo` (JPEG ou PNG, até 5 MB): sobe direto à Meta, nada fica no sistema (A20). */
    #[Route('/foto', name: 'whatsapp_conexao_foto', methods: ['POST'])]
    public function foto(Request $request, EnviarFotoDoPerfilUseCase $enviar): Response
    {
        return $this->proteger($request, function (User $u, Tenant $t) use ($request, $enviar): JsonResponse {
            $arquivo = $request->files->get('arquivo');
            $enviar->executar(new EnviarFotoDoPerfilInput($u, $t, $arquivo instanceof UploadedFile ? $arquivo : null));

            return $this->json(['ok' => true, 'mensagem' => $this->tradutor->trans('whatsapp.conexao.ok.foto')]);
        });
    }

    /** `{fotoUrl}` lido na Meta agora (A20); nulo sem foto ou com a Meta fora do ar. A URL expira: sem cache. */
    #[Route('/perfil', name: 'whatsapp_conexao_perfil', methods: ['GET'])]
    public function perfil(LerPerfilDoWhatsappUseCase $ler): Response
    {
        $resposta = $this->proteger(null, fn (User $u, Tenant $t): JsonResponse => $this->json(['fotoUrl' => $ler->executar($u, $t)->fotoUrl]));
        $resposta->headers->set('Cache-Control', 'no-store');

        return $resposta;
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
        } catch (\Throwable $erro) {
            return $this->recusas->resposta($erro) ?? throw $erro;
        }
    }

    private function conexao(ConexaoDoWhatsappOutput $saida, string $mensagem): JsonResponse
    {
        return $this->json(['conexao' => $saida->paraOEscritorio(), 'mensagem' => $this->tradutor->trans($mensagem)]);
    }

    private function configuracao(ConfiguracaoDoWhatsappOutput $saida, string $mensagem): JsonResponse
    {
        return $this->json(['configuracao' => $saida->paraArray(), 'mensagem' => $this->tradutor->trans($mensagem)]);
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

    /** @param array<mixed> $corpo */
    private static function texto(array $corpo, string $chave): string
    {
        return \is_string($corpo[$chave] ?? null) ? $corpo[$chave] : '';
    }
}
