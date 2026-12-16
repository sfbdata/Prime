<?php

declare(strict_types=1);

namespace App\Integracao\DTO;

use App\Integracao\Entity\TipoDeDocumentoDoFinblue;

/**
 * O que a aba Documentos mostra num documento que o nome fez parecer contrato ou identificação: a pergunta "Enviar ao
 * FinBlue?" ou, depois do "Sim", o caminho de volta ("Não enviar mais ao FinBlue").
 */
final readonly class EnvioAoFinblueNaTela
{
    private function __construct(
        public TipoDeDocumentoDoFinblue $tipo,
        public bool $confirmado,
    ) {
    }

    public static function pergunta(TipoDeDocumentoDoFinblue $tipo): self
    {
        return new self($tipo, false);
    }

    public static function confirmado(TipoDeDocumentoDoFinblue $tipo): self
    {
        return new self($tipo, true);
    }

    /** @return array{tipo: string, confirmado: bool, url: string, csrf: string} */
    public function paraTela(string $url, string $csrf): array
    {
        return ['tipo' => $this->tipo->value, 'confirmado' => $this->confirmado, 'url' => $url, 'csrf' => $csrf];
    }

    public static function idDoToken(int $documentoId): string
    {
        return 'pasta_documento_finblue_' . $documentoId;
    }
}
