<?php

declare(strict_types=1);

namespace App\Voto\Controller;

use App\Entity\Auth\User;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Exception\SemPermissaoNoCanalDaMesaException;
use App\Voto\Service\AvisosDoVoto;
use App\Voto\Service\GuardaDaEquipeDoVoto;
use App\Voto\UseCase\EncaminharMensagemDaMesaUseCase;
use App\Voto\UseCase\EnviarMensagemAMesaDaEquipeUseCase;
use App\Voto\UseCase\MontarCanalDaMesaUseCase;
use App\Voto\UseCase\ResponderMensagemDaMesaUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Cartão "Canal com a mesa" da aba Acompanhar (desenho 18 de 09/12/26): embutido no `_acompanhar.html.twig` por
 * `render(controller(...))`, sem rota, e as três ações por POST com CSRF (Enviar, Responder, Encaminhar), que voltam ao
 * cartão com o aviso. Mesma guarda da equipe do Voto; o recorte de quem vê e quem conduz fica nos UseCases.
 */
#[Route('/voto/canal')]
final class CanalDaMesaController extends AbstractController
{
    public const CSRF = 'voto_canal_mesa';

    public function __construct(
        private readonly GuardaDaEquipeDoVoto $guarda,
        private readonly AvisosDoVoto $avisos,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    public function cartao(MontarCanalDaMesaUseCase $montar): Response
    {
        return $this->render('voto/assembleia/_canal_da_mesa.html.twig', [
            'canal' => $montar->executar($this->guarda->exigir(), $this->pessoa()),
        ]);
    }

    #[Route('/enviar', name: 'voto_canal_mesa_enviar', methods: ['POST'])]
    public function enviar(Request $request, EnviarMensagemAMesaDaEquipeUseCase $enviar): Response
    {
        $tenant = $this->guarda->exigir();
        if ($this->tokenValido($request)) {
            try {
                $enviar->executar($tenant, $this->pessoa(), $this->guarda->nomeDeQuemOpera(), self::id($request->request->getString('pauta')), $request->request->getString('texto'));
                $this->avisos->ok($this->tradutor->trans('voto.assembleia.canal.enviada'));
            } catch (OperacaoInvalidaNaAssembleiaException $e) {
                $this->avisos->erro($e->getMessage());
            }
        }

        return $this->volta();
    }

    #[Route('/{mensagem}/responder', name: 'voto_canal_mesa_responder', requirements: ['mensagem' => '\d+'], methods: ['POST'])]
    public function responder(Request $request, int $mensagem, ResponderMensagemDaMesaUseCase $responder): Response
    {
        $tenant = $this->guarda->exigir();
        if ($this->tokenValido($request)) {
            try {
                $responder->executar($tenant, $this->pessoa(), $this->guarda->nomeDeQuemOpera(), $mensagem, $request->request->getString('resposta'));
                $this->avisos->ok($this->tradutor->trans('voto.assembleia.canal.respondida_ok'));
            } catch (AssembleiaNaoEncontradaException) {
                throw $this->createNotFoundException();
            } catch (SemPermissaoNoCanalDaMesaException) {
                throw $this->createAccessDeniedException();
            } catch (OperacaoInvalidaNaAssembleiaException $e) {
                $this->avisos->erro($e->getMessage());
            }
        }

        return $this->volta();
    }

    #[Route('/{mensagem}/encaminhar', name: 'voto_canal_mesa_encaminhar', requirements: ['mensagem' => '\d+'], methods: ['POST'])]
    public function encaminhar(Request $request, int $mensagem, EncaminharMensagemDaMesaUseCase $encaminhar): Response
    {
        $tenant = $this->guarda->exigir();
        if ($this->tokenValido($request)) {
            try {
                $feita = $encaminhar->executar($tenant, $this->pessoa(), $this->guarda->nomeDeQuemOpera(), $mensagem, self::id($request->request->getString('para')));
                $this->avisos->ok($this->tradutor->trans('voto.assembleia.canal.encaminhada_ok', ['nome' => (string) $feita->getEncaminhadaParaNome()]));
            } catch (AssembleiaNaoEncontradaException) {
                throw $this->createNotFoundException();
            } catch (SemPermissaoNoCanalDaMesaException) {
                throw $this->createAccessDeniedException();
            } catch (OperacaoInvalidaNaAssembleiaException $e) {
                $this->avisos->erro($e->getMessage());
            }
        }

        return $this->volta();
    }

    private function tokenValido(Request $request): bool
    {
        if ($this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
            return true;
        }
        $this->avisos->erro($this->tradutor->trans('voto.assembleia.canal.expirada'));

        return false;
    }

    private function volta(): Response
    {
        return $this->redirectToRoute('voto_index', ['aba' => 'aco', '_fragment' => 'canal-da-mesa'], 303);
    }

    private function pessoa(): User
    {
        $usuario = $this->getUser();

        return $usuario instanceof User ? $usuario : throw $this->createAccessDeniedException();
    }

    private static function id(string $valor): ?int
    {
        return 1 === preg_match('/^\d{1,9}$/', $valor) ? (int) $valor : null;
    }
}
