<?php

declare(strict_types=1);

namespace App\Voto\Controller;

use App\Shared\Http\RedeDoCliente;
use App\Voto\DTO\SolicitarCodigoDaAssembleiaInput;
use App\Voto\Entity\Assembleia;
use App\Voto\Service\AssembleiaDoPortal;
use App\Shared\Service\DepoisDaResposta;
use App\Shared\Service\DigitoVerificador;
use App\Voto\UseCase\LocalizarEleitorNoPortalUseCase;
use App\Voto\UseCase\MontarPortalDaAssembleiaUseCase;
use App\Voto\UseCase\SolicitarCodigoDaAssembleiaUseCase;
use App\Voto\UseCase\ConfirmarCodigoDaAssembleiaUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Route('/voto/v/{codigo}', requirements: ['codigo' => '[a-f0-9]{32}'])]
final class PortalDaAssembleiaController extends AbstractController
{
    public function __construct(
        private readonly MontarPortalDaAssembleiaUseCase $montar,
        private readonly AssembleiaDoPortal $acesso,
        private readonly SolicitarCodigoDaAssembleiaUseCase $solicitar,
        private readonly ConfirmarCodigoDaAssembleiaUseCase $confirmar,
        private readonly RateLimiterFactoryInterface $votoPortalEnvioLimiter,
        private readonly ValidatorInterface $validator,
        private readonly RateLimiterFactoryInterface $votoPortalConfirmacaoLimiter,
        private readonly \App\Voto\Service\EnderecoPublicoDaAssembleia $endereco,
        private readonly \App\Voto\UseCase\ConferirComprovanteUseCase $conferirComprovante,
        private readonly LocalizarEleitorNoPortalUseCase $localizarEleitor,
        private readonly RateLimiterFactoryInterface $votoPortalLocalizarLimiter,
        private readonly DepoisDaResposta $depoisDaResposta,
    ) {
    }

    #[Route('', name: 'voto_assembleia_portal', methods: ['GET'])]
    public function portal(Request $request, string $codigo): Response
    {
        if ($request->query->getBoolean('presencial')) {
            $request->getSession()->set('voto_terminal_codigo', $codigo);
            $request->getSession()->remove('voto_terminal_token_hash');
            $request->getSession()->remove($this->chave($codigo));
        }

        return $this->pagina($request, $codigo);
    }

    /**
     * Passo 1. Lista com CPF: nome completo e CPF; sem CPF na lista, nome, unidade e bloco, como sempre foi.
     *
     * Privacidade: nunca se diz "não encontrado". Nome e CPF que não casam seguem ao passo 2 só com o nome, e o código não
     * chega a ninguém. Quando casam, o passo 2 mostra a unidade e o bloco do cadastro (pedido do dono), o que confirma
     * que o cadastro existe para quem sabe nome e CPF dele. Por isso cada tentativa com CPF consome uma ficha do limitador
     * próprio `votoPortalLocalizarLimiter` do IP (60 em 10 minutos, folga para o terminal da mesa), que barra a
     * varredura de CPFs. O modo antigo (sem CPF) não revela nada neste passo e não consome.
     */
    #[Route('/localizar', name: 'voto_assembleia_portal_localizar', methods: ['POST'])]
    public function localizar(Request $request, string $codigo): Response
    {
        $a = $this->acesso->exigir($codigo);
        if (!$this->csrfValido($request, $codigo)) {
            return $this->pagina($request, $codigo, 'A página expirou. Tente novamente.', 400);
        }
        $portal = $this->montar->executar($codigo);
        $nome = trim($request->request->getString('nome'));
        if ($portal?->pedeCpf === true) {
            return $this->localizarPorCpf($request, $codigo, $a, $nome);
        }
        $input = new SolicitarCodigoDaAssembleiaInput(
            $nome,
            trim($request->request->getString('unidade')),
            trim($request->request->getString('bloco')),
            'localizacao@example.com',
            str_repeat('a', 32),
        );
        if (\count($this->validator->validate($input)) > 0) {
            return $this->pagina($request, $codigo, 'Informe seu nome completo e a unidade conforme a lista da votação.', 422);
        }
        $request->getSession()->set($this->chave($codigo), [
            'nome' => $input->nome, 'unidade' => $input->unidade, 'bloco' => $input->bloco,
            'exibir_unidade' => $input->unidade, 'exibir_bloco' => $input->bloco,
        ]);

        return $this->voltar($codigo);
    }

