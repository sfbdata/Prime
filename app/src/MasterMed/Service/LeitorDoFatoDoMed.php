<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\Exception\FatoRecusado;

/**
 * Lê o corpo de um fato do Med (spec master-med 7.1): um objeto JSON com EXATAMENTE `versao`, `id`, `tipo`,
 * `aconteceuEm` e `dados`; `versao` 1, `id` igual ao cabeçalho `X-Bluejus-Mensagem`, `aconteceuEm` no formato do
 * instante e `dados` na lista fechada do tipo ({@see ListaFechadaDosFatos}). Qualquer desvio lança {@see FatoRecusado}.
 */
final class LeitorDoFatoDoMed
{
    /** O tipo gravado no recibo quando o corpo não traz um tipo legível. */
    public const TIPO_DESCONHECIDO = 'desconhecido';

    private const ENVELOPE = ['versao', 'id', 'tipo', 'aconteceuEm', 'dados'];

    public function __construct(private readonly ListaFechadaDosFatos $listaFechada)
    {
    }

    public function ler(string $corpo, string $idDaMensagem): FatoDoMed
    {
        $envelope = $this->envelopeDo($corpo);
        $versao = $envelope['versao'];
        if ($versao !== 1) {
            throw new FatoRecusado(FatoRecusado::VERSAO_INVALIDA, 'versao');
        }
        if ($envelope['id'] !== $idDaMensagem) {
            throw new FatoRecusado(FatoRecusado::CORPO_INVALIDO, 'id');
        }
        $tipo = $envelope['tipo'];
        if (!\is_string($tipo) || !$this->listaFechada->conhece($tipo)) {
            throw new FatoRecusado(FatoRecusado::TIPO_DESCONHECIDO, 'tipo');
        }
        $aconteceuEm = \is_string($envelope['aconteceuEm']) ? InstanteDoMed::instante($envelope['aconteceuEm']) : null;
        if ($aconteceuEm === null || !$envelope['dados'] instanceof \stdClass) {
            throw new FatoRecusado(FatoRecusado::CORPO_INVALIDO, $aconteceuEm === null ? 'aconteceuEm' : 'dados');
        }

        return new FatoDoMed($idDaMensagem, $versao, $tipo, $aconteceuEm, $this->listaFechada->validar($tipo, $envelope['dados']));
    }

    /**
     * Para o recibo de uma recusa: o tipo recebido (só letras minúsculas, dígitos, `_` e `.`, cortado em 40) ou
     * `desconhecido`, e o `aconteceuEm` quando legível. Nunca lança.
     *
     * @return array{0: string, 1: ?\DateTimeImmutable}
     */
    public function legivelParaORecibo(string $corpo): array
    {
        try {
            $objeto = json_decode($corpo, false, 32, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [self::TIPO_DESCONHECIDO, null];
        }
        $tipo = $objeto instanceof \stdClass ? ($objeto->tipo ?? null) : null;
        $aconteceuEm = $objeto instanceof \stdClass ? ($objeto->aconteceuEm ?? null) : null;
        $tipoLegivel = \is_string($tipo) && preg_match('/^[a-z0-9_.]+$/D', $tipo) === 1 ? mb_substr($tipo, 0, 40) : self::TIPO_DESCONHECIDO;

        return [$tipoLegivel, \is_string($aconteceuEm) ? InstanteDoMed::instante($aconteceuEm) : null];
    }

    /** @return array<string, mixed> o envelope com as cinco chaves, nem mais nem menos */
    private function envelopeDo(string $corpo): array
    {
        try {
            $objeto = json_decode($corpo, false, 32, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new FatoRecusado(FatoRecusado::CORPO_INVALIDO, 'corpo');
        }
        if (!$objeto instanceof \stdClass) {
            throw new FatoRecusado(FatoRecusado::CORPO_INVALIDO, 'corpo');
        }
        $envelope = get_object_vars($objeto);
        foreach (array_keys($envelope) as $chave) {
            if (!\in_array((string) $chave, self::ENVELOPE, true)) {
                throw new FatoRecusado(FatoRecusado::CORPO_INVALIDO, (string) $chave);
            }
        }
        foreach (self::ENVELOPE as $chave) {
            if (!\array_key_exists($chave, $envelope)) {
                throw new FatoRecusado(FatoRecusado::CORPO_INVALIDO, $chave);
            }
        }

        return $envelope;
    }
}
