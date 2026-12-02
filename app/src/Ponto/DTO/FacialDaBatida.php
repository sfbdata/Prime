<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

/**
 * O que a facial leva para a transação da batida (M19.1, spec facial-sem-fornecedor-m19-1, seção 6 e decisão P2),
 * decidido antes do `new RegistroPonto`:
 *
 * - `conferida`: o rosto conferiu; a batida grava com o método facial e o acerto entra no mesmo COMMIT;
 * - `semFacial` com o motivo: a batida grava pelo sistema e o evento "Facial não conferida", ligado a ela, entra no
 *   mesmo COMMIT (`falhas`, `sem_camera`, `recusa`, `sem_internet` ou `indisponivel`);
 * - `recusa`: a batida não grava; a resposta é a da {@see ConferenciaFacialOutput};
 * - nenhuma: a batida de sempre, sem nada da facial.
 */
final readonly class FacialDaBatida
{
    /** "Registrar sem facial" depois das falhas seguidas (P2). */
    public const MOTIVO_FALHAS = 'falhas';
    /** Sem câmera (sem permissão, sem vídeo, sem o recurso no navegador). */
    public const MOTIVO_SEM_CAMERA = 'sem_camera';
    /** O servidor recusou a facial e a tela ofereceu "Registrar pelo sistema". */
    public const MOTIVO_RECUSA = 'recusa';
    /** A batida guardada sem internet: os quadros nunca vão para a fila. */
    public const MOTIVO_SEM_INTERNET = 'sem_internet';
    /** O motor fora do ar ou o template ilegível na conferência: decidido no servidor, nunca vem do pedido. */
    public const MOTIVO_INDISPONIVEL = 'indisponivel';

    /** Os motivos que o pedido pode trazer em `semFacial.motivo`. */
    public const MOTIVOS_DO_PEDIDO = [self::MOTIVO_FALHAS, self::MOTIVO_SEM_CAMERA, self::MOTIVO_RECUSA, self::MOTIVO_SEM_INTERNET];

    private function __construct(
        public bool $conferida,
        public ?string $motivoSemFacial,
        public ?ConferenciaFacialOutput $recusa,
        // O primeiro quadro da conferência (só com o rosto conferido): a foto da batida, guardada cifrada depois do COMMIT
        // com a opção do escritório ({@see \App\Ponto\Service\FotoDaBatidaFacial}).
        public ?string $primeiroQuadro = null,
    ) {
    }

    public static function nenhuma(): self
    {
        return new self(false, null, null);
    }

    public static function conferida(?string $primeiroQuadro = null): self
    {
        return new self(true, null, null, $primeiroQuadro);
    }

    public static function semFacial(string $motivo): self
    {
        if (!\in_array($motivo, [...self::MOTIVOS_DO_PEDIDO, self::MOTIVO_INDISPONIVEL], true)) {
            throw new \InvalidArgumentException(\sprintf('Motivo de batida sem facial fora da lista: "%s".', $motivo));
        }

        return new self(false, $motivo, null);
    }

    public static function recusada(ConferenciaFacialOutput $recusa): self
    {
        return new self(false, null, $recusa);
    }

    /** O método que vai para o comprovante e para a trilha: facial só com o rosto conferido. */
    public function metodo(): string
    {
        return $this->conferida ? DadosDoComprovante::METODO_FACIAL : DadosDoComprovante::METODO_SISTEMA;
    }

    /** A batida entrou pelo sistema porque o motor ou o template não responderam: a resposta diz isso. */
    public function peloSistemaPorIndisponivel(): bool
    {
        return $this->motivoSemFacial === self::MOTIVO_INDISPONIVEL;
    }
}
