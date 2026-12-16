<?php

declare(strict_types=1);

namespace App\Integracao\DTO;

use App\Integracao\Entity\TipoDeDocumentoDoFinblue;
use App\Integracao\Service\InstanteDaApi;

/**
 * Um documento da pasta como o FinBlue o lê em `GET /api/finblue/documentos`, em um de dois estados:
 *  - `disponivel`: a ficha do arquivo, sem número nem nome da pasta, processo ou cliente (só o `pasta_id`);
 *  - `removido`: o documento foi para a lixeira. Só os ids e a hora: sem tipo, sem nome e sem motivo. Por isso o
 *    construtor é fechado e {@see removido()} nem recebe os metadados.
 */
final class DocumentoParaOFinblue
{
    /** @param array<string, int|string|null> $ficha os campos a mais do `disponivel`; vazio no `removido` */
    private function __construct(
        public readonly int $id,
        public readonly int $pastaId,
        public readonly \DateTimeImmutable $alteradoEm,
        private readonly array $ficha,
    ) {
    }

    public static function disponivel(
        int $id,
        int $pastaId,
        \DateTimeImmutable $alteradoEm,
        TipoDeDocumentoDoFinblue $tipo,
        string $nome,
        string $mime,
        int $tamanho,
        ?string $sha256,
        \DateTimeImmutable $enviadoEm,
    ): self {
        return new self($id, $pastaId, $alteradoEm, [
            'tipo' => $tipo->value,
            'nome' => $nome,
            'mime' => $mime,
            'tamanho' => $tamanho,
            'sha256' => $sha256,
            'enviado_em' => InstanteDaApi::escrever($enviadoEm),
        ]);
    }

    public static function removido(int $id, int $pastaId, \DateTimeImmutable $alteradoEm): self
    {
        return new self($id, $pastaId, $alteradoEm, []);
    }

    /** @return array<string, int|string|null> */
    public function paraResposta(): array
    {
        $alteradoEm = InstanteDaApi::escrever($this->alteradoEm);
        if ($this->ficha === []) {
            return ['id' => $this->id, 'pasta_id' => $this->pastaId, 'estado' => 'removido', 'alterado_em' => $alteradoEm];
        }

        return ['id' => $this->id, 'pasta_id' => $this->pastaId] + $this->ficha + ['alterado_em' => $alteradoEm, 'estado' => 'disponivel'];
    }
}
