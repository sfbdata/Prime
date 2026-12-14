<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\PlanoDaConferencia;
use App\MasterMed\DTO\RetratoDoMed;
use App\MasterMed\Entity\MedArtigo;
use App\MasterMed\Entity\MedChamado;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedIndicacao;
use App\MasterMed\Entity\MedUsuario;
use App\MasterMed\Enum\SecaoDaConferencia;
use App\MasterMed\Repository\MedArtigoRepository;
use App\MasterMed\Repository\MedChamadoRepository;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedIndicacaoRepository;
use App\MasterMed\Repository\MedUsuarioRepository;

/**
 * Carrega o espelho e calcula o que a conferência diária tiraria dele (spec master-med 7.2(a)): conta, usuário, chamado,
 * indicação ou artigo que o Med não devolveu sai, salvo quando o espelho recebeu fato dele DEPOIS que a seção começou a ser lida (chegou depois
 * da leitura: não mexe). Não muda nada: só monta o {@see PlanoDaConferencia} para a trava decidir.
 */
final class PlanejadorDaConferencia
{
    public function __construct(
        private readonly MedContaRepository $contas,
        private readonly MedUsuarioRepository $usuarios,
        private readonly MedChamadoRepository $chamados,
        private readonly MedIndicacaoRepository $indicacoes,
        private readonly MedArtigoRepository $artigos,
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
        $chamados = [];
        foreach ($this->chamados->todosDoProduto(AplicadorDosFatosDoMed::PRODUTO) as $chamado) {
            $chamados[$chamado->getIdNoMed()] = $chamado;
        }
        $indicacoes = [];
        foreach ($this->indicacoes->todasDoProduto(AplicadorDosFatosDoMed::PRODUTO) as $indicacao) {
            $indicacoes[$indicacao->getIdNoMed()] = $indicacao;
        }
        $artigos = [];
        foreach ($this->artigos->todosDoProduto(AplicadorDosFatosDoMed::PRODUTO) as $artigo) {
            $artigos[$artigo->getIdNoMed()] = $artigo;
        }
        $contasARemover = $this->contasARemover($retrato, $contas);
        $contasQueSaem = array_flip(array_map(static fn (MedConta $conta): int => $conta->getIdNoMed(), $contasARemover));

        return new PlanoDaConferencia(
            $contas,
            $usuarios,
            $contasARemover,
            $this->usuariosARemover($retrato, $usuarios, $contasARemover),
            $chamados,
            $indicacoes,
            $this->chamadosARemover($retrato, $chamados, $contasQueSaem),
            $this->indicacoesARemover($retrato, $indicacoes, $contasQueSaem),
            $artigos,
            $this->artigosARemover($retrato, $artigos, $contasQueSaem),
        );
    }

    /**
     * Os artigos das contas removidas saem junto, por CASCADE, e não entram nesta lista. O retrato traz todos os artigos
     * que não são rascunho: o que ele não traz já não existe no Med (ou voltou a ser rascunho).
     *
     * @param array<int, MedArtigo> $artigos
     * @param array<int, int>       $contasQueSaem idNoMed da conta => posição (só as chaves importam)
     *
     * @return list<MedArtigo>
     */
    private function artigosARemover(RetratoDoMed $retrato, array $artigos, array $contasQueSaem): array
    {
        $noRetrato = [];
        foreach ($retrato->itens(SecaoDaConferencia::Artigos) as $fato) {
            $noRetrato[$fato->inteiro('id')] = true;
        }
        $inicio = $retrato->inicio(SecaoDaConferencia::Artigos);

        return array_values(array_filter(
            $artigos,
            static fn (MedArtigo $artigo): bool => !isset($noRetrato[$artigo->getIdNoMed()])
                && !isset($contasQueSaem[$artigo->getConta()->getIdNoMed()])
                && $artigo->getInstanteDoUltimoFato() <= $inicio,
        ));
    }

    /**
     * Os chamados das contas removidas saem junto, por CASCADE, e não entram nesta lista.
     *
     * @param array<int, MedChamado> $chamados
     * @param array<int, int>        $contasQueSaem idNoMed da conta => posição (só as chaves importam)
     *
     * @return list<MedChamado>
     */
    private function chamadosARemover(RetratoDoMed $retrato, array $chamados, array $contasQueSaem): array
    {
        $noRetrato = [];
        foreach ($retrato->itens(SecaoDaConferencia::Chamados) as $fato) {
            $noRetrato[$fato->inteiro('id')] = true;
        }
        $inicio = $retrato->inicio(SecaoDaConferencia::Chamados);

        return array_values(array_filter(
            $chamados,
            static fn (MedChamado $chamado): bool => !isset($noRetrato[$chamado->getIdNoMed()])
                && !isset($contasQueSaem[$chamado->getConta()->getIdNoMed()])
                && $chamado->getInstanteDoUltimoFato() <= $inicio,
        ));
    }

    /**
     * As indicações das contas removidas saem junto, por CASCADE, e não entram nesta lista.
     *
     * @param array<int, MedIndicacao> $indicacoes
     * @param array<int, int>          $contasQueSaem idNoMed da conta => posição (só as chaves importam)
     *
     * @return list<MedIndicacao>
     */
    private function indicacoesARemover(RetratoDoMed $retrato, array $indicacoes, array $contasQueSaem): array
    {
        $noRetrato = [];
        foreach ($retrato->itens(SecaoDaConferencia::Indicacoes) as $fato) {
            $noRetrato[$fato->inteiro('id')] = true;
        }
        $inicio = $retrato->inicio(SecaoDaConferencia::Indicacoes);

        return array_values(array_filter(
            $indicacoes,
            static fn (MedIndicacao $indicacao): bool => !isset($noRetrato[$indicacao->getIdNoMed()])
                && !isset($contasQueSaem[$indicacao->getConta()->getIdNoMed()])
                && $indicacao->getInstanteDoUltimoFato() <= $inicio,
        ));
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
