<?php

declare(strict_types=1);

namespace App\Ponto\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\FacialNaTelaOutput;
use App\Ponto\DTO\SituacaoFacialOutput;
use App\Ponto\Facial\CofreDoTemplateFacial;
use App\Ponto\Facial\MotorFacial;
use App\Ponto\Repository\CadastroFacialDoPontoRepository;
use App\Ponto\Repository\ConfiguracaoDoPontoRepository;
use App\Service\PermissionChecker;

/**
 * Quando a facial aparece para a pessoa na tela do Ponto (M19.1, spec facial-sem-fornecedor-m19-1, seção 5). Só leitura,
 * sempre da PRÓPRIA pessoa no escritório da sessão.
 *
 * O botão aparece quando TODAS valem: o módulo do ponto, a chave Master `ponto-facial` E a função no escritório
 * ({@see FuncoesDoPonto::vale()}), o motor configurado, a chave do cofre presente e o estado da pessoa pede o botão
 * ({@see AcessoAoCadastroFacial::oferecerNaBatida()}: quem recusou não vê, e no PR 3 quem já tem template também não).
 * A opção "Obrigatória" do escritório só muda o botão principal, e só para quem o botão aparece.
 *
 * A linha de situação e o "Excluir meu cadastro" das Configurações dependem só de a função valer (Master e escritório),
 * não do motor nem do cofre: a pessoa gerencia o cadastro dela mesmo com o serviço fora do ar.
 */
final class FacialNaTelaDoPonto
{
    public function __construct(
        private readonly PermissionChecker $permissoes,
        private readonly FuncoesDoPonto $funcoes,
        private readonly MotorFacial $motor,
        private readonly CofreDoTemplateFacial $cofre,
        private readonly CadastroFacialDoPontoRepository $cadastros,
        private readonly ConfiguracaoDoPontoRepository $configuracoes,
    ) {
    }

    public function daPessoa(User $pessoa, Tenant $escritorio): FacialNaTelaOutput
    {
        if (!$this->permissoes->canAccessModule($pessoa, $escritorio, 'ponto') || !$this->funcoes->vale(FuncoesDoPonto::FACIAL, $escritorio)) {
            return FacialNaTelaOutput::semFacial();
        }

        $cadastro = $this->cadastros->daPessoa($escritorio, $pessoa);
        $situacao = SituacaoFacialOutput::doCadastro($cadastro);
        $botao = $this->motor->configurado() && $this->cofre->configurado() && AcessoAoCadastroFacial::oferecerNaBatida($cadastro);
        $obrigatoria = $botao && ($this->configuracoes->doTenant($escritorio)?->facialObrigatoria() ?? false);

        return new FacialNaTelaOutput($botao, $obrigatoria, true, $situacao->situacao, $situacao->desde, $cadastro?->getFalhasSeguidas() ?? 0);
    }
}
