<?php

declare(strict_types=1);

namespace App\Voto\Controller;

use App\Shared\Http\RedeDoCliente;
use App\Voto\UseCase\ValidarListaDePresencaUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Validação pública da lista de presença (pedido M6, 14/12/2026): `/voto/validar/{codigo}`, SEM login (`access_control`
 * PUBLIC_ACCESS só neste caminho), o endereço do QR do documento. Só leitura, por GET; nunca nome, CPF nem voto.
 *
 * Nomes de rota sem o prefixo `voto_`, como a validação do ponto: desligar a tela do Voto no Master não pode derrubar a
 * conferência de um documento já entregue ao cartório. As rotas estão em `CedulaSemTenantFilterListener::ROTAS`, que tira o
 * filtro de escritório e põe noindex, sem cache e sem referer. Limite por IP (`voto_lista_validacao`); sem código não gasta.
 */
final class ValidacaoDaListaDePresencaController extends AbstractController
{
    public const ROTA = 'validacao_lista_de_presenca';
    public const ROTA_DO_CODIGO = 'validacao_lista_de_presenca_codigo';

    public function __construct(
        private readonly ValidarListaDePresencaUseCase $validar,
        private readonly RateLimiterFactoryInterface $votoListaValidacaoLimiter,
    ) {
    }

    #[Route('/voto/validar', name: self::ROTA, methods: ['GET'])]
    #[Route('/voto/validar/{codigo}', name: self::ROTA_DO_CODIGO, methods: ['GET'])]
    public function validar(Request $request, string $codigo = ''): Response
    {
        $codigo = trim('' !== $codigo ? $codigo : $request->query->getString('codigo'));
        if ('' === $codigo) {
            return $this->pagina('', Response::HTTP_OK);
        }
        if (!$this->votoListaValidacaoLimiter->create(RedeDoCliente::chaveDoPedido($request))->consume()->isAccepted()) {
            return $this->pagina('', Response::HTTP_TOO_MANY_REQUESTS);
        }

        return $this->pagina(mb_substr($codigo, 0, 60), Response::HTTP_OK);
    }

    private function pagina(string $codigo, int $status): Response
    {
        return $this->render('voto/validar_lista_de_presenca.html.twig', [
            'codigo' => $codigo,
            'lista' => '' === $codigo ? null : $this->validar->executar($codigo),
            'limite' => Response::HTTP_TOO_MANY_REQUESTS === $status,
        ], new Response('', $status));
    }
}
