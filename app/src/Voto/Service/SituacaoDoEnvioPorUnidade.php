<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Voto\DTO\SituacaoDoEnvioDoLink;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\EstadoDaAssembleia;
use App\Voto\Enum\EstadoDoEnvioDoLink;
use App\Voto\Enum\MotivoDaFalhaDoEnvio;
use App\Voto\UseCase\ObterAndamentoDoEnvioDeLinksUseCase;
use Psr\Clock\ClockInterface;

/**
 * A situação do e-mail com o link de cada unidade apta da assembleia publicada, lida do {@see HistoricoDoEnvioDeLinks}:
 *  - saiu: a marca da própria unidade (`link_enviado_em`) é o fato; o histórico só diz se foi a primeira vez ou um reenvio;
 *  - na fila: a unidade está numa rodada ("enviar a todos" ou "reenviar só as falhas") e a fila ainda não deu o resultado
 *    final dela. As rodadas antigas não guardavam quais unidades levavam: nelas a unidade aparece como "ainda não enviado";
 *  - falhou: a última tentativa não deu certo e ninguém vai tentar de novo sozinho.
 * Link novo ou e-mail trocado recomeça a conta: o que houve antes foi para outro link ou outro endereço.
 */
final class SituacaoDoEnvioPorUnidade
{
    private const FINAIS_DA_FILA = [
        HistoricoDoEnvioDeLinks::ENVIADO, HistoricoDoEnvioDeLinks::DESISTIU, HistoricoDoEnvioDeLinks::RECUSADO, HistoricoDoEnvioDeLinks::IGNORADA,
    ];

    private const FALHAS = [HistoricoDoEnvioDeLinks::FALHOU, HistoricoDoEnvioDeLinks::DESISTIU, HistoricoDoEnvioDeLinks::RECUSADO];

    public function __construct(
        private readonly HistoricoDoEnvioDeLinks $historico,
        private readonly ClockInterface $relogio,
    ) {
    }

    /**
     * @param list<UnidadeDaAssembleia> $unidades da assembleia
     *
     * @return array<int, SituacaoDoEnvioDoLink> por id da unidade; a inapta (não recebe link) e o rascunho ficam de fora
     */
    public function daAssembleia(Assembleia $assembleia, array $unidades): array
    {
        $aptas = array_values(array_filter($unidades, static fn (UnidadeDaAssembleia $u): bool => $u->isApta()));
        if (EstadoDaAssembleia::Publicada !== $assembleia->getEstado() || [] === $aptas) {
            return [];
        }
        $tenantId = (int) $assembleia->getTenant()->getId();
        // A rodada mais recente de cada unidade (a lista vem da mais antiga para a mais nova).
        $rodadaDaUnidade = [];
        foreach ($this->historico->rodadas($tenantId, (int) $assembleia->getId()) as $rodada) {
            foreach ($rodada['unidades'] as $id) {
                $rodadaDaUnidade[$id] = $rodada;
            }
        }
        $porUnidade = [];
        $ultimaDaFila = null;
        foreach ($this->historico->linhasDasUnidades($tenantId, array_map(static fn (UnidadeDaAssembleia $u): string => (string) $u->getId(), $aptas)) as $linha) {
            $porUnidade[$linha['unidade']][] = $linha;
            if (HistoricoDoEnvioDeLinks::MODO_TODOS === $linha['modo'] && (null === $ultimaDaFila || $linha['quando'] > $ultimaDaFila)) {
                $ultimaDaFila = $linha['quando'];
            }
        }
        $limite = $this->relogio->now()->modify('-' . ObterAndamentoDoEnvioDeLinksUseCase::SEGUNDOS_SEM_RESULTADO . ' seconds');
        $situacoes = [];
        foreach ($aptas as $unidade) {
            $id = (int) $unidade->getId();
            $situacoes[$id] = $this->situacao($unidade, $porUnidade[$id] ?? [], $rodadaDaUnidade[$id] ?? null, $ultimaDaFila, $limite);
        }

        return $situacoes;
    }

