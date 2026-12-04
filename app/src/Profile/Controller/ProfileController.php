<?php
declare(strict_types=1);
namespace App\Profile\Controller;

use App\Auth\DTO\AlterarSenhaInput;
use App\Auth\Form\AlterarSenhaType;
use App\Auth\UseCase\AlterarSenhaUseCase;
use App\Auth\UseCase\SairDeTodosOsAparelhosUseCase;
use App\Auth\UseCase\VerificarOabUseCase;
use App\Conector\UseCase\ListarConexoesDaPessoaUseCase;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Pasta\Service\CodigoPessoal;
use App\Profile\Armazenamento\ChavesDePerfil;
use App\Profile\DTO\AtualizarFotoInput;
use App\Profile\DTO\AtualizarStatusInput;
use App\Profile\DTO\CompletudeDoCadastro;
use App\Profile\DTO\DadosPessoaisInput;
use App\Profile\DTO\PerfilOutput;
use App\Profile\Form\DadosPessoaisType;
use App\Profile\Repository\UserProfileRepository;
use App\Profile\Repository\VinculoNoEscritorioRepository;
use App\Profile\Service\SugestaoDeAtuacao;
use App\Profile\UseCase\AtualizarDadosPessoaisUseCase;
use App\Profile\UseCase\AtualizarFotoPerfilUseCase;
use App\Profile\UseCase\AtualizarStatusUseCase;
use App\Profile\UseCase\ObterInscricoesOabUseCase;
use App\Profile\UseCase\ObterOuCriarPerfilUseCase;
use App\Profile\UseCase\ObterPreferenciasDoPerfilUseCase;
use App\Security\SessaoEncerradaEmTodosOsAparelhosListener;
use App\Service\Tenant\TenantContext;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\Exception\ChaveDeArquivoInvalida;
use App\Shared\Http\EntregaDeArquivo;
use App\Tenant\Service\RegraDosPrimarios;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/perfil', name: 'app_profile')]
final class ProfileController extends AbstractController
{
    public function __construct(
        private readonly ObterOuCriarPerfilUseCase $obterOuCriarPerfil,
        private readonly AtualizarStatusUseCase $atualizarStatus,
        private readonly AtualizarDadosPessoaisUseCase $atualizarDadosPessoais,
        private readonly AtualizarFotoPerfilUseCase $atualizarFoto,
        private readonly ArmazenamentoDeArquivos $armazenamento,
        private readonly EntregaDeArquivo $entrega,
        private readonly TenantContext $tenantContext,
        private readonly UserProfileRepository $profileRepository,
        private readonly ObterInscricoesOabUseCase $obterInscricoesOab,
        private readonly VerificarOabUseCase $verificarOab,
        private readonly RateLimiterFactory $oabVerificarLimiter,
        private readonly AlterarSenhaUseCase $alterarSenha,
        private readonly VinculoNoEscritorioRepository $vinculos,
        private readonly ObterPreferenciasDoPerfilUseCase $obterPreferencias,
        private readonly CodigoPessoal $codigoPessoal,
        private readonly RegraDosPrimarios $regraDosPrimarios,
        private readonly SairDeTodosOsAparelhosUseCase $sairDeTodos,
        private readonly ListarConexoesDaPessoaUseCase $listarConexoesDeIa,
    ) {
    }

    #[Route('', name: '', methods: ['GET'])]
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $userTenant = $this->tenantContext->getCurrentUserTenant();
        $perfil = $this->obterOuCriarPerfil->executar($user);
        $vinculo = $userTenant === null ? null : $this->vinculos->doUsuarioNoEscritorio($userTenant->getTenant(), $user);
        $output = PerfilOutput::fromEntity($perfil, $user, $userTenant, $vinculo);

        $inputDados = DadosPessoaisInput::dePerfil($output);
        // Atuação vazia: o modal mostra a sugestão do sistema, mas o campo continua vazio até a pessoa escolher "Usar".
        $atuacaoSugerida = $inputDados->atuacao === null ? SugestaoDeAtuacao::para($user, $vinculo?->getTipo()) : null;
        $formDados = $this->createForm(DadosPessoaisType::class, $inputDados, ['campos_do_perfil' => true]);

        $formSenha = $this->createForm(AlterarSenhaType::class, new AlterarSenhaInput(), [
            'action' => $this->generateUrl('app_profile_senha'),
        ]);

