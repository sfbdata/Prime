<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Enum\SituacaoDoCadastroFacial;

/**
 * A situação do cadastro facial da pessoa no escritório depois da ação (M19.1): `autorizado`, `recusado` ou
 * `sem_cadastro`, e "desde" (a data da decisão, dd/mm/aaaa, formatada no servidor; nula sem cadastro). A tela escreve
 * "Cadastro facial ativo desde dd/mm/aaaa.", "Você não autorizou a facial." ou "Sem cadastro facial." (desenho 16 L822).
 * Nunca leva o template, o IP nem o navegador.
 */
final class SituacaoFacialOutput
{
    private function __construct(
        public readonly string $situacao,
        public readonly ?\DateTimeImmutable $desde,
    ) {
    }

    public static function doCadastro(?CadastroFacialDoPonto $cadastro): self
    {
        return $cadastro === null ? self::semCadastro() : new self($cadastro->getSituacao()->value, $cadastro->getDecididoEm());
    }

    public static function semCadastro(): self
    {
        return new self(SituacaoDoCadastroFacial::SEM_CADASTRO, null);
    }

    /** @return array{situacao: string, desde: ?string} */
    public function paraJson(): array
    {
        return ['situacao' => $this->situacao, 'desde' => $this->desde?->format('d/m/Y')];
    }
}
