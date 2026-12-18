<?php

declare(strict_types=1);

namespace App\Whatsapp\Envio;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\CampanhaDoWhatsapp;
use App\Whatsapp\Message\EnviarDestinoDaCampanha;
use App\Whatsapp\Message\IniciarCampanhaDoWhatsapp;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\Repository\DestinoDaCampanhaRepository;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Põe a campanha na fila `whatsapp` (spec §3.2 e §9 O6): cada contato vira uma mensagem com espera crescente
 * ({@see RITMO_MS} por posição, molde do envio de links do Voto), para a fila andar devagar e o worker ter vez para os
 * avisos da Meta. A cota de 24 horas não é calculada aqui: o worker confere na hora e devolve à fila quem passou.
 *
 * O agendamento também é uma mensagem com espera até a hora marcada; fora do horário de atendimento do escritório,
 * a espera vai até a próxima abertura.
 */
final readonly class FilaDaCampanha
{
    /** O intervalo entre um envio e o seguinte (o desenho 22 anda entre 1,5 e 5 segundos). */
    public const RITMO_MS = 3000;

    /** Quanto o contato espera para tentar de novo quando a cota de 24 horas está cheia. */
    public const ESPERA_DA_COTA_MS = 15 * 60 * 1000;

    /** Quanto a agendada espera quando outra campanha do escritório ainda está na fila. */
    public const ESPERA_DA_OUTRA_MS = 5 * 60 * 1000;

    /** O passo da procura pela próxima abertura do horário de atendimento, e o teto (8 dias). */
    private const PASSO_DO_HORARIO = '+15 minutes';
    private const PASSOS_NO_MAXIMO = 8 * 24 * 4;

    public function __construct(
        private MessageBusInterface $bus,
        private DestinoDaCampanhaRepository $destinos,
        private ConfiguracaoDoWhatsappRepository $configuracoes,
    ) {
    }

    /** Enfileira os contatos que estão na fila, na ordem. Devolve quantos entraram. */
    public function enfileirar(CampanhaDoWhatsapp $campanha): int
    {
        $ids = $this->destinos->idsNaFila($campanha);
        foreach ($ids as $posicao => $destinoId) {
            $this->bus->dispatch(new EnviarDestinoDaCampanha($destinoId), [new DelayStamp($posicao * self::RITMO_MS)]);
        }

        return \count($ids);
    }

    /**
     * Devolve um contato à fila depois da espera da cota, mantendo o ritmo pela posição (os que voltam juntos não
     * saem todos no mesmo segundo).
     */
    public function esperarACota(int $destinoId, int $posicao): void
    {
        $this->bus->dispatch(new EnviarDestinoDaCampanha($destinoId), [new DelayStamp(self::ESPERA_DA_COTA_MS + $posicao * self::RITMO_MS)]);
    }

    /** Marca o início da campanha para `$quando` (ou a próxima abertura do horário de atendimento depois dele). */
    public function agendarInicio(CampanhaDoWhatsapp $campanha, \DateTimeImmutable $quando, \DateTimeImmutable $agora): void
    {
        $inicio = $this->proximaAbertura($campanha->getTenant(), $quando);
        $espera = max(0, ($inicio->getTimestamp() - $agora->getTimestamp()) * 1000);
        $this->bus->dispatch(new IniciarCampanhaDoWhatsapp((int) $campanha->getId()), [new DelayStamp($espera)]);
    }

    /** A agendada não pôde começar agora (outra campanha na fila): tenta de novo depois da espera. */
    public function adiarInicio(CampanhaDoWhatsapp $campanha, int $esperaMs): void
    {
        $this->bus->dispatch(new IniciarCampanhaDoWhatsapp((int) $campanha->getId()), [new DelayStamp($esperaMs)]);
    }

    /**
     * O primeiro momento a partir de `$quando` dentro do horário de atendimento. Sem configuração, vale `$quando`.
     */
    public function proximaAbertura(Tenant $tenant, \DateTimeImmutable $quando): \DateTimeImmutable
    {
        $configuracao = $this->configuracoes->doEscritorio($tenant);
        if (null === $configuracao) {
            return $quando;
        }
        if ($configuracao->estaNoHorario($quando)) {
            return $quando;
        }
        // Fora do horário: procura nos quartos de hora (o horário de atendimento abre em hora cheia ou quebrada em 15).
        $minuto = (int) $quando->format('i');
        $momento = $quando->setTime((int) $quando->format('H'), $minuto - $minuto % 15)->modify(self::PASSO_DO_HORARIO);
        for ($passo = 0; $passo < self::PASSOS_NO_MAXIMO; ++$passo) {
            if ($configuracao->estaNoHorario($momento)) {
                return $momento;
            }
            $momento = $momento->modify(self::PASSO_DO_HORARIO);
        }

        return $quando;
    }
}
