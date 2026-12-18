<?php

declare(strict_types=1);

namespace App\Shared\Telefone;

/**
 * O serviço único que transforma um telefone escrito de qualquer jeito no formato E.164 (spec
 * docs/specs/whatsapp-api-oficial-1812.md, §6 "Telefone").
 *
 * É ele que o webhook do WhatsApp, a coluna `telefone_e164` e a busca do cliente pelo número usam, para que o mesmo
 * telefone vire sempre os mesmos dígitos. Hoje o sistema grava telefone de quatro jeitos (com máscara, só dígitos, com
 * ou sem o 55, com ou sem o nono dígito); todos entram aqui.
 *
 * Nunca adivinha: o que não dá para normalizar com certeza (sem DDD, DDD que não existe, quantidade de dígitos que não
 * fecha) é recusado.
 */
interface NormalizadorDeTelefone
{
    /**
     * @throws TelefoneInvalidoException quando o texto não vira um telefone com certeza
     */
    public function normalizar(string $digitado): TelefoneE164;

    /** O mesmo que {@see normalizar()}, mas devolve null em vez de lançar (vazio ou nulo também é null). */
    public function tentarNormalizar(?string $digitado): ?TelefoneE164;
}