    /**
     * @param list<array{unidade: int, id: int, modo: string, resultado: string, motivo: MotivoDaFalhaDoEnvio|null, quando: \DateTimeImmutable}> $linhas da mais antiga para a mais nova
     * @param array{marco: int, quando: \DateTimeImmutable, unidades: list<int>}|null                                                            $rodada
     */
    private function situacao(UnidadeDaAssembleia $unidade, array $linhas, ?array $rodada, ?\DateTimeImmutable $ultimaDaFila, \DateTimeImmutable $limite): SituacaoDoEnvioDoLink
    {
        ['enviados' => $enviados, 'falha' => $falha, 'fimDaFila' => $fimDaFila] = $this->resumir($linhas);
        $falhouEm = $falha['quando'] ?? null;
        $motivo = $falha['motivo'] ?? null;

        if (null !== $unidade->getLinkEnviadoEm()) {
            return new SituacaoDoEnvioDoLink($enviados > 1 ? EstadoDoEnvioDoLink::Reenviado : EstadoDoEnvioDoLink::Enviado, $falhouEm, $motivo);
        }
        if ('' === trim((string) $unidade->getEmail())) {
            return new SituacaoDoEnvioDoLink(EstadoDoEnvioDoLink::SemEmail);
        }
        if (null !== $rodada && $fimDaFila < $rodada['marco']) {
            if (max($rodada['quando'], $ultimaDaFila ?? $rodada['quando']) < $limite) {
                return new SituacaoDoEnvioDoLink(EstadoDoEnvioDoLink::FilaParada);
            }
            // Só conta a falha da fila nesta rodada. A de antes já foi para a fila de novo; a de um "Reenviar" no meio foi
            // avisada na hora a quem clicou, e a mensagem da fila ainda vai sair.
            if (null !== $falha && $falha['id'] > $rodada['marco'] && HistoricoDoEnvioDeLinks::MODO_TODOS === $falha['modo']) {
                return new SituacaoDoEnvioDoLink(EstadoDoEnvioDoLink::TentandoDeNovo, $falhouEm, $motivo);
            }

            return new SituacaoDoEnvioDoLink(EstadoDoEnvioDoLink::NaFila);
        }

        return null === $falha
            ? new SituacaoDoEnvioDoLink(EstadoDoEnvioDoLink::NaoEnviado)
            : new SituacaoDoEnvioDoLink(EstadoDoEnvioDoLink::Falhou, $falhouEm, $motivo);
    }

    /**
     * O que as linhas de uma unidade dizem sobre o link e o e-mail ATUAIS: quantas vezes saiu, a última falha ainda não
     * resolvida (com motivo) e a última linha em que a fila deu a unidade por encerrada.
     *
     * @param list<array{unidade: int, id: int, modo: string, resultado: string, motivo: MotivoDaFalhaDoEnvio|null, quando: \DateTimeImmutable}> $linhas
     *
     * @return array{enviados: int, falha: array{id: int, modo: string, motivo: MotivoDaFalhaDoEnvio, quando: \DateTimeImmutable}|null, fimDaFila: int}
     */
    private function resumir(array $linhas): array
    {
        $enviados = 0;
        $falha = null;
        $fimDaFila = 0;
        foreach ($linhas as $linha) {
            if (HistoricoDoEnvioDeLinks::MODO_TODOS === $linha['modo'] && \in_array($linha['resultado'], self::FINAIS_DA_FILA, true)) {
                $fimDaFila = $linha['id'];
            }
            if (\in_array($linha['resultado'], self::FALHAS, true)) {
                // `desistiu` não traz motivo: vale o da tentativa que falhou antes dele. Linha antiga também pode não trazer.
                $motivo = $linha['motivo'] ?? $falha['motivo']
                    ?? (HistoricoDoEnvioDeLinks::RECUSADO === $linha['resultado'] ? MotivoDaFalhaDoEnvio::EnderecoInvalido : MotivoDaFalhaDoEnvio::Outro);
                $falha = ['id' => $linha['id'], 'modo' => $linha['modo'], 'motivo' => $motivo, 'quando' => $linha['quando']];
            } elseif (HistoricoDoEnvioDeLinks::ENVIADO === $linha['resultado']) {
                ++$enviados;
                $falha = null;
            } elseif (HistoricoDoEnvioDeLinks::IGNORADA !== $linha['resultado']) {
                // Link novo ou e-mail trocado: recomeça.
                $enviados = 0;
                $falha = null;
            }
        }

        return ['enviados' => $enviados, 'falha' => $falha, 'fimDaFila' => $fimDaFila];
    }
}
