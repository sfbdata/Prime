<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Ponto\DTO\DecisaoFacialInput;
use App\Ponto\DTO\SituacaoFacialOutput;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Enum\AcaoDaTrilhaDoPonto;
use App\Ponto\Repository\CadastroFacialDoPontoRepository;
use App\Ponto\Service\AcessoAoCadastroFacial;
use App\Ponto\Service\DetalheDaTrilhaDoPonto;
use App\Ponto\Service\TrilhaDoPonto;
use Psr\Clock\ClockInterface;

/**
 * A pessoa autoriza o reconhecimento facial no ponto: "Continuar" com a caixa "Li e autorizo..." marcada na janela
 * "Cadastro facial" (M19.1, spec facial-sem-fornecedor-m19-1, seção 4; desenho 16 L812).
 *
 * Quem: a própria pessoa, no escritório da sessão (nunca outra pessoa, nunca outro escritório).
 * Para quê: liberar a primeira passagem pela câmera, que cria o template.
 * Pré-condições: o módulo do ponto no escritório e a facial valendo nele (Master e escritório).
 * Fluxo: trava o cadastro da pessoa, grava a autorização com a versão do texto, o IP e o navegador (uma recusa que
 * havia é substituída; o template de uma autorização anterior fica) e registra "Facial autorizada" na trilha do Ponto,
 * no mesmo COMMIT. Autorizar de novo com o mesmo texto não muda nada nem repete o evento.
 * Recusas (antes de abrir a transação, nada muda): sem o módulo (403) e facial desligada (422).
 */
final class AutorizarFacialUseCase
{
    public function __construct(
        private readonly AcessoAoCadastroFacial $acesso,
        private readonly CadastroFacialDoPontoRepository $cadastros,
        private readonly TrilhaDoPonto $trilha,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(DecisaoFacialInput $input): SituacaoFacialOutput
    {
        $this->acesso->exigir($input->pessoa, $input->escritorio);
        $cadastro = $this->trilha->emTransacao(fn (): CadastroFacialDoPonto => $this->gravar($input));

        return SituacaoFacialOutput::doCadastro($cadastro);
    }

    private function gravar(DecisaoFacialInput $input): CadastroFacialDoPonto
    {
        $cadastro = $this->cadastros->daPessoaTravado($input->escritorio, $input->pessoa);
        if ($cadastro !== null && $cadastro->estaAutorizado() && $cadastro->getVersaoTextoAceite() === CadastroFacialDoPonto::VERSAO_DO_TEXTO) {
            return $cadastro;
        }

        $agora = $this->relogio->now();
        if ($cadastro === null) {
            $cadastro = CadastroFacialDoPonto::autorizado($input->escritorio, $input->pessoa, CadastroFacialDoPonto::VERSAO_DO_TEXTO, $input->ip, $input->navegador, $agora);
        } else {
            $cadastro->autorizar(CadastroFacialDoPonto::VERSAO_DO_TEXTO, $input->ip, $input->navegador, $agora);
        }
        $this->cadastros->salvar($cadastro, flush: true);
        $this->trilha->registrar($input->escritorio, $input->pessoa, AcaoDaTrilhaDoPonto::FacialAutorizada->value, DetalheDaTrilhaDoPonto::doCadastroFacial($input->pessoa));

        return $cadastro;
    }
}
