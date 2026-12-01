<?php

declare(strict_types=1);

namespace App\Ponto\Facial;

/**
 * A resposta do {@see MotorFacial}: aprovado (com o vetor de 128 números do SFace, normalizado), recusado (com o motivo
 * da prova de vida que o serviço `facial` devolveu) ou indisponível (serviço fora do ar, lento, com resposta fora do
 * protocolo, ou não configurado). Nunca traz quadro nem foto.
 */
final readonly class ResultadoFacial
{
    public const MOTIVO_SEM_ROSTO = 'sem_rosto';
    public const MOTIVO_MAIS_DE_UM_ROSTO = 'mais_de_um_rosto';
    public const MOTIVO_ROSTO_PEQUENO = 'rosto_pequeno';
    public const MOTIVO_DESAFIO_NAO_CUMPRIDO = 'desafio_nao_cumprido';
    public const MOTIVO_QUADROS_IGUAIS = 'quadros_iguais';
    public const MOTIVO_ROSTOS_DIFERENTES = 'rostos_diferentes';
    public const MOTIVO_QUADROS_INVALIDOS = 'quadros_invalidos';

    /** Do lado do PHP: o serviço não respondeu ou respondeu fora do protocolo. A batida segue pelo sistema. */
    public const MOTIVO_INDISPONIVEL = 'indisponivel';

    /** Os motivos de recusa que o serviço `facial` devolve (`facial-ponto/facial/vida.py`). */
    public const MOTIVOS_DO_SERVICO = [
        self::MOTIVO_SEM_ROSTO,
        self::MOTIVO_MAIS_DE_UM_ROSTO,
        self::MOTIVO_ROSTO_PEQUENO,
        self::MOTIVO_DESAFIO_NAO_CUMPRIDO,
        self::MOTIVO_QUADROS_IGUAIS,
        self::MOTIVO_ROSTOS_DIFERENTES,
        self::MOTIVO_QUADROS_INVALIDOS,
    ];

    public const TAMANHO_DO_VETOR = 128;

    /** @param list<float> $vetor vazio quando não aprovado */
    private function __construct(
        public bool $ok,
        public ?string $motivo,
        public array $vetor,
    ) {
    }

    /** @param list<float> $vetor */
    public static function aprovado(array $vetor): self
    {
        if (\count($vetor) !== self::TAMANHO_DO_VETOR) {
            throw new \InvalidArgumentException(\sprintf('O vetor do rosto precisa de %d números.', self::TAMANHO_DO_VETOR));
        }

        return new self(true, null, array_map(static fn (float $v): float => $v, $vetor));
    }

    public static function recusado(string $motivo): self
    {
        if (!\in_array($motivo, self::MOTIVOS_DO_SERVICO, true)) {
            throw new \InvalidArgumentException(\sprintf('Motivo de recusa fora do protocolo do serviço facial: "%s".', $motivo));
        }

        return new self(false, $motivo, []);
    }

    public static function indisponivel(): self
    {
        return new self(false, self::MOTIVO_INDISPONIVEL, []);
    }

    /** O serviço não respondeu (ou não está configurado): a batida segue pelo sistema, sem contar como falha da pessoa. */
    public function estaIndisponivel(): bool
    {
        return $this->motivo === self::MOTIVO_INDISPONIVEL;
    }
}
