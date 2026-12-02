<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\FacialDaBatida;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Enum\AcaoDaTrilhaDoPonto;
use App\Ponto\Exception\CadastroFacialRecusadoException;
use App\Ponto\Repository\CadastroFacialDoPontoRepository;
use App\Ponto\Service\AcessoAoCadastroFacial;
use App\Ponto\Service\DetalheDaTrilhaDoPonto;
use App\Ponto\Service\TrilhaDoPonto;

/**
 * O evento "Facial não conferida" LIGADO à batida que entrou sem a facial (M19.1, decisão P2; PR 4): roda dentro da
 * transação da batida, que já tem o id, e deixa na trilha o nome, o `registro_id` e o motivo. Nada de dado biométrico.
 *
 * Quem: a própria pessoa, no escritório da sessão, ao bater ponto. Os motivos ({@see FacialDaBatida}):
 * - `falhas` ("Registrar sem facial"): só com a autorização e as falhas seguidas do cadastro travado (lidas no servidor,
 *   nunca do pedido); o evento as consome (voltam a zero no mesmo COMMIT). Sem elas, recusa (`sem_falhas`) e a
 *   transação inteira, batida junto, é desfeita. As tentativas e as falhas totais ficam (medição).
 * - `sem_camera`, `recusa`, `sem_internet` e `indisponivel`: o evento entra quando a pessoa autorizou a facial; sem
 *   cadastro ou com a recusa, a facial não se aplica a ela e a batida é a de sempre, sem evento.
 * Com a facial desligada (Master ou escritório), nada se aplica: a batida é a de sempre e nada é recusado.
 *
 * Devolve se o evento foi gravado.
 */
final class RegistrarFacialNaoConferidaUseCase
{
    public function __construct(
        private readonly AcessoAoCadastroFacial $acesso,
        private readonly CadastroFacialDoPontoRepository $cadastros,
        private readonly TrilhaDoPonto $trilha,
    ) {
    }

    /** @throws CadastroFacialRecusadoException `sem_falhas`: o "Registrar sem facial" sem as falhas seguidas */
    public function executar(User $pessoa, Tenant $escritorio, int $registroId, string $motivo): bool
    {
        if (!$this->acesso->vale($pessoa, $escritorio)) {
            return false;
        }

        return $this->trilha->emTransacao(function () use ($pessoa, $escritorio, $registroId, $motivo): bool {
            $cadastro = $this->cadastros->daPessoaTravado($escritorio, $pessoa);
            if (!$this->aplica($cadastro, $motivo)) {
                return false;
            }
            $this->trilha->registrar($escritorio, $pessoa, AcaoDaTrilhaDoPonto::FacialNaoConferida->value, DetalheDaTrilhaDoPonto::doCadastroFacial($pessoa) + ['registro_id' => $registroId, 'motivo' => $motivo]);
            if ($motivo === FacialDaBatida::MOTIVO_FALHAS && $cadastro !== null) {
                $cadastro->zerarFalhasSeguidas();
                $this->cadastros->salvar($cadastro, flush: true);
            }

            return true;
        });
    }

    /** @throws CadastroFacialRecusadoException */
    private function aplica(?CadastroFacialDoPonto $cadastro, string $motivo): bool
    {
        $autorizado = $cadastro !== null && $cadastro->estaAutorizado();
        if ($motivo === FacialDaBatida::MOTIVO_FALHAS && (!$autorizado || !AcessoAoCadastroFacial::podeRegistrarSemFacial($cadastro->getFalhasSeguidas()))) {
            throw CadastroFacialRecusadoException::semFalhas();
        }

        return $autorizado;
    }
}
