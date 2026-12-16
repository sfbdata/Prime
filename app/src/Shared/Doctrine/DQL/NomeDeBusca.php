<?php

declare(strict_types=1);

namespace App\Shared\Doctrine\DQL;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * Função DQL NOME_DE_BUSCA(expr): o nome de arquivo na forma em que ele é comparado na busca, sem acento e sem
 * diferença de maiúscula.
 *
 * Além do {@see Unaccent} com LOWER, junta antes a letra e o acento (`normalize`, NFC): o arquivo que vem de um Mac
 * chega com os dois separados ("ã" em dois caracteres) e o `unaccent` sozinho não acharia "procuração" nele.
 *
 * A expressão fica num lugar só de propósito: os dois lados do LIKE, a ordem e um índice que venha a existir têm de usar
 * exatamente a mesma.
 * PostgreSQL apenas; requer a extensão unaccent (Version20260703120000).
 */
final class NomeDeBusca extends FunctionNode
{
    private ?Node $expressao = null;

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->expressao = $parser->StringPrimary();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    public function getSql(SqlWalker $sqlWalker): string
    {
        return 'lower(unaccent(normalize(' . $this->expressao->dispatch($sqlWalker) . ', NFC)))';
    }
}
