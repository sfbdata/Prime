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
 * dentro da transação da batida, depois do INSERT (a batida já tem o id):
 *
 * - rosto conferido: o cadastro travado soma a tentativa de sucesso (zera as falhas seguidas);
 * - sem facial com o motivo: o evento "Facial não conferida" ligado à batida ({@see RegistrarFacialNaoConferidaUseCase});
 * - nenhuma: nada.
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

    /** @throws CadastroFacialRecusadoException `sem_falhas`: o "Registrar sem facial" perdeu as falhas no meio do caminho */
    public function executar(FacialDaBatida $facial, RegistroPonto $batida): void
    {
        $pessoa = $batida->getUser() ?? throw new \LogicException('Batida sem pessoa.');
        $escritorio = $batida->getTenant() ?? throw new \LogicException('Batida sem escritório.');
        if ($facial->conferida) {
            $this->somarAcerto($pessoa, $escritorio);

            return;
        }
        if ($facial->motivoSemFacial !== null) {
            $this->naoConferida->executar($pessoa, $escritorio, (int) $batida->getId(), $facial->motivoSemFacial);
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
