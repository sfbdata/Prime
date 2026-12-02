<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\SituacaoFacialOutput;
use App\Ponto\Exception\CadastroFacialRecusadoException;
use App\Ponto\Repository\CadastroFacialDoPontoRepository;
use App\Ponto\Service\AcessoAoCadastroFacial;

/**
 * "Registrar sem facial" vale agora? (M19.1, decisão P2; PR 4). Só leitura: a tela pergunta antes de bater com
 * `semFacial: {motivo: 'falhas'}`, e a batida confere de novo, com o cadastro travado, ao gravar o evento ligado a ela
 * ({@see RegistrarFacialNaoConferidaUseCase}). Nada grava aqui.
 *
 * Quem: a própria pessoa, no escritório da sessão. Vale com o módulo do ponto, a facial valendo, a autorização e as
 * falhas seguidas do cadastro (lidas no servidor, nunca do pedido).
 * Recusas: sem o módulo (403), facial desligada, sem autorização e sem as falhas (422).
 */
final class ConferirRegistroSemFacialUseCase
{
    public function __construct(
        private readonly AcessoAoCadastroFacial $acesso,
        private readonly CadastroFacialDoPontoRepository $cadastros,
    ) {
    }

    /** @throws CadastroFacialRecusadoException */
    public function executar(User $pessoa, Tenant $escritorio): SituacaoFacialOutput
    {
        $this->acesso->exigir($pessoa, $escritorio);
        $cadastro = $this->cadastros->daPessoa($escritorio, $pessoa);
        if ($cadastro === null || !$cadastro->estaAutorizado() || !AcessoAoCadastroFacial::podeRegistrarSemFacial($cadastro->getFalhasSeguidas())) {
            throw CadastroFacialRecusadoException::semFalhas();
        }

        return SituacaoFacialOutput::doCadastro($cadastro);
    }
}
