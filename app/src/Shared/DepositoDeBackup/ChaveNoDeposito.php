<?php

declare(strict_types=1);

namespace App\Shared\DepositoDeBackup;

use App\Shared\Armazenamento\Exception\ChaveDeArquivoInvalida;

/**
 * A chave do ZIP de backup no depósito remoto: `core/backups/t/{escritório}/{nome}` (spec
 * `backup-e-exportacao-de-dados.md`, seção 9). Função pura.
 *
 * O prefixo é só dos backups e fica fora de `core/t/` e `core/g/`, que são do espelho: é ele que separa o que o
 * depósito pode apagar do acervo, e é nele que a regra de expiração do bucket se apoia.
 */
final class ChaveNoDeposito
{
    /** O único prefixo em que o depósito lê, grava e apaga. */
    public const PREFIXO = 'core/backups/';

    private const FORMATO_DO_NOME = '/\A[0-9a-f]{32}\.zip\z/';
    private const FORMATO_DA_CHAVE = '~\Acore/backups/t/[1-9][0-9]{0,9}/[0-9a-f]{32}\.zip\z~';

    private function __construct()
    {
    }

    /** Um nome novo, aleatório: nada do escritório nem da pessoa aparece nele. */
    public static function novoNome(): string
    {
        return bin2hex(random_bytes(16)) . '.zip';
    }

    /** O nome tem a forma dos que o depósito cunha? (O nome do ZIP que ficou no disco tem a mesma forma: ela não diz onde ele está.) */
    public static function ehNomeDoDeposito(string $nome): bool
    {
        return preg_match(self::FORMATO_DO_NOME, $nome) === 1;
    }

    /** @throws ChaveDeArquivoInvalida */
    public static function de(int $tenantId, string $nome): string
    {
        $chave = self::PREFIXO . 't/' . $tenantId . '/' . $nome;
        self::exigir($chave);

        return $chave;
    }

    /**
     * Recusa tudo o que não for exatamente um ZIP de backup de um escritório.
     *
     * @throws ChaveDeArquivoInvalida
     */
    public static function exigir(string $chave): void
    {
        if (preg_match(self::FORMATO_DA_CHAVE, $chave) !== 1) {
            throw new ChaveDeArquivoInvalida('Chave fora do depósito de backups: o depósito só atende ' . self::PREFIXO . 't/{escritório}/{nome}.zip.');
        }
    }
}
