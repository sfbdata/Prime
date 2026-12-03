<?php

declare(strict_types=1);

namespace App\Ponto\Facial;

/**
 * A resposta da consulta de pose do {@see MotorFacial}: a pose (ou o motivo de não haver uma) e, quando há exatamente um
 * rosto no quadro, onde ele está, para a tela enquadrar a pessoa. A posição só passa para a tela: nunca vai a log.
 */
final readonly class PoseDoRosto
{
    private const CAMPOS_DO_ROSTO = ['x', 'y', 'largura', 'altura'];

    /**
     * @param string                    $situacao uma das {@see MotorFacial::POSES}, {@see ResultadoFacial::MOTIVO_QUADROS_INVALIDOS}
     *                                            (o serviço não leu o quadro) ou {@see ResultadoFacial::MOTIVO_INDISPONIVEL}
     * @param array<string, float>|null $rosto    centro (`x`, `y`) e tamanho da caixa, em fração da imagem, sem espelho
     */
    public function __construct(
        public string $situacao,
        public ?array $rosto = null,
    ) {
    }

    /** A pose com a posição que veio do serviço; a posição só fica se forem os 4 números finitos. */
    public static function doServico(string $pose, mixed $rosto): self
    {
        $posicao = [];
        foreach (self::CAMPOS_DO_ROSTO as $campo) {
            $valor = \is_array($rosto) ? ($rosto[$campo] ?? null) : null;
            if ((!\is_int($valor) && !\is_float($valor)) || !is_finite((float) $valor)) {
                return new self($pose);
            }
            $posicao[$campo] = (float) $valor;
        }

        return new self($pose, $posicao);
    }

    /** @return array{pose: string, rosto?: array<string, float>} */
    public function paraJson(): array
    {
        return ['pose' => $this->situacao] + ($this->rosto === null ? [] : ['rosto' => $this->rosto]);
    }
}
