<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\PlanoDaConferencia;
use App\MasterMed\DTO\RetratoDoMed;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedUsuario;
use App\MasterMed\Enum\SecaoDaConferencia;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedUsuarioRepository;

/**
 * Carrega o espelho e calcula o que a conferência diária tiraria dele (spec master-med 7.2(a)): conta ou usuário que o
 * Med não devolveu sai, salvo quando o espelho recebeu fato dele DEPOIS que a seção começou a ser lida (chegou depois
 * da leitura: não mexe). Não muda nada: só monta o {@see PlanoDaConferencia} para a trava decidir.
 */
final class PlanejadorDaConferencia
{
    public function __construct(
        private readonly MedContaRepository $contas,
        private readonly MedUsuarioRepository $usuarios,
    ) {
    }

    public function planejar(RetratoDoMed $retrato): PlanoDaConferencia
    {
        $contas = [];
        foreach ($this->contas->todasDoProduto(AplicadorDosFatosDoMed::PRODUTO) as $conta) {
            $contas[$conta->getIdNoMed()] = $conta;
        }
        $usuarios = [];
        foreach ($this->usuarios->todosDoProduto(AplicadorDosFatosDoMed::PRODUTO) as $usuario) {
            $usuarios[PlanoDaConferencia::chaveDoUsuario($usuario->getConta()->getIdNoMed(), $usuario->getIdNoMed())] = $usuario;
        }
        $contasARemover = $this->contasARemover($retrato, $contas);

        return new PlanoDaConferencia($contas, $usuarios, $contasARemover, $this->usuariosARemover($retrato, $usuarios, $contasARemover));
    }

    /**
     * @param array<int, MedConta> $contas
     *
     * @return list<MedConta>
     */
    private function contasARemover(RetratoDoMed $retrato, array $contas): array
    {
        $noRetrato = [];
        foreach ($retrato->itens(SecaoDaConferencia::Contas) as $fato) {
            $noRetrato[$fato->inteiro('id')] = true;
        }
        $inicio = $retrato->inicio(SecaoDaConferencia::Contas);

        return array_values(array_filter(
            $contas,
            static fn (MedConta $conta): bool => !isset($noRetrato[$conta->getIdNoMed()]) && $conta->getInstanteDoUltimoFato() <= $inicio,
        ));
    }

    /**
     * Os usuários das contas removidas saem junto, por CASCADE, e não entram nesta lista.
     *
     * @param array<string, MedUsuario> $usuarios
     * @param list<MedConta>            $contasARemover
     *
     * @return list<MedUsuario>
     */
    private function usuariosARemover(RetratoDoMed $retrato, array $usuarios, array $contasARemover): array
    {
        $noRetrato = [];
        foreach ($retrato->itens(SecaoDaConferencia::Usuarios) as $fato) {
            $noRetrato[PlanoDaConferencia::chaveDoUsuario($fato->inteiro('conta'), $fato->inteiro('id'))] = true;
        }
        $contasQueSaem = array_flip(array_map(static fn (MedConta $conta): int => $conta->getIdNoMed(), $contasARemover));
        $inicio = $retrato->inicio(SecaoDaConferencia::Usuarios);

        return array_values(array_filter(
            $usuarios,
            static fn (MedUsuario $usuario, string $chave): bool => !isset($noRetrato[$chave])
                && !isset($contasQueSaem[$usuario->getConta()->getIdNoMed()])
                && $usuario->getInstanteDoUltimoFato() <= $inicio,
            \ARRAY_FILTER_USE_BOTH,
        ));
    }
}
