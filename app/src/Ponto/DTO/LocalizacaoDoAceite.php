<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

use App\AssinaturaEletronica\DTO\LocalizacaoDoSignatario;
use App\AssinaturaEletronica\Exception\AcaoRecusada;
use App\Ponto\Exception\AssinaturaDaFolhaRecusadaException;

/**
 * A localização do aceite da folha assinado com selfie (spec ponto-folha-code128-e-selfie, M16.1, §4): latitude,
 * longitude e precisão no mesmo formato e com os mesmos limites da Assinatura de documentos
 * ({@see LocalizacaoDoSignatario::deJson()}: texto decimal com 8, 8 e 2 casas), e o horário em que o navegador leu a
 * posição (`em`, ISO 8601), levado ao fuso do servidor e cortado no segundo, como a coluna `localizacao_em`.
 *
 * O horário só vale se não estiver no futuro (tolerância de 2 min, o relógio do aparelho pode estar adiantado) nem
 * mais de 30 min antes do recebimento: fora disso, a assinatura é recusada.
 */
final readonly class LocalizacaoDoAceite
{
    public const TOLERANCIA_NO_FUTURO_SEGUNDOS = 120;
    public const IDADE_MAXIMA_SEGUNDOS = 1800;
    private const ISO = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/D';

    public function __construct(
        public string $latitude,
        public string $longitude,
        public string $precisao,
        public \DateTimeImmutable $lidaEm,
    ) {
    }

    /**
     * O campo oculto `localizacao` da janela: `{latitude, longitude, precisao, em}`.
     *
     * @throws AssinaturaDaFolhaRecusadaException JSON fora do formato, número fora dos limites, horário inválido ou
     *                                            fora da janela de 2 min no futuro a 30 min no passado
     */
    public static function doEnvio(string $json, \DateTimeImmutable $recebidoEm): self
    {
        $dados = json_decode($json, true);
        if (!\is_array($dados)) {
            throw AssinaturaDaFolhaRecusadaException::por(AssinaturaDaFolhaRecusadaException::LOCALIZACAO_INVALIDA);
        }
        try {
            $posicao = LocalizacaoDoSignatario::deJson($dados);
        } catch (AcaoRecusada $recusa) {
            throw AssinaturaDaFolhaRecusadaException::por(AssinaturaDaFolhaRecusadaException::LOCALIZACAO_INVALIDA, $recusa);
        }
        $lidaEm = self::horarioDe($dados['em'] ?? null, $recebidoEm);

        return new self(self::semZeroNegativo($posicao->latitude), self::semZeroNegativo($posicao->longitude), $posicao->precisao, $lidaEm);
    }

    /** "-0.00000000" vira "0.00000000", como o banco devolve a coluna: senão a linha não conferiria com o selo. */
    private static function semZeroNegativo(string $decimal): string
    {
        return preg_match('/^-0\.0+$/D', $decimal) === 1 ? substr($decimal, 1) : $decimal;
    }

    /** "latitude, longitude" com 5 casas e ponto, como a Assinatura de documentos (desenho L727). */
    public function texto(): string
    {
        return LocalizacaoDoSignatario::textoDe($this->latitude, $this->longitude);
    }

    /** @throws AssinaturaDaFolhaRecusadaException */
    private static function horarioDe(mixed $valor, \DateTimeImmutable $recebidoEm): \DateTimeImmutable
    {
        if (!\is_string($valor) || preg_match(self::ISO, $valor) !== 1) {
            throw AssinaturaDaFolhaRecusadaException::por(AssinaturaDaFolhaRecusadaException::LOCALIZACAO_INVALIDA);
        }
        try {
            $lida = (new \DateTimeImmutable($valor))->setTimezone($recebidoEm->getTimezone());
        } catch (\Exception $invalido) {
            throw AssinaturaDaFolhaRecusadaException::por(AssinaturaDaFolhaRecusadaException::LOCALIZACAO_INVALIDA, $invalido);
        }
        $lida = $lida->setTime((int) $lida->format('H'), (int) $lida->format('i'), (int) $lida->format('s'));
        $diferenca = $lida->getTimestamp() - $recebidoEm->getTimestamp();
        if ($diferenca > self::TOLERANCIA_NO_FUTURO_SEGUNDOS || $diferenca < -self::IDADE_MAXIMA_SEGUNDOS) {
            throw AssinaturaDaFolhaRecusadaException::por(AssinaturaDaFolhaRecusadaException::LOCALIZACAO_DESATUALIZADA);
        }

        return $lida;
    }
}
