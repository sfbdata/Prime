<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Whatsapp\Entity\RegistroExportadoDoWhatsapp;
use App\Whatsapp\Service\FolhaDoRegistroDeAtendimento;

/**
 * O que a validação pública mostra de um registro exportado (§9 O5): o código, a data e a hora da emissão, o nome do
 * escritório, os dois SHA-256 e se tem notas internas. NUNCA contato, telefone, texto, protocolo nem quem emitiu: o
 * DTO não tem onde pôr.
 */
final readonly class RegistroValidadoOutput
{
    public function __construct(
        public string $codigo,
        public string $emitidoEm,
        public string $escritorio,
        public string $sha256,
        public string $sha256Conteudo,
        public bool $comNotasInternas,
    ) {
    }

    public static function de(RegistroExportadoDoWhatsapp $registro): self
    {
        return new self(
            $registro->getCodigo(),
            FolhaDoRegistroDeAtendimento::data($registro->getEmitidoEm()),
            (string) $registro->getTenant()?->getName(),
            $registro->getSha256(),
            $registro->getSha256Conteudo(),
            $registro->isComNotasInternas(),
        );
    }

    /** @return array{codigo: string, emitidoEm: string, escritorio: string, sha256: string, sha256Conteudo: string, comNotasInternas: bool} */
    public function paraJson(): array
    {
        return [
            'codigo' => $this->codigo,
            'emitidoEm' => $this->emitidoEm,
            'escritorio' => $this->escritorio,
            'sha256' => $this->sha256,
            'sha256Conteudo' => $this->sha256Conteudo,
            'comNotasInternas' => $this->comNotasInternas,
        ];
    }
}
