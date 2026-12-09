<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Voto\DTO\ArquivoDoComprovanteOutput;
use App\Voto\Exception\CedulaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Service\MontadorDoComprovante;
use App\Voto\Service\PdfDoComprovante;
use App\Voto\Service\UnidadeDoLink;

/**
 * Eleitor baixa o PDF do próprio comprovante ("Baixar comprovante" no painel de voto registrado, desenho 18 de 09/12/26).
 * Mesma validação do envio por e-mail (link válido, unidade apta, participação na pauta), sem consumir a cota de envios:
 * baixar não manda e-mail. O PDF não traz a escolha.
 */
final class BaixarComprovanteUseCase
{
    public function __construct(
        private readonly UnidadeDoLink $link,
        private readonly MontadorDoComprovante $montador,
        private readonly PdfDoComprovante $pdf,
    ) {
    }

    /**
     * @throws CedulaNaoEncontradaException          link inválido ou pauta de outra assembleia
     * @throws OperacaoInvalidaNaAssembleiaException unidade inapta ou sem voto nesta pauta
     */
    public function executar(string $token, int $pauta): ArquivoDoComprovanteOutput
    {
        $unidade = $this->link->localizar($token) ?? throw new CedulaNaoEncontradaException();
        $comprovante = $this->montador->montar($unidade, $pauta);

        return new ArquivoDoComprovanteOutput($comprovante->codigo . '.pdf', $this->pdf->gerar($comprovante));
    }
}
