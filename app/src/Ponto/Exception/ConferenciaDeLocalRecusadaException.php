<?php

declare(strict_types=1);

namespace App\Ponto\Exception;

use Symfony\Component\HttpFoundation\Response;

/**
 * A conferência do local da batida não foi gravada (spec `ponto-sem-gps-rede-do-escritorio.md` §5.2). Nada mudou no
 * banco nem na trilha. Cada recusa leva o status da resposta: 404 para a batida que não é da pessoa, do escritório ou
 * que não entrou pela rede (V1 e V2: nunca 403, para não revelar que existe), 422 fora do prazo (V3) e com a leitura
 * inválida (V5) e 409 para a batida já conferida (V4 e V7).
 *
 * A leitura inválida usa os mesmos textos da batida (`ponto_servidor.ponto.*`).
 */
final class ConferenciaDeLocalRecusadaException extends RecusaDoPonto
{
    public const RECUSA_NAO_ENCONTRADA = 'Batida não encontrada.';
    public const RECUSA_PRAZO_TERMINOU = 'O prazo para conferir o local desta batida terminou.';
    public const RECUSA_JA_CONFERIDO = 'O local desta batida já foi conferido.';
    public const RECUSA_COORDENADAS_INVALIDAS = 'Coordenadas inválidas para registro do ponto.';
    public const RECUSA_COORDENADAS_FORA_DA_FAIXA = 'Coordenadas fora da faixa válida.';
    public const RECUSA_PRECISAO_INVALIDA = 'Precisão do GPS inválida.';

    public const CHAVE_DA_RECUSA = [
        self::RECUSA_NAO_ENCONTRADA => 'ponto_servidor.recusa.conferencia_local.nao_encontrada',
        self::RECUSA_PRAZO_TERMINOU => 'ponto_servidor.recusa.conferencia_local.prazo_terminou',
        self::RECUSA_JA_CONFERIDO => 'ponto_servidor.recusa.conferencia_local.ja_conferido',
        self::RECUSA_COORDENADAS_INVALIDAS => 'ponto_servidor.ponto.coordenadas_invalidas',
        self::RECUSA_COORDENADAS_FORA_DA_FAIXA => 'ponto_servidor.ponto.coordenadas_fora_da_faixa',
        self::RECUSA_PRECISAO_INVALIDA => 'ponto_servidor.ponto.precisao_invalida',
    ];

    private function __construct(string $recusa, public readonly int $status)
    {
        parent::__construct($recusa);
    }

    /** V1 e V2: de outra pessoa, de outro escritório, inexistente ou que não entrou pela rede. */
    public static function naoEncontrada(): self
    {
        return new self(self::RECUSA_NAO_ENCONTRADA, Response::HTTP_NOT_FOUND);
    }

    /** V3: passou de {@see \App\Ponto\Entity\ConferenciaDeLocal::PRAZO_EM_MINUTOS} minutos da batida. */
    public static function prazoTerminou(): self
    {
        return new self(self::RECUSA_PRAZO_TERMINOU, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /** V4 e V7: a batida já tem conferência (ou outro pedido gravou a dele primeiro). */
    public static function jaConferido(): self
    {
        return new self(self::RECUSA_JA_CONFERIDO, Response::HTTP_CONFLICT);
    }

    /** V5: a coordenada ou a precisão não passa na mesma validação da batida. */
    public static function leituraInvalida(string $recusa): self
    {
        return new self($recusa, Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
