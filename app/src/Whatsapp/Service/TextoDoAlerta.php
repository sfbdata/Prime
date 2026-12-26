<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

/**
 * O texto do alerta de golpista (aba Alerta, F121, C28; desenho 22, `alertaPadrao` e `preencher`).
 *
 * O texto padrão leva o nome do escritório, o número oficial e, se informado, o número do golpista. As variáveis
 * `{primeiro_nome}` e `{nome}` são trocadas pelo nome de cada cliente na hora do envio; a prévia usa o cliente de
 * exemplo do desenho.
 */
final class TextoDoAlerta
{
    /** O cliente de exemplo da prévia, como no desenho. */
    public const NOME_DA_PREVIA = 'Marcos Andrade';

    /** Quando o escritório ainda não tem número conectado (o desenho escreve o mesmo). */
    private const SEM_NUMERO = 'nosso número oficial';

    public static function padrao(string $escritorio, ?string $numeroOficial, ?string $numeroDoGolpista): string
    {
        return "⚠️ ATENÇÃO: GOLPE DO FALSO ADVOGADO\n\n"
            . 'Olá, {primeiro_nome}. Golpistas estão se passando por advogados do escritório ' . $escritorio
            . ", usando nomes e dados de processos para solicitar pagamentos.\n\n"
            . "Oriente-se:\n"
            . '• O nosso único WhatsApp é ' . ($numeroOficial ?? self::SEM_NUMERO) . ". Não usamos outro número sem avisar por aqui.\n"
            . (null !== $numeroDoGolpista ? '• O número ' . $numeroDoGolpista . " foi identificado se passando pelo escritório.\n" : '')
            . "• Na dúvida, peça o *código de segurança do dia* e envie aqui para a nossa equipe confirmar.\n"
            . "• Não faça pagamentos ou transferências, e não clique em links, sem confirmar a autenticidade do contato conosco.\n\n"
            . "Atenciosamente,\nEquipe " . $escritorio . '.';
    }

    /**
     * Troca `{primeiro_nome}` e `{nome}` (com espaço dentro das chaves ou maiúsculas, como no desenho) pelo nome do
     * cliente. Outras chaves ficam como estão.
     */
    public static function preencher(string $texto, string $nome): string
    {
        $nome = trim($nome);
        $primeiro = explode(' ', (string) preg_replace('/\s+/u', ' ', $nome))[0];

        return (string) preg_replace_callback(
            '/\{\s*([a-zA-Z_]+)\s*\}/',
            static fn (array $m): string => match (strtolower($m[1])) {
                'primeiro_nome' => $primeiro,
                'nome' => $nome,
                default => $m[0],
            },
            $texto,
        );
    }

    public static function previa(string $texto): string
    {
        return self::preencher($texto, self::NOME_DA_PREVIA);
    }
}
