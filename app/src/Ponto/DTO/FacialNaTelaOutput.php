<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

use App\Ponto\Enum\SituacaoDoCadastroFacial;

/**
 * O que a tela do Ponto precisa saber da facial para esta pessoa neste escritório (M19.1, desenho 16): se o botão
 * aparece e de que jeito, e a situação dela para a janela e para a linha das Configurações. Nunca leva template, IP,
 * navegador nem contadores além das falhas seguidas.
 */
final class FacialNaTelaOutput
{
    public function __construct(
        /** A facial vale para a pessoa na batida: Master, escritório, motor, cofre e o botão para o estado dela. */
        public readonly bool $botao,
        /** O botão principal vira "Bater Ponto com facial: Tipo": a opção "Obrigatória" do escritório, com o botão valendo. */
        public readonly bool $obrigatoria,
        /** A função vale no escritório (Master E escritório): a linha da pessoa e "Excluir meu cadastro" nas Configurações. */
        public readonly bool $funcaoVale,
        public readonly string $situacao,
        public readonly ?\DateTimeImmutable $desde,
        public readonly int $falhasSeguidas,
    ) {
    }

    public static function semFacial(): self
    {
        return new self(false, false, false, SituacaoDoCadastroFacial::SEM_CADASTRO, null, 0);
    }

    public function recusou(): bool
    {
        return $this->situacao === SituacaoDoCadastroFacial::Recusado->value;
    }

    public function temCadastro(): bool
    {
        return $this->situacao === SituacaoDoCadastroFacial::Autorizado->value;
    }
}
