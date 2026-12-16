<?php

declare(strict_types=1);

namespace App\Voto\DTO;

use App\Voto\Entity\UnidadeDaAssembleia;

/**
 * Uma inclusão de participante com a assembleia iniciada, como a tela de unidades e a ata a mostram. Quem não pode ver a
 * relação de votantes recebe só a versão e a hora ({@see semDetalhes()}): unidade, motivo e quem incluiu ficam nulos.
 */
final readonly class InclusaoDepoisDaAbertura
{
    public function __construct(
        public int $versao,
        public \DateTimeImmutable $em,
        public ?string $unidade = null,
        public ?string $motivo = null,
        public ?string $porNome = null,
        public ?string $hash = null,
    ) {
    }

    public static function deUnidade(UnidadeDaAssembleia $unidade, string $rotulo): self
    {
        return new self(
            $unidade->getVersaoDaLista(),
            $unidade->getIncluidaEm() ?? throw new \LogicException('Unidade da lista da abertura não é uma inclusão.'),
            $rotulo,
            $unidade->getInclusaoMotivo(),
            $unidade->getIncluidaPorNome(),
            $unidade->getInclusaoHash(),
        );
    }

    public function semDetalhes(): self
    {
        return new self($this->versao, $this->em);
    }
}
