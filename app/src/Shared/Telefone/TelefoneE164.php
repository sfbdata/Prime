<?php

declare(strict_types=1);

namespace App\Shared\Telefone;

/**
 * Um telefone em E.164, guardado só com dígitos e com o código do país (o Brasil é 55): `5561999998888`. É o formato
 * da coluna `telefone_e164` e o que a Meta manda no `wa_id`, sem o "+".
 *
 * Do Brasil sai sempre com o DDD e, se for celular, com o nono dígito. Nasce pelo {@see NormalizadorDeTelefone} ou,
 * para o que já foi gravado normalizado, por {@see deDigitos()}.
 */
final readonly class TelefoneE164 implements \Stringable
{
    public const CODIGO_DO_BRASIL = '55';

    /** Os 67 DDDs do Brasil (Anatel). */
    public const DDDS = [
        '11', '12', '13', '14', '15', '16', '17', '18', '19',
        '21', '22', '24', '27', '28',
        '31', '32', '33', '34', '35', '37', '38',
        '41', '42', '43', '44', '45', '46', '47', '48', '49',
        '51', '53', '54', '55',
        '61', '62', '63', '64', '65', '66', '67', '68', '69',
        '71', '73', '74', '75', '77', '79',
        '81', '82', '83', '84', '85', '86', '87', '88', '89',
        '91', '92', '93', '94', '95', '96', '97', '98', '99',
    ];

    private function __construct(public string $digitos)
    {
    }

    /**
     * O valor já normalizado (o que veio da coluna `telefone_e164`): de 8 a 15 dígitos, sem zero na frente. Do Brasil
     * (começa com 55), só a forma que o {@see NormalizadorDeTelefone} produz: DDD que existe e, depois dele, celular de
     * 9 dígitos começando com 9 ou fixo de 8 começando com 2 a 5. Não normaliza: para texto digitado, use o normalizador.
     *
     * @throws TelefoneInvalidoException
     */
    public static function deDigitos(string $digitos): self
    {
        if (1 !== preg_match('/^[1-9]\d{7,14}$/D', $digitos)) {
            throw TelefoneInvalidoException::por(TelefoneInvalidoException::INTERNACIONAL_INVALIDO, 'Não é um telefone E.164 só com dígitos.');
        }
        if (str_starts_with($digitos, self::CODIGO_DO_BRASIL)
            && (1 !== preg_match('/^55(\d{2})(?:9\d{8}|[2-5]\d{7})$/D', $digitos, $partes) || !\in_array($partes[1], self::DDDS, true))) {
            throw TelefoneInvalidoException::por(TelefoneInvalidoException::INTERNACIONAL_INVALIDO, 'Não é um telefone do Brasil normalizado.');
        }

        return new self($digitos);
    }

    /** Com o "+" na frente, como o E.164 se escreve: `+5561999998888`. */
    public function comMais(): string
    {
        return '+' . $this->digitos;
    }

    public function doBrasil(): bool
    {
        return str_starts_with($this->digitos, self::CODIGO_DO_BRASIL);
    }

    /** O DDD, só para telefone do Brasil. */
    public function ddd(): ?string
    {
        return $this->doBrasil() ? substr($this->digitos, 2, 2) : null;
    }

    /** Celular do Brasil: 9 dígitos depois do DDD (o fixo tem 8). Fora do Brasil, não se sabe: false. */
    public function celular(): bool
    {
        return $this->doBrasil() && 13 === \strlen($this->digitos);
    }

    /** Para a tela: `(61) 99999-8888` ou `(61) 3333-4444`; de fora do Brasil, `+` e os dígitos. */
    public function formatado(): string
    {
        if (!$this->doBrasil()) {
            return $this->comMais();
        }
        $assinante = substr($this->digitos, 4);
        $corte = \strlen($assinante) - 4;

        return sprintf('(%s) %s-%s', $this->ddd(), substr($assinante, 0, $corte), substr($assinante, $corte));
    }

    public function igualA(self $outro): bool
    {
        return $this->digitos === $outro->digitos;
    }

    public function __toString(): string
    {
        return $this->digitos;
    }
}
