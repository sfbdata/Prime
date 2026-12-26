<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

/** Uma linha da "Transcrição" do registro exportado, já em texto: o template só mostra. */
final readonly class LinhaDaTranscricao
{
    /** @param list<string> $anexos "Arquivo anexado: <nome>", um por arquivo */
    public function __construct(
        public string $dataHora,
        public string $autor,
        public string $cor,
        public string $situacao,
        public string $conteudo,
        public array $anexos,
        public bool $apagada,
    ) {
    }
}
