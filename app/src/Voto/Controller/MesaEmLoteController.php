<?php

declare(strict_types=1);

namespace App\Voto\Controller;

use App\Voto\DTO\ResultadoDoLoteDePautas;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Service\AvisosDoVoto;
use App\Voto\Service\GuardaDaEquipeDoVoto;
use App\Voto\UseCase\EncerrarPautasUseCase;
use App\Voto\UseCase\LiberarPautasUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A mesa, em várias pautas de uma vez, pelo telão: "Liberar pautas" e "Encerrar as N pautas abertas" (desenho 18 de
 * 16/12). Mesma guarda, mesmo token e mesma barreira da equipe das ações por pauta ({@see MesaDaAssembleiaController}).
 * Se uma pauta for recusada, as outras seguem e o aviso vermelho diz qual foi e por quê.
 */
#[Route('/voto/assembleias/{id}/pautas', requirements: ['id' => '\d+'])]
final class MesaEmLoteController extends AbstractController
{
    public function __construct(
        private readonly GuardaDaEquipeDoVoto $guarda,
        private readonly AvisosDoVoto $avisos,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('/liberar', name: 'voto_assembleia_pautas_liberar', methods: ['POST'])]
    public function liberar(int $id, Request $request, LiberarPautasUseCase $liberar): RedirectResponse
    {
        $tenant = $this->guarda->exigir();
        $nome = $this->guarda->nomeDeQuemOpera();
        $this->executar($request, $id, static fn (array $pautas): ResultadoDoLoteDePautas => $liberar->executar(
            $tenant,
            $id,
            $pautas,
            $request->request->getInt('convocacao', 1),
            MesaDaAssembleiaController::minutos($request),
            $nome,
        ), 'liberadas', 'nao_liberadas');

        return $this->voltar($request, $id);
    }

    #[Route('/encerrar-abertas', name: 'voto_assembleia_pautas_encerrar', methods: ['POST'])]
    public function encerrar(int $id, Request $request, EncerrarPautasUseCase $encerrar): RedirectResponse
    {
        $tenant = $this->guarda->exigir();
        $nome = $this->guarda->nomeDeQuemOpera();
        $motivo = (string) $request->request->get('motivo', '');
        $this->executar($request, $id, static fn (array $pautas): ResultadoDoLoteDePautas => $encerrar->executar($tenant, $id, $pautas, $nome, $motivo), 'encerradas', 'nao_encerradas');

        return $this->voltar($request, $id);
    }

    /** @param callable(list<int>): ResultadoDoLoteDePautas $acao */
    private function executar(Request $request, int $id, callable $acao, string $avisoOk, string $avisoDeFalha): void
    {
        if (!$this->isCsrfTokenValid('voto_assembleia_' . $id, (string) $request->request->get('_token'))) {
            $this->avisos->erro($this->tradutor->trans('voto.assembleia.gestor.aviso.sessao_expirada'));

            return;
        }
        try {
            $this->avisar($acao(self::pautasMarcadas($request)), $avisoOk, $avisoDeFalha);
        } catch (OperacaoInvalidaNaAssembleiaException $e) {
            $this->avisos->erro($e->getMessage());
        } catch (AssembleiaNaoEncontradaException) {
            throw $this->createNotFoundException();
        }
    }

    private function avisar(ResultadoDoLoteDePautas $resultado, string $avisoOk, string $avisoDeFalha): void
    {
        if ($resultado->feitas > 0) {
            $this->avisos->ok($this->tradutor->trans('voto.assembleia.gestor.mesa_lote.' . $avisoOk, ['n' => $resultado->feitas]));
        }
        if ([] !== $resultado->falhas) {
            $this->avisos->erro($this->tradutor->trans('voto.assembleia.gestor.mesa_lote.' . $avisoDeFalha, ['falhas' => $resultado->falhasEmTexto()]));
        }
    }

    /** @return list<int> */
    private static function pautasMarcadas(Request $request): array
    {
        $ids = array_filter($request->request->all('pautas'), static fn (mixed $v): bool => \is_string($v) && 1 === preg_match('/^\d{1,9}$/', $v));

        return array_values(array_map(intval(...), $ids));
    }

    /** Volta ao telão, na pauta que a mesa estava vendo. */
    private function voltar(Request $request, int $id): RedirectResponse
    {
        $emFoco = $request->request->getInt('em_foco');

        return $this->redirectToRoute('voto_assembleia_telao', ['id' => $id] + ($emFoco > 0 ? ['pauta' => $emFoco] : []));
    }
}
