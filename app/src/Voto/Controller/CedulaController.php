<?php

declare(strict_types=1);

namespace App\Voto\Controller;

use App\Entity\Auth\User;
use App\Shared\Http\RedeDoCliente;
use App\Voto\DTO\RegistrarVotoInput;
use App\Voto\Exception\CedulaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\UseCase\MontarCedulaUseCase;
use App\Voto\UseCase\ObterParticipacaoDaPautaUseCase;
use App\Voto\UseCase\RegistrarAberturaDoLinkUseCase;
use App\Voto\UseCase\RegistrarPresencaUseCase;
use App\Voto\UseCase\RegistrarVotoUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Cédula da unidade na assembleia de condomínio, pelo link pessoal `/votar/{token}` (spec
 * docs/specs/voto-assembleia-condominio.md, seções 1, 4 e 5). SEM login (`access_control` PUBLIC_ACCESS), fora das
 * guardas de termo e de escritório, com o `TenantFilter` desligado (`CedulaSemTenantFilterListener`): toda consulta usa
 * o escritório da assembleia.
 *
 * Token inexistente, ou escritório sem o Voto liberado, responde 404 e consome o limitador `voto_cedula_invalido`
 * (20 por minuto por IP; estourou, 429). Token válido não passa pelo limitador: na assembleia presencial muitos
 * moradores usam o mesmo wi-fi. Toda resposta sai com `noindex`, sem cache e sem Referer.
 *
 * Abrir a cédula grava "Abriu o link" e o primeiro gesto da pessoa (js/voto-presenca.js) grava a presença, separados do
 * voto (spec docs/specs/voto-presenca-1612.md).
 *
 * O voto é POST com CSRF `voto_cedula_{token}` e volta à cédula (PRG) com a mensagem no aviso da página.
 */
#[Route('/votar/{token}', requirements: ['token' => '[a-f0-9]{40}'])]
final class CedulaController extends AbstractController
{
    public const CSRF_PREFIXO = 'voto_cedula_';
    public const FLASH_OK = 'voto_cedula_ok';
    public const FLASH_ERRO = 'voto_cedula_erro';

    public function __construct(
        private readonly MontarCedulaUseCase $montar,
        private readonly RegistrarVotoUseCase $registrar,
        private readonly RateLimiterFactoryInterface $votoCedulaInvalidoLimiter,
        private readonly TranslatorInterface $tradutor,
        private readonly ObterParticipacaoDaPautaUseCase $participacao,
        private readonly RateLimiterFactoryInterface $votoCedulaParticipacaoLimiter,
        private readonly RegistrarAberturaDoLinkUseCase $abertura,
        private readonly RegistrarPresencaUseCase $presenca,
        private readonly RateLimiterFactoryInterface $votoCedulaPresencaLimiter,
    ) {
    }

    #[Route('', name: 'voto_assembleia_cedula', methods: ['GET'])]
    public function cedula(Request $request, string $token): Response
    {
        $cedula = $this->montar->executar($token, $this->logado($request));
        if (null === $cedula) {
            return $this->naoEncontrada($request);
        }
        if ($cedula->faltaRegistrarAbertura && self::abertaDeVerdade($request)) {
            $this->abertura->executar($token, $this->logado($request));
        }

        return $this->protegida($this->render('voto/cedula/cedula.html.twig', [
            'cedula' => $cedula,
            'token' => $token,
        ]));
    }

    /**
     * Participação das pautas da unidade para a caixa "Acompanhar" (polling do js/voto-acompanhar.js, uma requisição por
     * cédula): só "N de M" e o estado, nunca o voto por opção. Mesmo acesso da cédula: token inválido, escritório sem o
     * Voto ou assembleia não publicada dão 404 em JSON. Limite próprio por token (12 por minuto), 429 acima dele.
     */
    #[Route('/participacao', name: 'voto_assembleia_cedula_participacao', methods: ['GET'])]
    public function participacao(Request $request, string $token): Response
    {
        if (!$this->votoCedulaParticipacaoLimiter->create(hash('sha256', $token))->consume()->isAccepted()) {
            return $this->protegida(new JsonResponse(['ok' => false], Response::HTTP_TOO_MANY_REQUESTS));
        }
        $dados = $this->participacao->executar($token);
        if (null === $dados) {
            $aceito = $this->votoCedulaInvalidoLimiter->create(RedeDoCliente::chaveDoPedido($request))->consume()->isAccepted();

            return $this->protegida(new JsonResponse(['ok' => false], $aceito ? Response::HTTP_NOT_FOUND : Response::HTTP_TOO_MANY_REQUESTS));
        }

        return $this->protegida(new JsonResponse(['pautas' => array_map(static fn ($p): array => $p->paraJson(), $dados)]));
    }

    /**
     * Presença pelo primeiro gesto na cédula. Fora da janela (antes da primeira pauta aberta, depois do fim), unidade não
     * apta ou equipe conferindo o link: `registrada` false, sem erro na tela. Limite próprio por token (10 por minuto).
     */
    #[Route('/presenca', name: 'voto_assembleia_cedula_presenca', methods: ['POST'])]
    public function presenca(Request $request, string $token): Response
    {
        if (!$this->votoCedulaPresencaLimiter->create(hash('sha256', $token))->consume()->isAccepted()) {
            return $this->protegida(new JsonResponse(['registrada' => false], Response::HTTP_TOO_MANY_REQUESTS));
        }
        if (!$this->isCsrfTokenValid(self::CSRF_PREFIXO . $token, (string) $request->request->get('_token'))) {
            return $this->protegida(new JsonResponse(['registrada' => false], Response::HTTP_FORBIDDEN));
        }
        try {
            return $this->protegida(new JsonResponse($this->presenca->executar($token, $this->logado($request))->paraJson()));
        } catch (CedulaNaoEncontradaException) {
            $aceito = $this->votoCedulaInvalidoLimiter->create(RedeDoCliente::chaveDoPedido($request))->consume()->isAccepted();

            return $this->protegida(new JsonResponse(['registrada' => false], $aceito ? Response::HTTP_NOT_FOUND : Response::HTTP_TOO_MANY_REQUESTS));
        }
    }

