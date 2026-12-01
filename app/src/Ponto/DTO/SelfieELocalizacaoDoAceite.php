<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

use App\AssinaturaEletronica\DTO\SelfieRegravada;

/**
 * O que a assinatura da folha com selfie traz, já conferido (spec ponto-folha-code128-e-selfie, M16.1, §4): a selfie
 * regravada em JPEG pela {@see \App\AssinaturaEletronica\Service\RegravacaoDaSelfie} (o sha256 dela vai para o selo) e a
 * localização com o horário da leitura.
 */
final readonly class SelfieELocalizacaoDoAceite
{
    public function __construct(
        public SelfieRegravada $selfie,
        public LocalizacaoDoAceite $localizacao,
    ) {
    }
}
