<?php

declare(strict_types=1);

namespace App\MasterMed\MessageHandler;

use App\MasterMed\Message\ProcessarOrdensDoMed;
use App\MasterMed\UseCase\ConcederRecompensasDoMedUseCase;
use App\MasterMed\UseCase\ProcessarOrdensDoMedUseCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Uma volta do reenvio e da expiração das ordens ao Med. Quem a dispara, a cada minuto, é o schedule `cadeias`
 * ({@see \App\MasterMed\Scheduler\CadeiasDoMasterMed}); o handler não se reagenda. Uma volta por vez entre contêineres:
 * a trava `master-med-ordens` fica no banco (`lock.med_ordens.factory`, config/packages/master_med.yaml); a volta que
 * não a pega (outra ainda rodando, dois workers) não faz nada. Antes do reenvio, concede as recompensas de indicação que
 * as contas já merecem ({@see ConcederRecompensasDoMedUseCase}).
 */
#[AsMessageHandler]
final class ProcessarOrdensDoMedHandler
{
    public const TRAVA = 'master-med-ordens';

    /** Folga sobre o pior caso de uma volta (50 ordens com o teto de 15 s cada); a trava é solta no fim. */
    public const VIDA_DA_TRAVA = 900.0;

    public function __construct(
        #[Autowire(service: 'lock.med_ordens.factory')]
        private readonly LockFactory $travas,
        private readonly ProcessarOrdensDoMedUseCase $processar,
        /** As recompensas de indicação saem antes do reenvio; nulo só onde elas não importam (testes). */
        private readonly ?ConcederRecompensasDoMedUseCase $recompensas = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(ProcessarOrdensDoMed $mensagem): void
    {
        $trava = $this->travas->createLock(self::TRAVA, self::VIDA_DA_TRAVA);
        if (!$trava->acquire(false)) {
            return;
        }
        try {
            $this->concederRecompensas();
            $this->processar->executar();
        } finally {
            $trava->release();
        }
    }

    /** Antes do reenvio, para que a ordem da recompensa nova já entre na volta. Falha aqui não impede o reenvio das outras. */
    private function concederRecompensas(): void
    {
        try {
            $this->recompensas?->executar();
        } catch (\Throwable $falha) {
            $this->logger?->error('med_api.recompensas_falharam', ['erro' => $falha::class]);
        }
    }
}