    /** Passo 1 com CPF (lista em que todas as aptas têm CPF): limitador próprio, nome + CPF e a escolha da unidade. */
    private function localizarPorCpf(Request $request, string $codigo, Assembleia $a, string $nome): Response
    {
        if (!$this->votoPortalLocalizarLimiter->create(RedeDoCliente::chaveDoPedido($request))->consume()->isAccepted()) {
            return $this->pagina($request, $codigo, 'Muitas solicitações. Aguarde alguns minutos e tente novamente.', 429);
        }
        $cpf = DigitoVerificador::digitos($request->request->getString('cpf'));
        $input = new SolicitarCodigoDaAssembleiaInput($nome, '', '', 'localizacao@example.com', str_repeat('a', 32), $cpf);
        if (\count($this->validator->validate($input)) > 0) {
            return $this->pagina($request, $codigo, 'Informe seu nome completo e um CPF válido, como constam na lista da votação.', 422);
        }
        $estado = ['nome' => $input->nome, 'cpf' => $cpf];
        $achadas = $this->localizarEleitor->executar($a, $input->nome, $cpf);
        if (1 === \count($achadas)) {
            $estado['exibir_unidade'] = $achadas[0]['unidade'];
            $estado['exibir_bloco'] = $achadas[0]['bloco'];
        } elseif (\count($achadas) > 1) {
            $estado['opcoes'] = $achadas;
        }
        $request->getSession()->set($this->chave($codigo), $estado);

        return $this->voltar($codigo);
    }

    /** Dono de mais de uma unidade escolhe uma antes do e-mail. A escolha só vale se estiver na lista que casou. */
    #[Route('/escolher', name: 'voto_assembleia_portal_escolher', methods: ['POST'])]
    public function escolher(Request $request, string $codigo): Response
    {
        $this->acesso->exigir($codigo);
        if (!$this->csrfValido($request, $codigo)) {
            return $this->pagina($request, $codigo, 'A página expirou. Tente novamente.', 400);
        }
        $estado = $this->estado($request, $codigo);
        $opcoes = $estado['opcoes'] ?? [];
        $indice = $request->request->getString('opcao');
        if (!\is_array($opcoes) || 1 !== preg_match('/^\d{1,3}$/', $indice) || !isset($opcoes[(int) $indice])) {
            return $this->pagina($request, $codigo, 'Escolha uma das unidades da lista.', 422);
        }
        $estado['exibir_unidade'] = $estado['escolha_unidade'] = $opcoes[(int) $indice]['unidade'];
        $estado['exibir_bloco'] = $estado['escolha_bloco'] = $opcoes[(int) $indice]['bloco'];
        $request->getSession()->set($this->chave($codigo), $estado);

        return $this->voltar($codigo);
    }

    #[Route('/codigo', name: 'voto_assembleia_portal_solicitar', methods: ['POST'])]
    public function solicitar(Request $request, string $codigo): Response
    {
        $a = $this->acesso->exigir($codigo);
        if (!$this->csrfValido($request, $codigo)) {
            return $this->pagina($request, $codigo, 'A página expirou. Tente novamente.', 400);
        }
        if (!$this->votoPortalEnvioLimiter->create(RedeDoCliente::chaveDoPedido($request))->consume()->isAccepted()) {
            return $this->pagina($request, $codigo, 'Muitas solicitações. Aguarde alguns minutos e tente novamente.', 429);
        }
        $estado = $this->estado($request, $codigo);
        $estado['email'] = mb_strtolower(trim($request->request->getString('email')));
        if (isset($estado['opcoes']) && !isset($estado['escolha_unidade'])) {
            return $this->pagina($request, $codigo, 'Escolha uma das unidades da lista.', 422);
        }
        $estado['desafio'] ??= bin2hex(random_bytes(16));
        $input = $this->input($estado);
        if (\count($this->validator->validate($input)) > 0) {
            return $this->pagina($request, $codigo, 'Confira os dados e informe o e-mail cadastrado na unidade.', 422);
        }
        // A tela responde na hora; o pedido é tratado e o e-mail sai logo depois.
        $this->depoisDaResposta->executar(fn () => $this->solicitar->executar($a, $input));
        $request->getSession()->set($this->chave($codigo), $estado);

        return $this->voltar($codigo);
    }

    #[Route('/confirmar', name: 'voto_assembleia_portal_confirmar', methods: ['POST'])]
    public function confirmar(Request $request, string $codigo): Response
    {
        $a = $this->acesso->exigir($codigo);
        if (!$this->csrfValido($request, $codigo)) {
            return $this->pagina($request, $codigo, 'A página expirou. Tente novamente.', 400);
        }
        if (!$this->votoPortalConfirmacaoLimiter->create(RedeDoCliente::chaveDoPedido($request))->consume()->isAccepted()) {
            return $this->pagina($request, $codigo, 'Muitas tentativas. Aguarde alguns minutos e tente novamente.', 429);
        }
        $input = $this->input($this->estado($request, $codigo));
        if (\count($this->validator->validate($input)) > 0) {
            return $this->pagina($request, $codigo, 'Solicite um novo código para continuar.', 422);
        }
        $token = $this->confirmar->executar($a, $input, $request->request->getString('codigo_acesso'));
        if ($token === null) {
            return $this->pagina($request, $codigo, 'Código inválido, expirado ou bloqueado. Confira os dados ou solicite um novo código.', 422);
        }
        $request->getSession()->remove($this->chave($codigo));
        if ($request->getSession()->get('voto_terminal_codigo') === $codigo) {
            $request->getSession()->set('voto_terminal_token_hash', hash('sha256', $token));
        }
        $request->getSession()->migrate(true);

        return $this->protegida($this->redirectToRoute('voto_assembleia_cedula', ['token' => $token], 303));
    }

