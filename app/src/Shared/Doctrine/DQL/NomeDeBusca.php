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
 * A expressão mora num lugar só, a função `nome_de_busca` do banco (Version20261216120000), porque o índice de
 * `pasta_documento` só serve a quem usa exatamente a mesma: os dois lados do LIKE e a ordem passam por aqui. Além do
 * {@see Unaccent} com LOWER, ela junta antes a letra e o acento (NFC): o arquivo que vem de um Mac chega com os dois
 * separados ("ã" em dois caracteres) e o `unaccent` sozinho não acharia "procuração" nele.
 * PostgreSQL apenas.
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
        return 'public.nome_de_busca(' . $this->expressao->dispatch($sqlWalker) . ')';
    }
}
