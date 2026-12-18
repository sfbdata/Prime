<?php

declare(strict_types=1);

namespace App\Shared\Telefone;

/**
 * {@see NormalizadorDeTelefone} com o Brasil como país padrão: número sem código de país é do Brasil.
 *
 * Aceita o que o sistema grava hoje (spec docs/specs/whatsapp-api-oficial-1812.md, §6; mapa em
 * bluejus-coordenacao/reuso-1812-whatsapp.md, seção 1):
 * - máscara ou espaços: "(61) 99999-8888", "61 3333.4444", "+55 61 99999-8888";
 * - só dígitos, com ou sem o 55: "61999998888", "5561999998888";
 * - celular sem o nono dígito: "(61) 9999-8888" e o `wa_id` de 12 dígitos da Meta viram "5561999998888";
 * - prefixo de discagem: "0 61 ..." e "00 55 ...".
 * Número de fora do Brasil só com "+" ou "00" na frente. Dele se confere só o tamanho do E.164 (8 a 15 dígitos, sem
 * zero na frente), não o código do país.
 *
 * Recusa, sem adivinhar:
 * - sem DDD (8 ou 9 dígitos), DDD que não existe, celular de 9 dígitos que não começa com 9, número que começa com 0 ou 1;
 * - qualquer quantidade de dígitos que não fecha (dígito a mais ou a menos);
 * - mais de um bloco de dígitos separados por algo que não seja espaço, parêntese, hífen, ponto ou "+" (dois telefones
 *   no mesmo campo, "ramal 21", "r.21"): juntar os blocos poderia dar o telefone de outra pessoa. Dígitos separados só
 *   por espaço ficam juntos, porque "61 9 9999 8888" também é assim; um dígito solto antes do telefone só é recusado se
 *   a conta deixar de fechar;
 * - prefixo de operadora ("0 21 61 ..."): sem a lista de operadoras, dois dígitos a mais virariam outro DDD;
 * - número de serviço (0300, 0500, 0800, 0900).
 * Texto só antes do primeiro dígito ou depois do último ("WhatsApp: (61) ...") é ignorado.
 *
 * Limite aceito: o DDD 55 (Rio Grande do Sul) também é o código do Brasil. Com 12 ou 13 dígitos, o 55 é o país; com 10
 * ou 11, é o DDD. Um telefone com o 55 do país e um dígito a menos pode, então, virar um número válido do DDD 55, como
 * qualquer telefone com um dígito a menos pode coincidir com outro.
 */
final class NormalizadorDeTelefoneDoBrasil implements NormalizadorDeTelefone
{
    private const CODIGO_DO_BRASIL = TelefoneE164::CODIGO_DO_BRASIL;

    /** Separadores que podem aparecer no meio de um telefone. Qualquer outra coisa entre dígitos separa dois números. */
    private const SEPARADORES = '/[\s().\-+]+/';

    public function normalizar(string $digitado): TelefoneE164
    {
        $texto = trim($digitado);
        $blocos = preg_match_all('/\d+/', (string) preg_replace(self::SEPARADORES, '', $texto), $achados) ? $achados[0] : [];
        if ([] === $blocos) {
            throw TelefoneInvalidoException::por(TelefoneInvalidoException::VAZIO, 'Telefone vazio.');
        }
        if (\count($blocos) > 1) {
            throw TelefoneInvalidoException::por(TelefoneInvalidoException::MAIS_DE_UM_NUMERO, 'Mais de um número no mesmo texto.');
        }
        $digitos = $blocos[0];

        $internacional = 1 === preg_match('/^[\s(]*\+/', $texto);
        if (!$internacional && str_starts_with($digitos, '00')) {
            $internacional = true;
            $digitos = substr($digitos, 2);
        }
        if ($internacional) {
            return str_starts_with($digitos, self::CODIGO_DO_BRASIL)
                ? $this->doBrasil(substr($digitos, 2))
                : $this->deFora($digitos);
        }

        $quantos = \strlen($digitos);
        if ((12 === $quantos || 13 === $quantos) && str_starts_with($digitos, self::CODIGO_DO_BRASIL)) {
            return $this->doBrasil(substr($digitos, 2));
        }
        if (1 === preg_match('/^0[3589]00/', $digitos)) {
            throw TelefoneInvalidoException::por(TelefoneInvalidoException::NUMERO_DE_SERVICO, 'Número de serviço (0300, 0500, 0800, 0900).');
        }
        if (str_starts_with($digitos, '0')) {
            return $this->doBrasil(substr($digitos, 1));
        }
        if (8 === $quantos || 9 === $quantos) {
            throw TelefoneInvalidoException::por(TelefoneInvalidoException::SEM_DDD, 'Telefone sem DDD.');
        }

        return $this->doBrasil($digitos);
    }

    public function tentarNormalizar(?string $digitado): ?TelefoneE164
    {
        if (null === $digitado) {
            return null;
        }
        try {
            return $this->normalizar($digitado);
        } catch (TelefoneInvalidoException) {
            return null;
        }
    }

    /** DDD e número, sem o 55: 10 dígitos (fixo, ou celular antigo sem o nono) ou 11 (celular). */
    private function doBrasil(string $nacional): TelefoneE164
    {
        $quantos = \strlen($nacional);
        if (10 !== $quantos && 11 !== $quantos) {
            throw TelefoneInvalidoException::por(TelefoneInvalidoException::QUANTIDADE_DE_DIGITOS, 'Quantidade de dígitos que não fecha um telefone do Brasil.');
        }
        $ddd = substr($nacional, 0, 2);
        if (!\in_array($ddd, TelefoneE164::DDDS, true)) {
            throw TelefoneInvalidoException::por(TelefoneInvalidoException::DDD_INEXISTENTE, sprintf('O DDD %s não existe.', $ddd));
        }
        $assinante = substr($nacional, 2);
        $primeiro = $assinante[0];

        if (9 === \strlen($assinante)) {
            if ('9' !== $primeiro) {
                throw TelefoneInvalidoException::por(TelefoneInvalidoException::NUMERO_INEXISTENTE, 'Número de 9 dígitos que não é celular.');
            }
        } elseif ($primeiro >= '6') {
            // Celular gravado antes do nono dígito (ou o wa_id de 12 dígitos da Meta): todo celular hoje tem o 9 na frente.
            $assinante = '9' . $assinante;
        } elseif ($primeiro < '2') {
            throw TelefoneInvalidoException::por(TelefoneInvalidoException::NUMERO_INEXISTENTE, 'Número que começa com 0 ou 1.');
        }

        return TelefoneE164::deDigitos(self::CODIGO_DO_BRASIL . $ddd . $assinante);
    }

    private function deFora(string $digitos): TelefoneE164
    {
        return TelefoneE164::deDigitos($digitos);
    }
}
