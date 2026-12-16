<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Tenant\Tenant;
use App\Voto\DTO\InclusaoDepoisDaAbertura;
use App\Voto\DTO\OcorrenciaNaUnidade;
use App\Voto\DTO\SituacaoDoEnvioDoLink;
use App\Voto\DTO\UnidadeNaLista;
use App\Voto\DTO\UnidadesDaAssembleia;
use App\Voto\Entity\OcorrenciaDaUnidade;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\OcorrenciaDaUnidadeRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\LeituraDaAssembleia;
use App\Voto\Service\SomaDasFracoes;
use App\Voto\Service\SituacaoDoEnvioPorUnidade;
use App\Voto\Service\TokenDaUnidade;

/**
 * A tela "Unidades e links": a lista por bloco e unidade, cada uma com o token do link recalculado da semente (para
 * "Copiar link" e "Copiar mensagem"), e o "faltam N" do envio por e-mail.
 */
final class ObterUnidadesDaAssembleiaUseCase
{
    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly UnidadeDaAssembleiaRepository $unidades,
        private readonly LeituraDaAssembleia $leitura,
        private readonly TokenDaUnidade $tokens,
        private readonly OcorrenciaDaUnidadeRepository $ocorrencias,
        private readonly SituacaoDoEnvioPorUnidade $situacoes,
    ) {
    }

    public function executar(Tenant $tenant, int $assembleiaId): UnidadesDaAssembleia
    {
        $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant)
            ?? throw new AssembleiaNaoEncontradaException();

        $soma = PesoDoVoto::Fracao === $assembleia->getPeso() ? $this->unidades->somarFracoes($assembleia) : null;

        $ultimas = $this->ocorrencias->ultimaPorUnidade($assembleia);
        $cpfs = $this->unidades->contarAptasPorCpf($assembleia);
        $unidades = $this->unidades->listarDaAssembleia($assembleia);
        $envios = $this->situacoes->daAssembleia($assembleia, $unidades);

        return new UnidadesDaAssembleia(
            assembleia: $this->leitura->montarComAvisoDeCorrecao($assembleia),
            unidades: array_map(fn (UnidadeDaAssembleia $u): UnidadeNaLista => $this->naLista($u, $ultimas[(int) $u->getId()] ?? null, $envios[(int) $u->getId()] ?? null), $unidades),
            faltamEnvio: $this->unidades->contarParaEnvioDoLink($assembleia),
            somaDasFracoes: $soma,
            somaForaDoEsperado: null !== $soma && SomaDasFracoes::foraDoEsperado($soma),
            hashDaLista: $assembleia->getHashDaLista(),
            alteracoesDoConselho: $this->ocorrencias->contarAlteracoesDepoisDaTrava($assembleia),
            aceitaOcorrencia: !$assembleia->acabou(),
            aptasSemCpf: $cpfs['com'] > 0 ? $cpfs['sem'] : 0,
            aceitaInclusao: $assembleia->aceitaInclusao(),
            inclusaoPedeCpf: $this->unidades->portalPedeCpf($assembleia),
            inclusoes: array_map(static fn (UnidadeDaAssembleia $u): InclusaoDepoisDaAbertura => InclusaoDepoisDaAbertura::deUnidade($u, $u->getIdentificacao()), $assembleia->inclusoesDepoisDaAbertura()),
        );
    }

    private function naLista(UnidadeDaAssembleia $unidade, ?OcorrenciaDaUnidade $ocorrencia, ?SituacaoDoEnvioDoLink $envio): UnidadeNaLista
    {
        return new UnidadeNaLista(
            id: (int) $unidade->getId(),
            identificacao: $unidade->getIdentificacao(),
            bloco: $unidade->getBloco(),
            situacao: $unidade->getSituacao(),
            apta: $unidade->isApta(),
            fracao: $unidade->getFracao(),
            responsavel: $unidade->getResponsavel(),
            email: $unidade->getEmail(),
            telefone: $unidade->getTelefone(),
            cpf: $unidade->getCpf(),
            corrigir: $unidade->getMarcaCorrigir(),
            token: $this->tokens->token($unidade->getSemente()),
            linkEnviadoEm: $unidade->getLinkEnviadoEm(),
            incluidaEm: $unidade->getIncluidaEm(),
            versaoDaLista: $unidade->getVersaoDaLista(),
            ocorrencia: null === $ocorrencia ? null : new OcorrenciaNaUnidade(
                $ocorrencia->getTexto(),
                $ocorrencia->getRegistradaEm(),
                $ocorrencia->getRegistradaPorNome(),
                $ocorrencia->getAvaliacao(),
                $ocorrencia->getDecididaEm(),
                $ocorrencia->getDecididaPorNome(),
                $ocorrencia->getJustificativa(),
            ),
            envio: $envio,
        );
    }
}