    #[Route('/comprovante', name: 'voto_assembleia_portal_comprovante', methods: ['POST'])]
    public function comprovante(Request $request, string $codigo): Response
    {
        $a = $this->acesso->exigir($codigo);
        if (!$this->csrfValido($request, $codigo)) {
            return $this->pagina($request, $codigo, 'A página expirou. Tente novamente.', 400);
        }
        if (!$this->votoPortalConfirmacaoLimiter->create(RedeDoCliente::chaveDoPedido($request))->consume()->isAccepted()) {
            return $this->pagina($request, $codigo, 'Muitas tentativas. Aguarde alguns minutos e tente novamente.', 429);
        }
        $texto = trim($request->request->getString('comprovante'));
        $conferido = $this->conferirComprovante->executar($a, $texto);

        return $this->pagina($request, $codigo, null, 200, ['texto' => $texto, 'conferido' => $conferido]);
    }

    #[Route('/reiniciar', name: 'voto_assembleia_portal_reiniciar', methods: ['POST'])]
    public function reiniciar(Request $request, string $codigo): Response
    {
        if (!$this->csrfValido($request, $codigo)) {
            return $this->pagina($request, $codigo, 'A página expirou. Tente novamente.', 400);
        }
        $request->getSession()->remove($this->chave($codigo));
        $request->getSession()->remove('voto_terminal_token_hash');
        $request->getSession()->migrate(true);

        return $this->voltar($codigo);
    }

    #[Route('/sair-terminal', name: 'voto_assembleia_portal_sair_terminal', methods: ['POST'])]
    public function sairTerminal(Request $request, string $codigo): Response
    {
        if (!$this->csrfValido($request, $codigo)) {
            return $this->pagina($request, $codigo, 'A página expirou. Tente novamente.', 400);
        }
        $request->getSession()->remove('voto_terminal_codigo');
        $request->getSession()->remove('voto_terminal_token_hash');
        $request->getSession()->remove($this->chave($codigo));
        $request->getSession()->migrate(true);

        return $this->voltar($codigo);
    }

    /** @param array{texto: string, conferido: \App\Voto\DTO\ComprovanteConferido|null}|null $comprovante resultado da conferência pública */
    private function pagina(Request $request, string $codigo, ?string $erro = null, int $status = 200, ?array $comprovante = null): Response
    {
        $portal = $this->montar->executar($codigo);
        if ($portal === null) {
            return $this->protegida($this->render('voto/cedula/indisponivel.html.twig', ['limite' => false], new Response('', 404)));
        }

        return $this->protegida($this->render('voto/portal/entrada.html.twig', [
            'hostPublico' => parse_url($this->endereco->gerar($codigo), PHP_URL_HOST),
            'portal' => $portal, 'estado' => $this->estado($request, $codigo), 'erro' => $erro, 'comprovante' => $comprovante,
        ], new Response('', $status)));
    }

    /** @return array<string, mixed> */
    private function estado(Request $request, string $codigo): array
    {
        return $request->getSession()->get($this->chave($codigo), []);
    }

    /** @param array<string, mixed> $estado */
    private function input(array $estado): SolicitarCodigoDaAssembleiaInput
    {
        return new SolicitarCodigoDaAssembleiaInput($estado['nome'] ?? '', $estado['unidade'] ?? '', $estado['bloco'] ?? '', $estado['email'] ?? '', $estado['desafio'] ?? '', $estado['cpf'] ?? null, $estado['escolha_unidade'] ?? null, $estado['escolha_bloco'] ?? null);
    }

    private function chave(string $codigo): string
    {
        return 'voto_portal_' . $codigo;
    }

    private function csrfValido(Request $request, string $codigo): bool
    {
        return $this->isCsrfTokenValid($this->chave($codigo), $request->request->getString('_token'));
    }

    private function voltar(string $codigo): Response
    {
        return $this->protegida($this->redirectToRoute('voto_assembleia_portal', ['codigo' => $codigo], 303));
    }

    private function protegida(Response $resposta): Response
    {
        $resposta->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $resposta->headers->set('Cache-Control', 'no-store, private');
        $resposta->headers->set('Referrer-Policy', 'no-referrer');

        return $resposta;
    }
}
