<?php

declare(strict_types=1);

namespace App\Master\Service;

use App\Master\Exception\ConfiguracaoRecusada;
use App\Ponto\Facial\AjustesDaFacial;
use Symfony\Component\Mime\Address;

/**
 * Catálogo das configurações globais do Master (desenho 05 Perfis 1.2 VS 25.10.26, `cgGrupos` e `DEF`): grupos,
 * campos, padrões e as regras de cada valor. A tela e o UseCase leem daqui; os rótulos saem do catálogo de
 * traduções (master.config.*).
 *
 * Dois campos têm outra fonte e não são gravados na ConfiguracaoGlobal: `freeGb` (cota do Plano Free) e `aviso`
 * (faixa de Alerta do espaço). O catálogo só os descreve e valida.
 */
final class CatalogoDeConfiguracoes
{
    public const TEXTO = 'text';
    public const EMAIL = 'email';
    public const NUMERO = 'number';
    public const OPCOES = 'select';
    public const DATA_HORA = 'datetime-local';

    public const CAMPO_GOOGLE_ADS_ID = 'googleAdsId';
    public const CAMPO_GOOGLE_ADS_ROTULO = 'googleAdsRotulo';

    public const CAMPO_FREE_GB = 'freeGb';
    public const CAMPO_AVISO = 'aviso';

    /** Formato do `datetime-local` do navegador. */
    public const FORMATO_DATA_HORA = 'Y-m-d\TH:i';

    /**
     * Grupo => campos, na ordem do desenho. Cada campo: tipo, padrão e, conforme o tipo, `min`/`max` (número; `casas` diz quantas decimais ele aceita),
     * `opcoes` (lista de chaves aceitas) ou `max` (tamanho do texto); `formato` (regex) vale para texto que pode ficar em branco. `ajuda` marca os campos com texto de apoio.
     *
     * @var array<string, array<string, array{tipo: string, padrao: string, min?: int|float, max?: int|float, casas?: int, opcoes?: list<string>, ajuda?: bool, formato?: string}>>
     */
    private const GRUPOS = [
        'identidade' => [
            'nome' => ['tipo' => self::TEXTO, 'padrao' => 'BlueJus', 'max' => 60],
            'remetente' => ['tipo' => self::EMAIL, 'padrao' => 'nao-responda@bluejus.com.br', 'max' => 180, 'ajuda' => true],
            'suporte' => ['tipo' => self::EMAIL, 'padrao' => 'bluejus.86@gmail.com', 'max' => 180],
        ],
        'contas' => [
            'cadastro' => ['tipo' => self::OPCOES, 'padrao' => 'on', 'opcoes' => ['on', 'convite', 'off']],
            self::CAMPO_FREE_GB => ['tipo' => self::NUMERO, 'padrao' => '10', 'min' => 1, 'max' => 100000],
            self::CAMPO_AVISO => ['tipo' => self::NUMERO, 'padrao' => '90', 'min' => 1, 'max' => 100],
        ],
        'seguranca' => [
            'sessao' => ['tipo' => self::NUMERO, 'padrao' => '480', 'min' => 5, 'max' => 43200],
            'tentativas' => ['tipo' => self::NUMERO, 'padrao' => '5', 'min' => 1, 'max' => 50],
            'dois' => ['tipo' => self::OPCOES, 'padrao' => 'master', 'opcoes' => ['master', 'prim', 'todos', 'opc']],
            'retencao' => ['tipo' => self::NUMERO, 'padrao' => '365', 'min' => 30, 'max' => 3650],
            'avisoLoginNovo' => ['tipo' => self::OPCOES, 'padrao' => 'on', 'opcoes' => ['on', 'off']],
        ],
        'regiao' => [
            'idioma' => ['tipo' => self::OPCOES, 'padrao' => 'pt-BR', 'opcoes' => ['pt-BR', 'en', 'es']],
            'fuso' => ['tipo' => self::OPCOES, 'padrao' => 'America/Sao_Paulo', 'opcoes' => ['America/Sao_Paulo', 'America/Manaus', 'America/Rio_Branco', 'America/Noronha']],
        ],
        'manutencao' => [
            'manut' => ['tipo' => self::TEXTO, 'padrao' => '', 'max' => 300, 'ajuda' => true],
            'manutAte' => ['tipo' => self::DATA_HORA, 'padrao' => ''],
        ],
        'googleAds' => [
            // Vazio desliga a tag do Google Ads em todas as páginas (spec cookies-google-ads-m6-2, §3).
            self::CAMPO_GOOGLE_ADS_ID => ['tipo' => self::TEXTO, 'padrao' => '', 'max' => 20, 'formato' => '/^AW-\d{6,15}$/D', 'ajuda' => true],
            self::CAMPO_GOOGLE_ADS_ROTULO => ['tipo' => self::TEXTO, 'padrao' => '', 'max' => 64, 'formato' => '/^[A-Za-z0-9_-]{1,64}$/D', 'ajuda' => true],
        ],
        'pontoFacial' => [
            // Spec facial-sem-fornecedor-m19-1, seção 7. O padrão do limiar é o ComparacaoFacial::LIMIAR_PADRAO.
            AjustesDaFacial::CAMPO_LIMIAR => ['tipo' => self::NUMERO, 'padrao' => '0.363', 'min' => AjustesDaFacial::LIMIAR_MINIMO, 'max' => AjustesDaFacial::LIMIAR_MAXIMO, 'casas' => 3, 'ajuda' => true],
            AjustesDaFacial::CAMPO_QUADROS => ['tipo' => self::NUMERO, 'padrao' => '12', 'min' => AjustesDaFacial::QUADROS_MINIMOS, 'max' => AjustesDaFacial::QUADROS_MAXIMOS, 'ajuda' => true],
        ],
    ];

