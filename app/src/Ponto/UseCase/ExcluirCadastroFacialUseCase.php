<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\SituacaoFacialOutput;
use App\Ponto\Enum\AcaoDaTrilhaDoPonto;
use App\Ponto\Repository\CadastroFacialDoPontoRepository;
use App\Ponto\Service\DetalheDaTrilhaDoPonto;
use App\Ponto\Service\TrilhaDoPonto;

/**
 * A pessoa exclui o próprio cadastro facial: "Excluir meu cadastro", com confirmação (D4) (M19.1, spec
 * facial-sem-fornecedor-m19-1, seção 4, exclusão 1; desenho 16 L822).
 *
 * Quem: a própria pessoa, no escritório da sessão. Só o cadastro dela naquele escritório; o de outro escritório fica.
 * Para quê: tirar o template e a decisão, na hora. Da próxima vez, a janela "Cadastro facial" volta a aparecer.
 * Pré-condições: só a sessão no escritório (LGPD, decisão do Coordenador de 01/12): a exclusão funciona com a facial
 * desligada pelo Master ou pelo escritório e mesmo sem o módulo do ponto (a pessoa pode tê-lo perdido).
 * Fluxo: trava o cadastro, apaga a linha (o template junto) e registra "Cadastro facial excluído" na trilha do Ponto,
 * no mesmo COMMIT. Sem cadastro, nada muda e a trilha não ganha evento. As batidas ficam (são registro de ponto).
 * Recusas: nenhuma. Quem chama garante a pessoa e o escritório da sessão.
 */
final class ExcluirCadastroFacialUseCase
{
    public function __construct(
        private readonly CadastroFacialDoPontoRepository $cadastros,
        private readonly TrilhaDoPonto $trilha,
    ) {
    }

    public function executar(User $pessoa, Tenant $escritorio): SituacaoFacialOutput
    {
        $this->trilha->emTransacao(function () use ($pessoa, $escritorio): void {
            $cadastro = $this->cadastros->daPessoaTravado($escritorio, $pessoa);
            if ($cadastro === null) {
                return;
            }
            $this->cadastros->remover($cadastro, flush: true);
            $this->trilha->registrar($escritorio, $pessoa, AcaoDaTrilhaDoPonto::CadastroFacialExcluido->value, DetalheDaTrilhaDoPonto::doCadastroFacial($pessoa));
        });

        return SituacaoFacialOutput::semCadastro();
    }
}
