<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Ponto\DTO\AlterarOpcoesDaFacialInput;
use App\Ponto\DTO\OpcoesDaFacialOutput;
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Exception\FuncaoDoPontoRecusadaException;
use App\Ponto\Exception\OpcoesDaFacialRecusadasException;
use App\Ponto\Repository\ConfiguracaoDoPontoRepository;
use App\Ponto\Service\FuncoesDoPonto;
use Psr\Clock\ClockInterface;

/**
 * Muda as opções da facial do escritório: "Uso da facial" (obrigatória ou opcional), "Guardar foto de cada batida
 * facial" e "Guardar fotos por" (M19.1, spec facial-sem-fornecedor-m19-1, seção 4; desenho 16, aba Configurações).
 *
 * Quem: quem administra o ponto do escritório (permissão de gerir o ponto, o primário ou o Master), como o limite do
 * banco (E17) e a chave "Escritório" das funções (E7).
 * Para quê: decidir como a facial vale no escritório, dentro do que o Master liberou.
 * Pré-condições: a permissão no escritório da sessão; a facial liberada pelo Master (desligada lá, os campos ficam
 * travados, como a chave "Escritório"); os meses em 6, 12 ou 24.
 * Fluxo: confere, garante e trava a linha do escritório (o repositório a cria com os padrões se ela ainda não existe),
 * grava o que veio no pedido (o que não veio fica como está) com quem e quando e devolve o que ficou valendo. Repetir
 * o que já vale não grava mudança.
 * Recusas (nada muda, antes da transação: uma exceção dentro dela fecharia o EntityManager): sem permissão (403),
 * travada pelo Master (422) e meses fora das opções (422).
 * Auditoria: ConfiguracaoDoPonto é Auditavel; o AuditLogSubscriber grava a mudança no flush, no escritório dela. As
 * opções não entram na trilha encadeada do Ponto (D5: ficam só no `audit_log`).
 */
final class AlterarOpcoesDaFacialDoEscritorioUseCase
{
    public function __construct(
        private readonly FuncoesDoPonto $funcoes,
        private readonly ConfiguracaoDoPontoRepository $configuracoes,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(AlterarOpcoesDaFacialInput $input): OpcoesDaFacialOutput
    {
        if (!$this->funcoes->podeConfigurar($input->quem, $input->tenant)) {
            throw FuncaoDoPontoRecusadaException::semPermissao();
        }
        if (!$this->funcoes->liberadaPeloMaster(FuncoesDoPonto::FACIAL)) {
            throw FuncaoDoPontoRecusadaException::travadaPeloMaster();
        }
        if ($input->mesesDaFoto !== null && !\in_array($input->mesesDaFoto, ConfiguracaoDoPonto::MESES_DA_FOTO_FACIAL, true)) {
            throw OpcoesDaFacialRecusadasException::mesesDaFoto();
        }

        return OpcoesDaFacialOutput::daConfiguracao($this->configuracoes->emTransacao(fn (): ConfiguracaoDoPonto => $this->gravar($input)));
    }

    private function gravar(AlterarOpcoesDaFacialInput $input): ConfiguracaoDoPonto
    {
        $agora = $this->relogio->now();
        $configuracao = $this->configuracoes->garantidaETravada($input->tenant, $agora);
        $obrigatoria = $input->obrigatoria ?? $configuracao->facialObrigatoria();
        $foto = $input->guardaFoto ?? $configuracao->guardaFotoFacial();
        $meses = $input->mesesDaFoto ?? $configuracao->mesesDaFotoFacial();
        if ($obrigatoria === $configuracao->facialObrigatoria() && $foto === $configuracao->guardaFotoFacial() && $meses === $configuracao->mesesDaFotoFacial()) {
            return $configuracao;
        }

        $configuracao->definirOpcoesDaFacial($obrigatoria, $foto, $meses, $input->quem, $agora);
        $this->configuracoes->salvar($configuracao, flush: true);

        return $configuracao;
    }
}