    #[Route('/pauta/{pauta}', name: 'voto_assembleia_cedula_votar', requirements: ['pauta' => '\d+'], methods: ['POST'])]
    public function votar(Request $request, string $token, int $pauta): Response
    {
        $json = str_contains((string) $request->headers->get('Accept'), 'application/json');

        if (!$this->isCsrfTokenValid(self::CSRF_PREFIXO . $token, (string) $request->request->get('_token'))) {
            if ($json) {
                return $this->respostaJson(false, $this->tradutor->trans('voto.assembleia.cedula.toast.expirada'), Response::HTTP_BAD_REQUEST);
            }
            $this->addFlash(self::FLASH_ERRO, $this->tradutor->trans('voto.assembleia.cedula.toast.expirada'));

            return $this->deVoltaACedula($token);
        }

        try {
            $comprovante = $this->registrar->executar(new RegistrarVotoInput($token, $pauta, $this->opcoesDoPedido($request), $this->nulosDoPedido($request)));
            if ($json) {
                return $this->respostaJson(true, $this->tradutor->trans('voto.assembleia.cedula.toast.registrado'), Response::HTTP_OK, $comprovante);
            }
            $this->addFlash(self::FLASH_OK, $this->tradutor->trans('voto.assembleia.cedula.toast.registrado'));
        } catch (CedulaNaoEncontradaException) {
            return $this->naoEncontrada($request);
        } catch (OperacaoInvalidaNaAssembleiaException $recusa) {
            if ($json) {
                return $this->respostaJson(false, $recusa->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $this->addFlash(self::FLASH_ERRO, $recusa->getMessage());
        }

        return $this->deVoltaACedula($token);
    }

    /**
     * As opções do pedido: `opcao=7` (uma só, como a cédula sempre mandou) ou `opcao[]=7&opcao[]=9` (pauta de várias
     * vagas). Valor que não é número vira 0, que o UseCase recusa como opção inválida. Sem nada, lista vazia.
     *
     * @return list<int>
     */
    private function opcoesDoPedido(Request $request): array
    {
        $bruto = $request->request->all()['opcao'] ?? [];
        if (!\is_array($bruto)) {
            $bruto = '' === $bruto ? [] : [$bruto];
        }

        return array_values(array_map(static fn (mixed $v): int => \is_scalar($v) ? (int) $v : 0, $bruto));
    }

    /** @return list<mixed> preserva entradas inválidas para recusa pelo UseCase */
    private function nulosDoPedido(Request $request): array
    {
        $bruto = $request->request->all()['numero_nulo'] ?? [];
        if (!\is_array($bruto)) {
            return [$bruto];
        }

        return array_values(array_filter($bruto, static fn (mixed $valor): bool => '' !== $valor));
    }

    /** Resposta da cabine (js/voto-cabine.js): o voto vai por fetch e a tela decide o que mostrar. */
    private function respostaJson(bool $ok, string $mensagem, int $status = Response::HTTP_OK, ?string $comprovante = null): Response
    {
        $corpo = ['ok' => $ok, 'mensagem' => $mensagem];
        if (null !== $comprovante) {
            $corpo['comprovante'] = $comprovante;
        }

        return $this->protegida(new JsonResponse($corpo, $status));
    }

    /** HEAD e pré-carregamento do navegador não são alguém abrindo o link. */
    private static function abertaDeVerdade(Request $request): bool
    {
        return $request->isMethod('GET')
            && !str_contains(strtolower($request->headers->get('Sec-Purpose', '') . $request->headers->get('Purpose', '')), 'prefetch');
    }

    /**
     * Quem está logado, para não contar a equipe que só confere o link. No terminal presencial a conta é de quem ligou o
     * aparelho, e quem usa a cédula é o participante: vale como ninguém logado.
     */
    private function logado(Request $request): ?User
    {
        if ($request->hasPreviousSession() && $request->getSession()->has('voto_terminal_codigo')) {
            return null;
        }
        $usuario = $this->getUser();

        return $usuario instanceof User ? $usuario : null;
    }

    /** 404 que consome o limitador por IP; estourou, 429. Mesma página nos dois casos. */
    private function naoEncontrada(Request $request): Response
    {
        $aceito = $this->votoCedulaInvalidoLimiter->create(RedeDoCliente::chaveDoPedido($request))->consume()->isAccepted();

        return $this->protegida($this->render('voto/cedula/indisponivel.html.twig', [
            'limite' => !$aceito,
        ], new Response('', $aceito ? Response::HTTP_NOT_FOUND : Response::HTTP_TOO_MANY_REQUESTS)));
    }

    private function deVoltaACedula(string $token): Response
    {
        return $this->protegida($this->redirectToRoute('voto_assembleia_cedula', ['token' => $token]));
    }

    private function protegida(Response $resposta): Response
    {
        $resposta->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $resposta->headers->set('Cache-Control', 'no-store, private');
        $resposta->headers->set('Referrer-Policy', 'no-referrer');

        return $resposta;
    }
}
