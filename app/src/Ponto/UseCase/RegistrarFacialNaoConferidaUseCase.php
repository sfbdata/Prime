<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\SituacaoFacialOutput;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Enum\AcaoDaTrilhaDoPonto;
use App\Ponto\Exception\CadastroFacialRecusadoException;
use App\Ponto\Repository\CadastroFacialDoPontoRepository;
use App\Ponto\Service\AcessoAoCadastroFacial;
use App\Ponto\Service\DetalheDaTrilhaDoPonto;
use App\Ponto\Service\TrilhaDoPonto;

/**
 * "Registrar sem facial" (M19.1, decisão P2): depois de {@see AcessoAoCadastroFacial::FALHAS_PARA_REGISTRAR_SEM_FACIAL}
 * falhas seguidas, a pessoa bate pelo sistema e a trilha do Ponto guarda "Facial não conferida", só com o nome.
 *
 * Quem: a própria pessoa, no escritório da sessão. Pré-condições: o módulo do ponto, a facial valendo, a autorização e as
 * falhas seguidas do cadastro (lidas no servidor, nunca do pedido). Este caso de uso só deixa o evento: a batida pelo
 * sistema é a de sempre, que o front faz em seguida. Nada de dado biométrico no evento.
 * O evento consome as falhas seguidas: elas voltam a zero no mesmo COMMIT do evento, e o próximo "Registrar sem facial"
 * só vale depois de novas falhas. As tentativas e as falhas totais ficam (medição).
 * Recusas (nada muda): sem o módulo (403), facial desligada, sem autorização e sem as falhas (422).
 */
final class RegistrarFacialNaoConferidaUseCase
{
    public function __construct(
        private readonly AcessoAoCadastroFacial $acesso,
        private readonly CadastroFacialDoPontoRepository $cadastros,
        private readonly TrilhaDoPonto $trilha,
    ) {
    }

    /** @throws CadastroFacialRecusadoException */
    public function executar(User $pessoa, Tenant $escritorio): SituacaoFacialOutput
    {
        $this->acesso->exigir($pessoa, $escritorio);

        $cadastro = $this->trilha->emTransacao(function () use ($pessoa, $escritorio): ?CadastroFacialDoPonto {
            $cadastro = $this->cadastros->daPessoaTravado($escritorio, $pessoa);
            if ($cadastro === null || !$cadastro->estaAutorizado() || !AcessoAoCadastroFacial::podeRegistrarSemFacial($cadastro->getFalhasSeguidas())) {
                return null;
            }
            $this->trilha->registrar($escritorio, $pessoa, AcaoDaTrilhaDoPonto::FacialNaoConferida->value, DetalheDaTrilhaDoPonto::doCadastroFacial($pessoa));
            $cadastro->zerarFalhasSeguidas();
            $this->cadastros->salvar($cadastro, flush: true);

            return $cadastro;
        });
        if ($cadastro === null) {
            throw CadastroFacialRecusadoException::semFalhas();
        }

        return SituacaoFacialOutput::doCadastro($cadastro);
    }
}
