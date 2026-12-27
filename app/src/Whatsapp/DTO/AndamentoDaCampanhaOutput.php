<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Whatsapp\Entity\CampanhaDoWhatsapp;
use App\Whatsapp\UseCase\ConsultarCampanhaDoWhatsappUseCase;

/**
 * A barra "Fila de envio" da aba Envios (desenho 22, F115) e a resposta de criar, pausar, retomar e cancelar: a
 * situação, o modelo, quantos já saíram da fila ("i de N") e quantos foram enviados (o "N mensagens enviadas em fila"
 * do fim). Sai de {@see ConsultarCampanhaDoWhatsappUseCase}; nada de contato, telefone nem texto.
 */
final readonly class AndamentoDaCampanhaOutput
{
    public function __construct(
        public int $id,
        public string $situacao,
        public string $modelo,
        public int $feitos,
        public int $total,
        public int $enviadas,
        public ?string $agendadaPara,
    ) {
    }

    /** @param array{campanha: CampanhaDoWhatsapp, feitos: int, total: int, numeros: array<string, mixed>} $consulta */
    public static function daConsulta(array $consulta): self
    {
        $campanha = $consulta['campanha'];
        $numeros = $consulta['numeros'];

        return new self(
            (int) $campanha->getId(),
            $campanha->getSituacao()->value,
            (string) $campanha->getModelo()?->getNome(),
            $consulta['feitos'],
            $consulta['total'],
            self::inteiro($numeros['enviada'] ?? 0) + self::inteiro($numeros['entregue'] ?? 0) + self::inteiro($numeros['lida'] ?? 0),
            $campanha->getAgendadaPara()?->format(\DATE_ATOM),
        );
    }

    /** @return array{id: int, situacao: string, modelo: string, feitos: int, total: int, enviadas: int, agendadaPara: ?string} */
    public function paraArray(): array
    {
        return get_object_vars($this);
    }

    private static function inteiro(mixed $valor): int
    {
        return \is_int($valor) ? $valor : 0;
    }
}
