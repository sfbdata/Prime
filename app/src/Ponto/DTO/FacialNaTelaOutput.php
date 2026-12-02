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
        /** A função vale no escritório (Master E escritório). */
        public readonly bool $funcaoVale,
        public readonly string $situacao,
        public readonly ?\DateTimeImmutable $desde,
        public readonly int $falhasSeguidas,
        /**
         * A linha da pessoa e o "Excluir meu cadastro" aparecem nas Configurações (e a aba se abre para ela): com a função
         * valendo, ou com uma linha dela em `ponto_cadastro_facial` mesmo com a facial desligada (LGPD: quem tem cadastro
         * sempre consegue apagá-lo).
         */
        public readonly bool $linhaNasConfiguracoes = false,
        /**
         * O botão confere o rosto na batida (PR 4): a pessoa autorizou e tem o template. Sem ele, o botão leva ao aceite e
         * à captura do cadastro. A tela recebe o modo (`conferir` ou `cadastrar`).
         */
        public readonly bool $comTemplate = false,
    ) {
    }

    public static function semFacial(): self
    {
        return new self(false, false, false, SituacaoDoCadastroFacial::SEM_CADASTRO, null, 0);
    }

    /** A facial desligada (Master ou escritório), mas a pessoa tem linha no cadastro: só a linha e o "Excluir". */
    public static function soOCadastro(string $situacao, ?\DateTimeImmutable $desde, int $falhasSeguidas): self
    {
        return new self(false, false, false, $situacao, $desde, $falhasSeguidas, true);
    }

    public function recusou(): bool
    {
        return $this->situacao === SituacaoDoCadastroFacial::Recusado->value;
    }

    /** O modo do botão facial para js/ponto-facial.js: `conferir` com o template, `cadastrar` sem. */
    public function modo(): string
    {
        return $this->comTemplate ? 'conferir' : 'cadastrar';
    }

    public function temCadastro(): bool
    {
        return $this->situacao === SituacaoDoCadastroFacial::Autorizado->value;
    }
}
