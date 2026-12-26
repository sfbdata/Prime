<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EtiquetaDoWhatsapp;

/**
 * O estado da conversa depois de uma ação do atendimento (PR 2.3): o que a lista e o cabeçalho da central redesenham
 * sem recarregar. Nada do texto das mensagens.
 */
final readonly class ConversaNoAtendimentoOutput
{
    /** @param list<EtiquetaOutput> $etiquetas */
    public function __construct(
        public int $id,
        public string $situacao,
        public bool $fixada,
        public bool $lida,
        public bool $arquivada,
        public ?int $responsavelId,
        public ?string $responsavelNome,
        public ?string $protocolo,
        public array $etiquetas,
    ) {
    }

    public static function daConversa(ConversaDoWhatsapp $conversa): self
    {
        $responsavel = $conversa->getResponsavel();

        return new self(
            (int) $conversa->getId(),
            $conversa->getSituacao()->value,
            $conversa->isFixada(),
            $conversa->isLida(),
            $conversa->isArquivada(),
            $responsavel?->getId(),
            $responsavel?->getFullName(),
            $conversa->getAtendimentoAtual()?->getProtocolo(),
            array_map(static fn (EtiquetaDoWhatsapp $e): EtiquetaOutput => EtiquetaOutput::daEtiqueta($e), $conversa->getEtiquetas()),
        );
    }

    /** @return array<string, mixed> */
    public function paraJson(): array
    {
        return [
            'id' => $this->id,
            'situacao' => $this->situacao,
            'fixada' => $this->fixada,
            'lida' => $this->lida,
            'arquivada' => $this->arquivada,
            'responsavel' => null === $this->responsavelId ? null : ['id' => $this->responsavelId, 'nome' => $this->responsavelNome],
            'protocolo' => $this->protocolo,
            'etiquetas' => array_map(static fn (EtiquetaOutput $e): array => $e->paraJson(), $this->etiquetas),
        ];
    }
}
