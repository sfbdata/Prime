<?php

declare(strict_types=1);

namespace App\Ponto\Facial;

/**
 * A comparação do rosto da batida com o template da pessoa (M19.1, spec facial-sem-fornecedor-m19-1, seções 2 e 6): a
 * similaridade de cosseno entre o vetor que o {@see MotorFacial} devolveu e o vetor decifrado do template. Confere quando
 * a similaridade chega ao limiar.
 *
 * O limiar padrão é o do SFace no opencv_zoo para "mesma pessoa" (0,363); o que vale é o do Master ({@see AjustesDaFacial}).
 * Vetores vazios, de tamanhos diferentes, com número não finito ou de norma zero nunca conferem. Nada vai para log.
 */
final readonly class ComparacaoFacial
{
    /** O limiar de cosseno do SFace para a mesma pessoa (opencv_zoo, `face_recognition_sface`). */
    public const LIMIAR_PADRAO = 0.363;

    public function __construct(
        private float $limiar = self::LIMIAR_PADRAO,
    ) {
    }

    /**
     * O rosto da batida é o do template?
     *
     * @param list<float> $vetor    o vetor do motor
     * @param list<float> $template o vetor decifrado do template
     */
    public function confere(#[\SensitiveParameter] array $vetor, #[\SensitiveParameter] array $template): bool
    {
        $similaridade = self::similaridade($vetor, $template);

        return $similaridade !== null && $similaridade >= $this->limiar;
    }

    /**
     * A similaridade de cosseno (de -1 a 1), ou nula quando não dá para comparar: vazio, tamanhos diferentes, número
     * que não é finito ou norma zero.
     *
     * @param array<mixed> $a
     * @param array<mixed> $b
     */
    public static function similaridade(#[\SensitiveParameter] array $a, #[\SensitiveParameter] array $b): ?float
    {
        if ($a === [] || \count($a) !== \count($b) || !array_is_list($a) || !array_is_list($b)) {
            return null;
        }
        [$produto, $normaA, $normaB] = [0.0, 0.0, 0.0];
        foreach ($a as $i => $x) {
            $y = $b[$i];
            if (!self::numeroFinito($x) || !self::numeroFinito($y)) {
                return null;
            }
            $produto += (float) $x * (float) $y;
            $normaA += (float) $x * (float) $x;
            $normaB += (float) $y * (float) $y;
        }
        if ($normaA <= 0.0 || $normaB <= 0.0) {
            return null;
        }

        return $produto / (sqrt($normaA) * sqrt($normaB));
    }

    private static function numeroFinito(mixed $numero): bool
    {
        return (\is_float($numero) || \is_int($numero)) && is_finite((float) $numero);
    }
}
