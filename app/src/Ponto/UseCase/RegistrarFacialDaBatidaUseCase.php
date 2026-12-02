<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\FacialDaBatida;
use App\Ponto\Entity\RegistroPonto;
use App\Ponto\Exception\CadastroFacialRecusadoException;
use App\Ponto\Repository\CadastroFacialDoPontoRepository;
use App\Ponto\Service\TrilhaDoPonto;

/**
 * A parte da facial que entra no MESMO COMMIT da batida (M19.1, spec facial-sem-fornecedor-m19-1, seção 6; PR 4). Roda
 * dentro da transação da batida em dois tempos:
 *
 * - {@see marcar()}, ANTES do INSERT (a batida só aceita INSERT, gatilho registro_ponto_so_insercao): a coluna
 *   `facial_conferida` com true no rosto conferido, false quando o evento "Facial não conferida" vai ser gravado (a
 *   regra única {@see RegistrarFacialNaoConferidaUseCase::vaiGravar()}, com o cadastro travado até o COMMIT) e nula
 *   no resto;
 * - {@see executar()}, DEPOIS do INSERT (a batida já tem o id): rosto conferido, o cadastro travado soma a tentativa de
 *   sucesso (zera as falhas seguidas); coluna false, o evento ligado à batida; nada no resto. O evento segue a coluna:
 *   nunca há `false` sem evento nem evento sem `false`.
 *
 * Quem: a própria pessoa, no escritório da sessão. A falha da conferência não chega aqui: ela já foi contada num COMMIT
 * próprio, sem batida.
 */
final class RegistrarFacialDaBatidaUseCase
{
    public function __construct(
        private readonly CadastroFacialDoPontoRepository $cadastros,
        private readonly RegistrarFacialNaoConferidaUseCase $naoConferida,
        private readonly TrilhaDoPonto $trilha,
    ) {
    }

    /**
     * A coluna `facial_conferida` da batida ainda não gravada. Com a facial no pedido, trava o cadastro antes do INSERT
     * (a mesma ordem de travas em toda batida com a facial: cadastro, depois NSR).
     *
     * @throws CadastroFacialRecusadoException `sem_falhas`: o "Registrar sem facial" perdeu as falhas no meio do caminho
     */
    public function marcar(FacialDaBatida $facial, RegistroPonto $batida): void
    {
        if (!$facial->conferida && $facial->motivoSemFacial === null) {
            return;
        }
        $pessoa = $batida->getUser() ?? throw new \LogicException('Batida sem pessoa.');
        $escritorio = $batida->getTenant() ?? throw new \LogicException('Batida sem escritório.');
        if ($facial->conferida) {
            $this->cadastros->daPessoaTravado($escritorio, $pessoa);
            $batida->setFacialConferida(true);

            return;
        }
        $batida->setFacialConferida($this->naoConferida->vaiGravar($pessoa, $escritorio, (string) $facial->motivoSemFacial) ? false : null);
    }

    public function executar(FacialDaBatida $facial, RegistroPonto $batida): void
    {
        $pessoa = $batida->getUser() ?? throw new \LogicException('Batida sem pessoa.');
        $escritorio = $batida->getTenant() ?? throw new \LogicException('Batida sem escritório.');
        if ($facial->conferida) {
            $this->somarAcerto($pessoa, $escritorio);

            return;
        }
        if ($facial->motivoSemFacial !== null && $batida->getFacialConferida() === false) {
            $this->naoConferida->gravar($pessoa, $escritorio, (int) $batida->getId(), $facial->motivoSemFacial);
        }
    }

    private function somarAcerto(User $pessoa, Tenant $escritorio): void
    {
        $this->trilha->emTransacao(function () use ($pessoa, $escritorio): void {
            $cadastro = $this->cadastros->daPessoaTravado($escritorio, $pessoa);
            if ($cadastro === null) {
                return;   // excluído no meio do caminho: a identidade já foi conferida, a batida fica
            }
            $cadastro->registrarTentativa(true);
            $this->cadastros->salvar($cadastro, flush: true);
        });
    }
}
