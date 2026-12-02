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
 * ({@see AcessoAoCadastroFacial::oferecerNaBatida()}: quem recusou não vê). Com o template, o botão confere o rosto na
 * batida (modo `conferir`, PR 4); sem ele, leva ao aceite e à captura do cadastro (modo `cadastrar`).
 * A opção "Obrigatória" do escritório só muda o botão principal, e só para quem o botão aparece.
 *
 * A linha de situação e o "Excluir meu cadastro" das Configurações aparecem com a função valendo (Master e escritório),
 * sem olhar o motor nem o cofre: a pessoa gerencia o cadastro dela mesmo com o serviço fora do ar. Com a função
 * desligada, aparecem só para quem tem linha em `ponto_cadastro_facial` (LGPD: o cadastro que existe sempre pode ser
 * apagado); sem linha, nada da facial aparece.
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
        if (!$this->permissoes->canAccessModule($pessoa, $escritorio, 'ponto')) {
            return FacialNaTelaOutput::semFacial();
        }

        $cadastro = $this->cadastros->daPessoa($escritorio, $pessoa);
        $situacao = SituacaoFacialOutput::doCadastro($cadastro);
        if (!$this->funcoes->vale(FuncoesDoPonto::FACIAL, $escritorio)) {
            // LGPD: com a facial desligada, quem tem linha no cadastro continua vendo a situação e o "Excluir".
            return $cadastro === null ? FacialNaTelaOutput::semFacial() : FacialNaTelaOutput::soOCadastro($situacao->situacao, $situacao->desde, $cadastro->getFalhasSeguidas());
        }
        $botao = $this->motor->configurado() && $this->cofre->configurado() && AcessoAoCadastroFacial::oferecerNaBatida($cadastro);
        $obrigatoria = $botao && ($this->configuracoes->doTenant($escritorio)?->facialObrigatoria() ?? false);

        return new FacialNaTelaOutput($botao, $obrigatoria, true, $situacao->situacao, $situacao->desde, $cadastro?->getFalhasSeguidas() ?? 0, true, AcessoAoCadastroFacial::confereNaBatida($cadastro));
    }
}
