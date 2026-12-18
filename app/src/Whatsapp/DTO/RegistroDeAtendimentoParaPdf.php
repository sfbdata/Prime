<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

/**
 * O que a folha do "Registro de atendimento por WhatsApp" mostra (desenho 22, T7), já em texto. Montado pela
 * {@see \App\Whatsapp\Service\FolhaDoRegistroDeAtendimento}; o template não decide nada.
 */
final readonly class RegistroDeAtendimentoParaPdf
{
    /** @param list<LinhaDaTranscricao> $linhas */
    public function __construct(
        public string $escritorio,
        public string $geradoEm,
        public string $protocolo,
        public string $contato,
        public string $pasta,
        public string $responsavel,
        public string $numero,
        public string $periodo,
        public string $mensagens,
        public string $emitidoPor,
        public array $linhas,
        public string $codigo,
        public string $qr,
        public string $urlDeValidacao,
        public string $sha256Conteudo,
        public ?string $logo,
    ) {
    }
}
