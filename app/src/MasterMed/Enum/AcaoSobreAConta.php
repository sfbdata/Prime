<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/**
 * O que o Master pede ao Med sobre uma conta pela tela (spec master-med 7.3): suspender, reativar ou excluir. Cada
 * ação é uma ordem da lista fechada; o espelho só muda quando o Med confirma.
 */
enum AcaoSobreAConta: string
{
    case Suspender = 'suspender';
    case Reativar = 'reativar';
    case Excluir = 'excluir';

    /** Todos os tipos de ordem que esta tela manda (a leitura do último pedido da conta olha só estes). */
    public const TIPOS_DE_ORDEM = ['conta.suspender', 'conta.reativar', 'conta.excluir'];

    /** O Master não pergunta o motivo ao suspender (R10, 11/12): o código fixo diz que foi decisão dele. */
    public const MOTIVO_DA_SUSPENSAO = 'decisao_do_master';

    public function tipoDaOrdem(): string
    {
        return 'conta.' . $this->value;
    }

    /** @return array<string, string> */
    public function dados(): array
    {
        return $this === self::Suspender ? ['motivo' => self::MOTIVO_DA_SUSPENSAO] : [];
    }

    /** A conta está numa situação em que a ação cabe? Excluir cabe em qualquer conta viva. */
    public function cabeEm(SituacaoDaConta $situacao): bool
    {
        return match ($this) {
            self::Suspender => \in_array($situacao, [SituacaoDaConta::Ativa, SituacaoDaConta::EmTeste], true),
            self::Reativar => $situacao === SituacaoDaConta::Suspensa,
            self::Excluir => \in_array($situacao, [SituacaoDaConta::Ativa, SituacaoDaConta::EmTeste, SituacaoDaConta::Suspensa], true),
        };
    }

    public static function doTipoDaOrdem(string $tipo): ?self
    {
        return self::tryFrom(substr($tipo, \strlen('conta.')));
    }
}