    /**
     * Padrões que dependem de configuração do ambiente: `sessao` (parâmetro `app.sessao_padrao_minutos`) e `remetente`
     * (o endereço do MAILER_FROM; o Master só muda se editar). O catálogo segue estático; quem tem o container (leitor,
     * consulta e salvar do Master) passa isto a `padroes()`/`grupos()`/`normalizar()`. Argumento ausente, nada a sobrepor.
     *
     * @return array<string, string>
     */
    public static function sobreposicoes(?int $sessaoPadraoMinutos, ?string $mailerFrom = null): array
    {
        $sobrepor = [];
        if ($sessaoPadraoMinutos !== null) {
            $sobrepor['sessao'] = (string) $sessaoPadraoMinutos;
        }
        $endereco = self::enderecoDoMailerFrom($mailerFrom);
        if ($endereco !== null) {
            $sobrepor['remetente'] = $endereco;
        }

        return $sobrepor;
    }

    /** O endereço (sem o nome) do MAILER_FROM; inválido ou vazio, nulo (vale o padrão estático). */
    private static function enderecoDoMailerFrom(?string $mailerFrom): ?string
    {
        if ($mailerFrom === null || trim($mailerFrom) === '') {
            return null;
        }
        try {
            return Address::create($mailerFrom)->getAddress();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, string> $sobrepor chave => padrão que vale no lugar do estático
     *
     * @return array<string, array<string, array{tipo: string, padrao: string, min?: int|float, max?: int|float, casas?: int, opcoes?: list<string>, ajuda?: bool, formato?: string}>>
     */
    public static function grupos(array $sobrepor = []): array
    {
        $grupos = self::GRUPOS;
        foreach ($grupos as $grupo => $campos) {
            foreach ($campos as $chave => $campo) {
                if (array_key_exists($chave, $sobrepor)) {
                    $grupos[$grupo][$chave]['padrao'] = $sobrepor[$chave];
                }
            }
        }

        return $grupos;
    }

    /**
     * @param array<string, string> $sobrepor chave => padrão que vale no lugar do estático
     *
     * @return array<string, string> chave => padrão, todos os campos
     */
    public static function padroes(array $sobrepor = []): array
    {
        $padroes = [];
        foreach (self::GRUPOS as $campos) {
            foreach ($campos as $chave => $campo) {
                $padroes[$chave] = $sobrepor[$chave] ?? $campo['padrao'];
            }
        }

        return $padroes;
    }

    /** @return list<string> as chaves que a ConfiguracaoGlobal grava (as demais têm outra fonte) */
    public static function chavesGravadas(): array
    {
        return array_values(array_diff(array_keys(self::padroes()), [self::CAMPO_FREE_GB, self::CAMPO_AVISO]));
    }

    /**
     * Valida o pedido inteiro e devolve os valores normalizados (texto aparado, número como inteiro em texto). Chave
     * que falta cai no padrão; chave desconhecida é recusada.
     *
     * @param array<mixed>          $entrada
     * @param array<string, string> $sobrepor padrões do ambiente que valem no lugar dos estáticos
     *
     * @return array<string, string>
     */
    public static function normalizar(array $entrada, array $sobrepor = []): array
    {
        $padroes = self::padroes($sobrepor);
        foreach (array_keys($entrada) as $chave) {
            if (!array_key_exists((string) $chave, $padroes)) {
                throw new ConfiguracaoRecusada('Configuração desconhecida.');
            }
        }

        $valores = [];
        foreach (self::GRUPOS as $campos) {
            foreach ($campos as $chave => $campo) {
                $bruto = $entrada[$chave] ?? $padroes[$chave];
                if (!is_string($bruto) && !is_int($bruto)) {
                    throw new ConfiguracaoRecusada('Valor inválido.');
                }
                $valores[$chave] = self::normalizarCampo($chave, $campo, trim((string) $bruto));
            }
        }

        return $valores;
    }

    /**
     * @param array{tipo: string, padrao: string, min?: int|float, max?: int|float, casas?: int, opcoes?: list<string>, ajuda?: bool, formato?: string} $campo
     */
    private static function normalizarCampo(string $chave, array $campo, string $valor): string
    {
        return match ($campo['tipo']) {
            self::NUMERO => isset($campo['casas'])
                ? self::decimal($chave, (float) ($campo['min'] ?? 0), (float) ($campo['max'] ?? 0), $campo['casas'], $valor)
                : self::numero($chave, (int) ($campo['min'] ?? 0), (int) ($campo['max'] ?? 0), $valor),
            self::OPCOES => self::opcao($chave, $campo['opcoes'] ?? [], $valor),
            self::EMAIL => self::email((int) ($campo['max'] ?? 0), $valor),
            self::DATA_HORA => self::dataHora($valor),
            default => isset($campo['formato'])
                ? self::textoFormatado($chave, $campo['formato'], $valor)
                : self::texto($chave, $campo['padrao'], (int) ($campo['max'] ?? 0), $valor),
        };
    }

    private static function numero(string $chave, int $min, int $max, string $valor): string
    {
        if (!preg_match('/^\d{1,9}$/', $valor) || (int) $valor < $min || (int) $valor > $max) {
            throw new ConfiguracaoRecusada(sprintf('Informe um número de %d a %d em "%s".', $min, $max, $chave), $chave);
        }

        return (string) (int) $valor;
    }

    /** Aceita ponto ou vírgula e grava com ponto e todas as casas ("0,4" vira "0.400"). */
    private static function decimal(string $chave, float $min, float $max, int $casas, string $valor): string
    {
        $valor = str_replace(',', '.', $valor);
        if (preg_match('/^\d{1,4}(\.\d{1,' . $casas . '})?$/D', $valor) !== 1 || (float) $valor < $min || (float) $valor > $max) {
            throw new ConfiguracaoRecusada(sprintf('Informe um número de %s a %s em "%s".', number_format($min, $casas, ',', '.'), number_format($max, $casas, ',', '.'), $chave), $chave);
        }

        return number_format((float) $valor, $casas, '.', '');
    }

    /** @param list<string> $opcoes */
    private static function opcao(string $chave, array $opcoes, string $valor): string
    {
        if (!in_array($valor, $opcoes, true)) {
            throw new ConfiguracaoRecusada(sprintf('Opção inválida em "%s".', $chave));
        }

        return $valor;
    }

    private static function email(int $max, string $valor): string
    {
        if ($valor === '' || mb_strlen($valor) > $max || filter_var($valor, \FILTER_VALIDATE_EMAIL) === false) {
            throw new ConfiguracaoRecusada('Informe um e-mail válido.');
        }

        return $valor;
    }

    /** Em branco vale: sem prazo. */
    private static function dataHora(string $valor): string
    {
        if ($valor === '') {
            return '';
        }

        $data = \DateTimeImmutable::createFromFormat('!' . self::FORMATO_DATA_HORA, $valor);
        if ($data === false || $data->format(self::FORMATO_DATA_HORA) !== $valor) {
            throw new ConfiguracaoRecusada('Informe uma data e hora válidas.');
        }

        return $valor;
    }

    /** Em branco vale (desliga); preenchido, tem de casar com o formato. */
    private static function textoFormatado(string $chave, string $formato, string $valor): string
    {
        if ($valor !== '' && preg_match($formato, $valor) !== 1) {
            throw new ConfiguracaoRecusada(sprintf('Formato inválido em "%s".', $chave));
        }

        return $valor;
    }

    private static function texto(string $chave, string $padrao, int $max, string $valor): string
    {
        if ($valor === '' && $padrao !== '') {
            throw new ConfiguracaoRecusada(sprintf('Preencha "%s".', $chave));
        }
        if (mb_strlen($valor) > $max) {
            throw new ConfiguracaoRecusada(sprintf('Use até %d caracteres em "%s".', $max, $chave));
        }

        if ($chave === 'nome' && preg_match('/[\x00-\x1F\x7F<>"\\\\\[\]]/u', $valor) === 1) {
            throw new ConfiguracaoRecusada('O nome não pode ter aspas, colchetes, sinais de menor e maior, barra invertida nem quebra de linha.');
        }

        return $valor;
    }
}
