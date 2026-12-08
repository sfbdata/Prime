<?php

declare(strict_types=1);

namespace App\Ponto\Model;

use App\Ponto\Exception\ConferenciaDeLocalRecusadaException;

/**
 * Uma leitura do GPS enviada pela tela, já validada com as mesmas regras da batida (`POST /ponto/batida`): latitude e
 * longitude numéricas, finitas e na faixa (-90 a 90, -180 a 180) e precisão numérica, finita e positiva. Usada na
 * conferência do local (spec `ponto-sem-gps-rede-do-escritorio.md` §5.2, V5). A batida continua com a validação dela,
 * sem mudança.
 */
final readonly class LeituraDoGps
{
    private function __construct(
        public float $latitude,
        public float $longitude,
        public float $precisao,
    ) {
    }

    /** @throws ConferenciaDeLocalRecusadaException a leitura inválida (422), com o texto da batida */
    public static function doPedido(mixed $latitude, mixed $longitude, mixed $precisao): self
    {
        if (!is_numeric($latitude) || !is_numeric($longitude)) {
            throw ConferenciaDeLocalRecusadaException::leituraInvalida(ConferenciaDeLocalRecusadaException::RECUSA_COORDENADAS_INVALIDAS);
        }
        [$lat, $lng] = [(float) $latitude, (float) $longitude];
        if (!is_finite($lat) || !is_finite($lng) || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            throw ConferenciaDeLocalRecusadaException::leituraInvalida(ConferenciaDeLocalRecusadaException::RECUSA_COORDENADAS_FORA_DA_FAIXA);
        }
        $metros = is_numeric($precisao) ? (float) $precisao : null;
        if ($metros === null || !is_finite($metros) || $metros <= 0) {
            throw ConferenciaDeLocalRecusadaException::leituraInvalida(ConferenciaDeLocalRecusadaException::RECUSA_PRECISAO_INVALIDA);
        }

        return new self($lat, $lng, $metros);
    }
}
