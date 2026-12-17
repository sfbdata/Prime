<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Voto\DTO\DadosDoCodigoDaLista;
use App\Voto\DTO\PresencaPorPauta;
use App\Voto\DTO\PresenteNaLista;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Código de validação da lista de presença (pedido M6, 14/12/2026): `BJL-` e 8 grupos de 4, sem guardar nada em tabela.
 * São 20 bytes em base 32: 13 de dados (assembleia, instante da geração, parcial e total, resumo do conteúdo) e 7 do HMAC
 * deles com o segredo da aplicação. Só o servidor emite, e a conferência refaz o HMAC antes de acreditar em qualquer dado.
 *
 * Alfabeto sem I, L, O e U (base 32 de Crockford): quem digita O ou I no lugar de 0 ou 1 acerta igual. Os dados não são
 * cifrados, só assinados: por isso nada de pessoal entra no código, nem em resumo aberto (o resumo também é um HMAC).
 *
 * Trocar o segredo da aplicação (APP_SECRET) invalida os códigos já impressos: a página passa a não reconhecê-los.
 */
final class CodigoDaListaDePresenca
{
    private const PREFIXO = 'BJL';
    private const ALFABETO = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    private const BYTES_DOS_DADOS = 13;
    private const BYTES_DA_ASSINATURA = 7;
    private const PARCIAL = 0x8000;

    public function __construct(#[Autowire('%kernel.secret%')] private readonly string $segredo)
    {
    }

    public function emitir(DadosDoCodigoDaLista $dados): string
    {
        if ($dados->participantes >= self::PARCIAL) {
            throw new \LogicException('O código da lista de presença comporta até 32767 participantes.');
        }
        $bytes = pack('NNn', $dados->assembleiaId, $dados->geradaEm->getTimestamp(), $dados->participantes | ($dados->parcial ? self::PARCIAL : 0))
            . hex2bin($dados->resumo);

        return self::PREFIXO . '-' . implode('-', str_split(self::paraBase32($bytes . $this->assinar($bytes)), 4));
    }

    /** null se não for um código desta lista assinado pelo BlueJus. */
    public function abrir(string $texto): ?DadosDoCodigoDaLista
    {
        $bytes = self::deBase32($texto);
        if (null === $bytes || !hash_equals($this->assinar(substr($bytes, 0, self::BYTES_DOS_DADOS)), substr($bytes, self::BYTES_DOS_DADOS))) {
            return null;
        }
        /** @var array{id: int, em: int, total: int} $d */
        $d = unpack('Nid/Nem/ntotal', $bytes);

        return new DadosDoCodigoDaLista(
            $d['id'],
            (new \DateTimeImmutable())->setTimestamp($d['em']),
            0 !== ($d['total'] & self::PARCIAL),
            $d['total'] & ~self::PARCIAL,
            bin2hex(substr($bytes, 10, 3)),
        );
    }

    /**
     * Resumo do que a lista diz: assembleia, entidade, abertura e, por linha, unidade, nome e CPF do cadastro (o CPF conta
     * mesmo na lista gerada sem ele). Muda se qualquer um mudar. "Votaram em cada pauta" só entra quando a lista o traz:
     * sem ele o resumo é o mesmo de antes da presença, e o código já impresso continua conferindo.
     *
     * @param list<PresenteNaLista>  $presentes
     * @param list<PresencaPorPauta> $porPauta
     */
    public function resumir(string $assembleia, string $entidade, ?\DateTimeImmutable $inicio, array $presentes, array $porPauta = []): string
    {
        $linhas = array_map(static fn (PresenteNaLista $p): array => [$p->identificacao, $p->nome, $p->cpf], $presentes);
        $conteudo = [$assembleia, $entidade, $inicio?->getTimestamp(), $linhas];
        if ([] !== $porPauta) {
            $conteudo[] = array_map(static fn (PresencaPorPauta $p): array => [$p->pauta, $p->votaram, $p->presentes], $porPauta);
        }
        $json = json_encode($conteudo, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);

        return substr(hash_hmac('sha256', 'voto-lista-de-presenca-resumo:' . $json, $this->segredo), 0, 6);
    }

    private function assinar(string $bytes): string
    {
        return substr(hash_hmac('sha256', 'voto-lista-de-presenca:' . $bytes, $this->segredo, true), 0, self::BYTES_DA_ASSINATURA);
    }

    private static function paraBase32(string $bytes): string
    {
        $bits = implode('', array_map(static fn (int $b): string => sprintf('%08b', $b), array_values((array) unpack('C*', $bytes))));

        return implode('', array_map(static fn (string $cinco): string => self::ALFABETO[(int) bindec($cinco)], str_split($bits, 5)));
    }

    /** Aceita minúsculas, espaços, sem traços, e O, I e L no lugar de 0 e 1. null se não tiver a forma do código. */
    private static function deBase32(string $texto): ?string
    {
        $limpo = strtoupper((string) preg_replace('/[\s-]+/', '', $texto));
        if (1 !== preg_match('/^' . self::PREFIXO . '([0-9A-Z]{32})$/D', $limpo, $achou)) {
            return null;
        }
        $corpo = strtr($achou[1], 'OIL', '011');
        if (\strlen($corpo) !== strspn($corpo, self::ALFABETO)) {
            return null;
        }
        $bits = implode('', array_map(static fn (string $c): string => sprintf('%05b', strpos(self::ALFABETO, $c)), str_split($corpo)));

        return implode('', array_map(static fn (string $oito): string => \chr((int) bindec($oito)), str_split($bits, 8)));
    }
}
