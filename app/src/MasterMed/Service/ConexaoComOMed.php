<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A ligação do BlueJus com a API do Med para as ordens do Master (spec master-med 7.0 e 7.2): o endereço base e o par
 * (identificador, segredo) com que o BlueJus assina. Só por variável de ambiente, nunca em código, tabela ou log. É
 * outro segredo, diferente do par com que o Med assina os fatos ({@see ChavesDaApiDeFatos}).
 *
 * Qualquer um dos três vazio (ou só com espaços), ou endereço fora de `https://` (fora o `http://` local do dev): não
 * configurada, nada é enviado e as ordens ficam pendentes.
 */
final class ConexaoComOMed
{
    private const ESPACOS = " \t\n\r\0\x0B\x0C";

    private const HOSTS_DO_DEV = ['localhost', '127.0.0.1'];

    private readonly string $url;

    private readonly string $idDaChave;

    private readonly string $segredo;

    public function __construct(
        #[Autowire(env: 'default::MED_API_URL')]
        ?string $url,
        #[Autowire(env: 'default::MED_ORDENS_CHAVE_ID')]
        ?string $idDaChave,
        #[Autowire(env: 'default::MED_ORDENS_SEGREDO')]
        #[\SensitiveParameter]
        ?string $segredo,
    ) {
        $this->url = self::esquemaEHostEmMinuscula(rtrim(trim((string) $url, self::ESPACOS), '/'));
        $this->idDaChave = trim((string) $idDaChave, self::ESPACOS);
        $this->segredo = trim((string) $segredo, self::ESPACOS);
    }

    /**
     * Esquema e host em minúscula (`HTTPS://Med.Exemplo` vira `https://med.exemplo`): o `scope` do `med.client` e a
     * conferência de {@see configurada()} comparam o mesmo texto.
     */
    private static function esquemaEHostEmMinuscula(string $url): string
    {
        if (preg_match('#^([A-Za-z][A-Za-z0-9+.-]*)://([^/:?\#@]*)(.*)$#sD', $url, $partes) !== 1) {
            return $url;
        }

        return strtolower($partes[1]) . '://' . strtolower($partes[2]) . $partes[3];
    }

    public function configurada(): bool
    {
        return $this->enderecoSeguro() && $this->idDaChave !== '' && $this->segredo !== '';
    }

    /**
     * Só `https://` com um host; `http://` só para `localhost` e `127.0.0.1` (o Med no dev). O mesmo critério do
     * `scope` do `med.client` (config/packages/master_med.yaml).
     */
    private function enderecoSeguro(): bool
    {
        $partes = parse_url($this->url);
        if ($partes === false || !isset($partes['scheme'], $partes['host']) || isset($partes['user']) || isset($partes['pass'])) {
            return false;
        }
        $esquema = strtolower($partes['scheme']);
        $host = strtolower($partes['host']);

        return ($esquema === 'https' && $host !== '') || ($esquema === 'http' && \in_array($host, self::HOSTS_DO_DEV, true));
    }

    /** O endereço base da API do Med, sem a barra do fim. */
    public function url(): string
    {
        return $this->url;
    }

    public function idDaChave(): string
    {
        return $this->idDaChave;
    }

    public function segredo(): string
    {
        return $this->segredo;
    }
}
