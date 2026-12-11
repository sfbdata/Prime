<?php

declare(strict_types=1);

namespace App\MasterMed\UseCase;

use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Repository\MedOrdemRepository;
use App\MasterMed\Service\ConexaoComOMed;
use App\MasterMed\Service\EnviadorDeOrdensAoMed;
use App\MasterMed\Service\EsperaDoReenvioDaOrdem;
use App\MasterMed\Service\InstanteDoMed;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Uma volta do reenvio e da expiração das ordens do Master ao Med (spec master-med 7.2(b)).
 *
 * Quem dispara: a tarefa agendada, a cada 60 s ({@see \App\MasterMed\MessageHandler\ProcessarOrdensDoMedHandler}, que
 * garante uma volta por vez).
 * Objetivo: que nenhuma ordem fique esquecida: a que o Med não recebeu vai de novo, com espera crescente; a que passou
 * do prazo sem resposta encerra como expirada.
 * Fluxo principal: (1) as ordens abertas com o prazo vencido passam a expiradas, gravadas no escopo de plataforma;
 * (2) com a conexão configurada, as pendentes com a próxima tentativa vencida vão ao {@see EnviadorDeOrdensAoMed}, uma
 * por vez, até {@see self::POR_VOLTA}.
 * Fluxos alternativos: sem conexão configurada, só expira; Med sem resposta (fora do ar), a volta para ali e as demais
 * esperam a próxima; depois de {@see self::ORCAMENTO_EM_SEGUNDOS} s de volta, também para. Erro inesperado numa ordem
 * não para as outras: vai ao log (só o id e a classe do erro) e a ordem ganha nova tentativa com espera; com o
 * EntityManager fechado, a volta termina.
 * Pós-condições: ordem confirmada, recusada ou expirada nunca é reenviada; o mesmo id e o mesmo corpo em todo reenvio.
 */
final class ProcessarOrdensDoMedUseCase
{
    public const POR_VOLTA = 50;

    /** O tempo de uma volta: passou disso, as ordens que faltam ficam para a próxima (a volta é a cada 60 s). */
    public const ORCAMENTO_EM_SEGUNDOS = 60;

    public function __construct(
        private readonly MedOrdemRepository $ordens,
        private readonly ConexaoComOMed $conexao,
        private readonly EnviadorDeOrdensAoMed $enviador,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $relogio,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function executar(): void
    {
        $agora = InstanteDoMed::noFusoDoSistema($this->relogio->now());
        $this->expirarAsVencidas($this->ordens->abertasVencidas($agora, self::POR_VOLTA));
        if (!$this->conexao->configurada()) {
            return;
        }
        $fim = $agora->getTimestamp() + self::ORCAMENTO_EM_SEGUNDOS;
        foreach ($this->ordens->pendentesParaReenviar($agora, self::POR_VOLTA) as $ordem) {
            if ($this->relogio->now()->getTimestamp() >= $fim || !$this->enviarUma($ordem)) {
                return;
            }
        }
    }

    /** Manda uma ordem; falso quando a volta tem de parar (Med sem resposta ou EntityManager fechado). */
    private function enviarUma(MedOrdem $ordem): bool
    {
        try {
            return $this->enviador->enviar($ordem);
        } catch (\Throwable $falha) {
            $this->registrarFalha($ordem, $falha);

            return $this->em->isOpen() && $this->adiarDepoisDoErro($ordem);
        }
    }

    /** Nova tentativa com a espera normal; falso quando nem isso grava e o EntityManager fechou. */
    private function adiarDepoisDoErro(MedOrdem $ordem): bool
    {
        $agora = InstanteDoMed::noFusoDoSistema($this->relogio->now());
        $espera = EsperaDoReenvioDaOrdem::segundos($ordem->getTentativas() + 1);
        try {
            $this->escopoDePlataforma->executar(function () use ($ordem, $agora, $espera): void {
                $ordem->agendarNovaTentativa($agora->modify(\sprintf('+%d seconds', $espera)));
                $this->em->flush();
            });
        } catch (\Throwable $falha) {
            $this->registrarFalha($ordem, $falha);

            return $this->em->isOpen();
        }

        return true;
    }

    /** Só o identificador da ordem e a classe do erro: nunca a mensagem, que pode levar dado da ordem. */
    private function registrarFalha(MedOrdem $ordem, \Throwable $falha): void
    {
        $this->logger->error('med_api.envio_da_ordem_falhou', ['idDaOrdem' => $ordem->getIdDaOrdem(), 'erro' => $falha::class]);
    }

    /** @param list<MedOrdem> $vencidas */
    private function expirarAsVencidas(array $vencidas): void
    {
        if ($vencidas === []) {
            return;
        }
        $this->escopoDePlataforma->executar(function () use ($vencidas): void {
            foreach ($vencidas as $ordem) {
                $ordem->expirar();
            }
            $this->em->flush();
        });
    }
}
