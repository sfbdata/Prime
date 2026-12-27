<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDoModelo;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;

/**
 * As regras da Meta para um modelo criado ou editado no BlueJus (B8), conferidas antes de mandar: o que a Meta
 * recusaria volta na hora, com o motivo em linguagem simples, em vez de esperar a rejeição.
 */
final class RegrasDoModelo
{
    public const TAMANHO_DO_NOME = 512;
    public const TAMANHO_DO_TEXTO = 1024;
    public const TAMANHO_DO_EXEMPLO = 200;

    /** Os idiomas que a tela oferece (código da Meta). */
    public const IDIOMAS = ['pt_BR' => 'Português (Brasil)', 'en_US' => 'Inglês (EUA)', 'es' => 'Espanhol'];

    /** @throws PedidoRecusadoNoWhatsapp */
    public static function conferirNome(string $nome): void
    {
        if (1 !== preg_match('/^[a-z0-9_]{1,' . self::TAMANHO_DO_NOME . '}$/D', $nome)) {
            throw new PedidoRecusadoNoWhatsapp('O nome do modelo usa só letras minúsculas sem acento, números e sublinhado (_), como aviso_de_audiencia.');
        }
    }

    /** @throws PedidoRecusadoNoWhatsapp */
    public static function conferirIdioma(string $idioma): void
    {
        if (!\array_key_exists($idioma, self::IDIOMAS)) {
            throw new PedidoRecusadoNoWhatsapp('Escolha um idioma da lista.');
        }
    }

    /**
     * O modelo de autenticação da Meta é o do código de uso único, com botão próprio: não se cria pelo texto livre.
     *
     * @throws PedidoRecusadoNoWhatsapp
     */
    public static function conferirCategoria(CategoriaDoModelo $categoria): void
    {
        if (CategoriaDoModelo::Autenticacao === $categoria) {
            throw new PedidoRecusadoNoWhatsapp('O modelo de autenticação é o do código de uso único da Meta e não é criado por aqui. Use marketing ou utilidade.');
        }
    }

    /**
     * O texto e um exemplo para cada variável. As variáveis vão de `{{1}}` em diante, sem pular, e não podem abrir nem
     * fechar o texto (regras da Meta).
     *
     * @param list<string> $exemplos
     *
     * @throws PedidoRecusadoNoWhatsapp
     */
    public static function conferirTexto(string $corpo, array $exemplos): void
    {
        $texto = trim($corpo);
        if ('' === $texto) {
            throw new PedidoRecusadoNoWhatsapp('Escreva o texto do modelo.');
        }
        if (mb_strlen($texto) > self::TAMANHO_DO_TEXTO) {
            throw new PedidoRecusadoNoWhatsapp(\sprintf('O texto do modelo tem no máximo %d caracteres.', self::TAMANHO_DO_TEXTO));
        }
        preg_match_all(ModeloDoWhatsapp::VARIAVEL, $texto, $achadas);
        $numeros = array_values(array_unique(array_map('intval', $achadas[1])));
        sort($numeros);
        if ([] !== $numeros && range(1, \count($numeros)) !== $numeros) {
            throw new PedidoRecusadoNoWhatsapp('As variáveis vão em ordem, sem pular: {{1}}, {{2}}, {{3}}...');
        }
        if (1 === preg_match('/^\{\{\d+\}\}|\{\{\d+\}\}$/', $texto)) {
            throw new PedidoRecusadoNoWhatsapp('O texto não pode começar nem terminar com uma variável. Escreva algo antes e depois dela.');
        }
        if (\count($exemplos) !== \count($numeros)) {
            throw new PedidoRecusadoNoWhatsapp('Dê um exemplo para cada variável: a Meta usa os exemplos para avaliar o modelo.');
        }
        foreach ($exemplos as $exemplo) {
            if ('' === trim($exemplo) || mb_strlen($exemplo) > self::TAMANHO_DO_EXEMPLO) {
                throw new PedidoRecusadoNoWhatsapp(\sprintf('Cada exemplo tem de 1 a %d caracteres.', self::TAMANHO_DO_EXEMPLO));
            }
        }
    }

    /**
     * Os valores do envio de um modelo: um para cada variável `{{n}}` do corpo, cada um de 1 a 1.024 caracteres (o
     * limite da Meta para o parâmetro). Devolve os valores sem espaço nas pontas.
     *
     * @param list<string> $valores
     *
     * @return list<string>
     *
     * @throws PedidoRecusadoNoWhatsapp
     */
    public static function conferirValores(ModeloDoWhatsapp $modelo, array $valores): array
    {
        $valores = array_map(static fn (string $v): string => trim($v), $valores);
        if (\count($valores) !== $modelo->quantidadeDeVariaveis()) {
            throw new PedidoRecusadoNoWhatsapp('Preencha cada campo do modelo.');
        }
        foreach ($valores as $valor) {
            if ('' === $valor || mb_strlen($valor) > self::TAMANHO_DO_TEXTO) {
                throw new PedidoRecusadoNoWhatsapp(\sprintf('Cada campo do modelo tem de 1 a %d caracteres.', self::TAMANHO_DO_TEXTO));
            }
        }

        return $valores;
    }
}
