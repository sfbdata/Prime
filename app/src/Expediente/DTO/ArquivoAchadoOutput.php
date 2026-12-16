<?php

declare(strict_types=1);

namespace App\Expediente\DTO;

/** Uma linha da seção "Arquivos com esse nome" da busca do Expediente. */
final readonly class ArquivoAchadoOutput
{
    public function __construct(
        public int $id,
        public int $pastaId,
        public string $nome,
        public string $caminho,
        public string $numeroDaPasta,
        public string $cliente,
        public FamiliaDoArquivo $familia,
        public string $tamanho,
        public \DateTimeImmutable $data,
    ) {
    }

    /** Como o desenho mostra: "183 KB", "1,4 MB"; nada quando o tamanho não é conhecido. */
    public static function tamanhoDe(int $bytes): string
    {
        return match (true) {
            $bytes <= 0      => '',
            $bytes > 1048576 => number_format($bytes / 1048576, 1, ',', '') . ' MB',
            default          => max(1, (int) round($bytes / 1024)) . ' KB',
        };
    }
}
