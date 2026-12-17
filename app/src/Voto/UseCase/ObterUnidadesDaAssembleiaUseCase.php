<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\DTO\InclusaoDepoisDaAbertura;
use App\Voto\DTO\OcorrenciaNaUnidade;
use App\Voto\DTO\SituacaoDoEnvioDoLink;
use App\Voto\DTO\UnidadeNaLista;
use App\Voto\DTO\UnidadesDaAssembleia;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\OcorrenciaDaUnidade;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\OcorrenciaDaUnidadeRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\AcessoAAssembleia;
use App\Voto\Service\LeituraDaAssembleia;
use App\Voto\Service\SomaDasFracoes;
use App\Voto\Service\SituacaoDoEnvioPorUnidade;
use App\Voto\Service\TokenDaUnidade;

/**
 * A tela "Unidades e links": a lista por bloco e unidade, cada uma com o token do link recalculado da semente (para
 * "Copiar link" e "Copiar mensagem"), e o "faltam N" do envio por e-mail. Quem abriu o link
 * aparece para a equipe; quem está presente, só para quem vê a relação de votantes (spec voto-presenca-1612, seção 10).
 * Com uma votação escolhida, a lista e os números dela trazem só as unidades que podem votar nela.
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
        private readonly AcessoAAssembleia $acesso,
    ) {
    }

    public function executar(Tenant $tenant, int $assembleiaId, ?User $ator = null, ?int $pautaId = null): UnidadesDaAssembleia
    {
        $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant)
            ?? throw new AssembleiaNaoEncontradaException();

        $soma = PesoDoVoto::Fracao === $assembleia->getPeso() ? $this->unidades->somarFracoes($assembleia) : null;

        $ultimas = $this->ocorrencias->ultimaPorUnidade($assembleia);
        $cpfs = $this->unidades->contarAptasPorCpf($assembleia);
        $unidades = $this->unidades->listarDaAssembleia($assembleia);
        $envios = $this->situacoes->daAssembleia($assembleia, $unidades);
        $presentes = $this->idsDosPresentes($assembleia, $ator);
        $pauta = null === $pautaId ? null : $this->pautaDaAssembleia($assembleia, $pautaId);
        $naTela = null === $pauta ? $unidades : array_values(array_filter($unidades, $pauta->aceitaUnidade(...)));
        $listar = fn (UnidadeDaAssembleia $u): UnidadeNaLista => $this->naLista($u, $ultimas[(int) $u->getId()] ?? null, $envios[(int) $u->getId()] ?? null, isset($presentes[(int) $u->getId()]));

        return new UnidadesDaAssembleia(
            assembleia: $this->leitura->montarComAvisoDeCorrecao($assembleia),
            unidades: array_map($listar, $unidades),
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
            abriramOLink: \count(array_filter($naTela, static fn (UnidadeDaAssembleia $u): bool => null !== $u->getLinkAbertoEm())),
            presentes: null === $presentes ? null : \count(array_filter($naTela, static fn (UnidadeDaAssembleia $u): bool => isset($presentes[(int) $u->getId()]))),
            votacaoId: $pauta?->getId(),
            votacaoTitulo: $pauta?->getTitulo(),
            unidadesDaVotacao: null === $pauta ? null : array_map($listar, $naTela),
        );
    }

    /** A votação que abriu a lista de aptos ("Lista de aptos desta votação"); de outra assembleia é não encontrada. */
    private function pautaDaAssembleia(Assembleia $assembleia, int $pautaId): PautaDaAssembleia
    {
        foreach ($assembleia->getPautas() as $pauta) {
            if ($pauta->getId() === $pautaId) {
                return $pauta;
            }
        }

        throw new AssembleiaNaoEncontradaException();
    }

    /** @return array<int, true>|null por id da unidade; null quando a pessoa não vê a relação de votantes ou o cenário não tem lista */
    private function idsDosPresentes(Assembleia $assembleia, ?User $ator): ?array
    {
        if (null === $ator || !$assembleia->getCenario()->temListaDeVotantes() || !$this->acesso->podeVerRelacao($ator, $assembleia)) {
            return null;
        }

        return array_fill_keys(array_map(static fn (UnidadeDaAssembleia $u): int => (int) $u->getId(), $this->unidades->listarPresentes($assembleia)), true);
    }

    private function naLista(UnidadeDaAssembleia $unidade, ?OcorrenciaDaUnidade $ocorrencia, ?SituacaoDoEnvioDoLink $envio, bool $presente): UnidadeNaLista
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
            linkAbertoEm: $unidade->getLinkAbertoEm(),
            presente: $presente,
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