        return $this->render('profile/index.html.twig', [
            'perfil'      => $output,
            'completude'  => CompletudeDoCadastro::de($output, $this->podeAlterarVinculo($user, $userTenant)),
            'preferencias' => $this->obterPreferencias->paraATela($userTenant?->getTenant(), $user),
            'podeAlterarVinculo' => $this->podeAlterarVinculo($user, $userTenant),
            'form_dados' => $formDados->createView(),
            'atuacaoSugerida' => $atuacaoSugerida,
            'inscricoesOab' => $this->obterInscricoesOab->executar($user),
            // Recusa do modal da OAB: volta aberto, com o erro e o que foi digitado (InscricoesOabDoPerfilController).
            'erroOab'       => $request->getSession()->remove(InscricoesOabDoPerfilController::ERRO_NA_SESSAO),
            'form_senha' => $formSenha->createView(),
            // Cartão "Conexões de I.A." (conector de I.A., PR 8): as da pessoa em todos os escritórios dela.
            'conexoesDeIa' => $this->listarConexoesDeIa->executar($user),
            // Cartão "Meu código BlueJus" (pedido do Farlei, 19/11/2026): o mesmo código pessoal com que a pessoa recebe
            // pastas de outras contas. Nasce na primeira vez que ela o vê, aqui ou na janela Recebidas.
            'meuCodigo' => $this->codigoPessoal->garantir($user),
        ]);
    }

    #[Route('/senha', name: '_senha', methods: ['POST'])]
    public function alterarSenha(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $input = new AlterarSenhaInput();
        $form  = $this->createForm(AlterarSenhaType::class, $input);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('error', 'Verifique os dados informados. A nova senha precisa ter ao menos 8 caracteres e as duas devem conferir.');

            return $this->redirectToRoute('app_profile');
        }

        try {
            $this->alterarSenha->executar($user, $input->senhaAtual, $input->senha);
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('app_profile');
        }

        // ESTA sessão continua valendo, e é isso mesmo que se quer: quem acabou de trocar a
        // própria senha conscientemente não precisa entrar de novo. O token é regravado na
        // sessão ao fim desta requisição, já com o hash novo.
        //
        // Quem cai são as OUTRAS sessões (e os cookies "lembrar-me"), na requisição seguinte
        // delas, quando o ContextListener comparar o hash guardado com o do banco.
        //
        // Medido em smoke (2026-08-05): mandar para o login aqui era pior que inútil — o
        // usuário era jogado de volta para dentro, sem entender por que passou pelo login.
        $this->addFlash('success', 'Senha alterada com sucesso. As outras sessões conectadas foram encerradas.');

        return $this->redirectToRoute('app_profile');
    }

    /** "Sair de todos os aparelhos": encerra as outras sessões e todo "Manter conectado"; esta sessão continua. */
    #[Route('/sair-de-todos-os-aparelhos', name: '_sair_todos', methods: ['POST'])]
    public function sairDeTodosOsAparelhos(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('perfil_sair_todos', (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'A página ficou aberta por muito tempo. Tente de novo.');

            return $this->redirectToRoute('app_profile');
        }
        /** @var User $user */
        $user = $this->getUser();
        $corte = $this->sairDeTodos->executar($user);
        // Esta sessão fica marcada como entrada logo depois do corte: o listener derruba quem entrou até o segundo dele.
        $request->getSession()->set(SessaoEncerradaEmTodosOsAparelhosListener::ENTROU_EM, $corte->getTimestamp() + 1);
        $this->addFlash('success', 'Pronto. Você saiu de todos os outros aparelhos. Este continua conectado até você sair.');

        return $this->redirectToRoute('app_profile');
    }

    #[Route('/dados', name: '_dados', methods: ['POST'])]
    public function salvarDados(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $perfil = $this->obterOuCriarPerfil->executar($user);

        $userTenant = $this->tenantContext->getCurrentUserTenant();

        $input = new DadosPessoaisInput();
        // Documento antigo e não mexido não trava a edição dos outros campos (só o que mudou é conferido).
        $input->cpfInicial = $perfil->getCpf();
        $input->cnpjInicial = $userTenant === null ? null : $this->vinculos->doUsuarioNoEscritorio($userTenant->getTenant(), $user)?->getCnpj();
        $form = $this->createForm(DadosPessoaisType::class, $input, ['campos_do_perfil' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->atualizarDadosPessoais->executar($perfil, $input, $userTenant, $this->podeAlterarVinculo($user, $userTenant));
            $this->addFlash('success', 'Informações atualizadas.');
        } else {
            $erros = array_map(static fn ($e): string => $e->getMessage(), iterator_to_array($form->getErrors(true)));
            $this->addFlash('error', $erros === [] ? 'Verifique os dados informados.' : implode(' ', array_unique($erros)));
        }

        return $this->redirectToRoute('app_profile');
    }

    #[Route('/oab/verificar', name: '_oab_verificar', methods: ['POST'])]
    public function verificarOab(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('profile_oab_verificar', $request->request->get('_token'))) {
            $this->addFlash('error', 'Token inválido.');

            return $this->redirectToRoute('app_profile');
        }

        /** @var User $user */
        $user = $this->getUser();

        if ($user->getOabNumero() === null || $user->getOabNumero() === '') {
            $this->addFlash('error', 'Informe sua OAB antes de verificar.');

            return $this->redirectToRoute('app_profile');
        }

        if (!$this->oabVerificarLimiter->create((string) $user->getId())->consume()->isAccepted()) {
            throw new TooManyRequestsHttpException();
        }

        $this->verificarOab->executar($user);

        // Backend dormente: o resultado é sempre NaoVerificada. Mensagem honesta ao usuário.
        $this->addFlash('info', 'Verificação automática indisponível no momento. Sua OAB será revisada por um administrador.');

        return $this->redirectToRoute('app_profile');
    }

    #[Route('/status', name: '_status', methods: ['POST'])]
    public function salvarStatus(Request $request): JsonResponse
    {
        if (!$this->isCsrfTokenValid('profile_status', $request->request->get('_token'))) {
            return new JsonResponse(['erro' => 'Token inválido.'], Response::HTTP_FORBIDDEN);
        }

        /** @var User $user */
        $user = $this->getUser();
        $perfil = $this->obterOuCriarPerfil->executar($user);
        $this->atualizarStatus->executar($perfil, new AtualizarStatusInput($request->request->get('status')));

        return new JsonResponse(['ok' => true, 'status' => $perfil->getStatus()]);
    }

    #[Route('/foto', name: '_foto', methods: ['POST'])]
    public function salvarFoto(Request $request): JsonResponse
    {
        if (!$this->isCsrfTokenValid('profile_foto', $request->request->get('_token'))) {
            return new JsonResponse(['erro' => 'Token inválido.'], Response::HTTP_FORBIDDEN);
        }

        $arquivo = $request->files->get('foto');
        if ($arquivo === null) {
            return new JsonResponse(['erro' => 'Nenhuma imagem enviada.'], Response::HTTP_BAD_REQUEST);
        }

        /** @var User $user */
        $user = $this->getUser();
        $perfil = $this->obterOuCriarPerfil->executar($user);

        try {
            $this->atualizarFoto->executar($perfil, new AtualizarFotoInput($arquivo));
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['erro' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $urlFoto = $this->generateUrl('app_profile_foto_serve', ['nome' => $perfil->getFotoUrl()]);

        return new JsonResponse(['ok' => true, 'url' => $urlFoto]);
    }

    #[Route('/foto/{nome}', name: '_foto_serve', methods: ['GET'])]
    public function servirFoto(string $nome): Response
    {
        // Rejeita path traversal antes de qualquer acesso ao banco ou filesystem
        if (basename($nome) !== $nome) {
            throw $this->createNotFoundException('Foto não encontrada.');
        }

        $tenant = $this->tenantContext->getCurrentTenant();
        $perfil = $tenant === null ? null : $this->profileRepository->buscarPorFotoUrlETenant($nome, $tenant);

        if ($perfil === null) {
            throw $this->createNotFoundException('Foto não encontrada.');
        }

        // A chave sai do perfil persistido (escopo global: a foto é do User). Se o armazenamento
        // se recusar a endereçar o nome, para quem pede é o mesmo que não existir — 404, nunca 500.
        try {
            $chave = ChavesDePerfil::foto($perfil);
        } catch (ChaveDeArquivoInvalida) {
            throw $this->createNotFoundException('Arquivo não encontrado.');
        }

        if (!$this->armazenamento->existe($chave)) {
            throw $this->createNotFoundException('Arquivo não encontrado.');
        }

        return $this->entrega->resposta($chave, $nome, inline: true);
    }

    /** Tipo de vínculo: só o primário do escritório ou o Master altera (desenho 07, vincOps.off). */
    private function podeAlterarVinculo(User $user, ?UserTenant $userTenant): bool
    {
        return $userTenant !== null && $this->regraDosPrimarios->podeGerirPrimarios($user, $userTenant->getTenant());
    }
}
