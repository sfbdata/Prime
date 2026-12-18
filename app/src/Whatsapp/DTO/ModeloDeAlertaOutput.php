<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Whatsapp\Entity\ModeloDeAlerta;

/**
 * Um modelo de alerta salvo (menu "Modelos" da aba Alerta). `situacaoNaMeta` é a do modelo de utilidade que leva o
 * texto (A23: em análise, aprovado, recusado); nula até o PR 5.2b criar o modelo na Meta.
 */
final readonly class ModeloDeAlertaOutput
{
    public function __construct(
        public int $id,
        public string $nome,
        public string $texto,
        public \DateTimeImmutable $salvoEm,
        public ?string $salvoPor,
        public ?string $situacaoNaMeta,
    ) {
    }

    public static function de(ModeloDeAlerta $modelo): self
    {
        return new self(
            (int) $modelo->getId(),
            $modelo->getNome(),
            $modelo->getTexto(),
            $modelo->getCriadoEm(),
            $modelo->getCriadoPor()?->getFullName(),
            null,
        );
    }

    /** @return array{id: int, nome: string, texto: string, salvoEm: string, salvoPor: ?string, situacaoNaMeta: ?string} */
    public function paraJson(): array
    {
        return [
            'id' => $this->id,
            'nome' => $this->nome,
            'texto' => $this->texto,
            'salvoEm' => $this->salvoEm->format(\DATE_ATOM),
            'salvoPor' => $this->salvoPor,
            'situacaoNaMeta' => $this->situacaoNaMeta,
        ];
    }
}
