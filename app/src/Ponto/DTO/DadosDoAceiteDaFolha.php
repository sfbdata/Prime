<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

use App\Ponto\Entity\AceiteDaFolhaDoPonto;
use App\Ponto\Entity\FolhaEmitidaDoPonto;
use App\Ponto\Enum\SituacaoDoAceiteDaFolha;
use App\Ponto\Service\CodigoDaFolha;

/**
 * O que o aceite mensal da folha atesta, na forma canônica que o HMAC sela (spec ponto-desenho-0811, E16, decisão 14):
 * o escritório, a pessoa, a competência e o número do aceite, o código BJF da folha emitida vista, a situação
 * (`concordo` ou `ressalva`), o texto da ressalva (nulo no concordo), quando foi aceito, o IP e o navegador.
 *
 * A forma canônica é um JSON com as chaves sempre na mesma ordem, sem escapar acentos nem barras, como
 * {@see DadosDaFolhaEmitida}: o mesmo dado gera sempre o mesmo texto, então o HMAC gravado confere enquanto nada mudar.
 * A folha emitida e o aceite são selados com a mesma chave (finalidade `ponto-folha`); o marcador `tipo` é o que separa
 * um do outro, e o leitor de cada um recusa o texto do outro. O leitor só aceita o formato e o tipo que conhece, com as
 * chaves e os tipos certos e a ressalva coerente com a situação; o resto é recusado.
 *
 * Formato 2 (spec ponto-folha-code128-e-selfie, M16.1, §4): as mesmas chaves e, no fim, `selfie_sha256`, `latitude`,
 * `longitude`, `precisao` e `localizacao_em`, nulas quando a assinatura não pediu selfie. O aceite antigo (formato 1)
 * continua valendo: o leitor aceita os dois e guarda o formato lido, para a forma canônica sair igual ao texto selado.
 */
final readonly class DadosDoAceiteDaFolha
{
    /** O formato dos aceites novos. O 1 (sem a selfie e a localização) é o dos aceites de antes da M16.1 e continua lido. */
    public const FORMATO = 2;
    public const FORMATO_SEM_SELFIE = 1;
    public const TIPO = 'aceite-folha';
    private const CHAVES = ['formato', 'tipo', 'escritorio_id', 'pessoa_id', 'ano', 'mes', 'numero', 'codigo_folha_vista', 'situacao', 'ressalva', 'aceito_em', 'ip', 'navegador'];
    /** As chaves que o formato 2 acrescenta no fim (spec ponto-folha-code128-e-selfie, M16.1, §4): nulas sem selfie. */
    private const CHAVES_DA_SELFIE = ['selfie_sha256', 'latitude', 'longitude', 'precisao', 'localizacao_em'];

    public function __construct(
        public int $escritorioId,
        public int $pessoaId,
        public int $ano,
        public int $mes,
        public int $numero,
        public string $codigoDaFolhaVista,
        public SituacaoDoAceiteDaFolha $situacao,
        public ?string $ressalva,
        public \DateTimeImmutable $aceitoEm,
        public ?string $ip,
        public ?string $navegador,
        public ?string $selfieSha256 = null,
        public ?LocalizacaoDoAceite $localizacao = null,
        public int $formato = self::FORMATO,
    ) {
        if (($selfieSha256 === null) !== ($localizacao === null)) {
            throw new \LogicException('A selfie e a localização do aceite vão juntas no selo.');
        }
        if ($formato === self::FORMATO_SEM_SELFIE && $selfieSha256 !== null) {
            throw new \LogicException('O formato 1 do aceite não tem selfie.');
        }
    }

    /**
     * Os dados de um aceite novo sobre a folha emitida vista, montados antes da entidade (o selo vem antes da linha).
     * Escritório, pessoa e competência saem da folha vista, como na entidade. Os valores entram como chegam: quem grava
     * corta o navegador e apara a ressalva antes de montar. Com selfie, o sha256 do JPEG regravado e a localização.
     *
     * @throws \LogicException folha vista de escritório ou pessoa ainda sem id
     */
    public static function daAssinatura(FolhaEmitidaDoPonto $folhaVista, int $numero, SituacaoDoAceiteDaFolha $situacao, ?string $ressalva, \DateTimeImmutable $aceitoEm, ?string $ip, ?string $navegador, ?string $selfieSha256 = null, ?LocalizacaoDoAceite $localizacao = null): self
    {
        $escritorioId = $folhaVista->getTenant()?->getId() ?? throw new \LogicException('O aceite sai de uma folha de escritório já gravado.');
        $pessoaId = $folhaVista->getUser()->getId() ?? throw new \LogicException('O aceite sai de uma folha de pessoa já gravada.');

        return new self($escritorioId, $pessoaId, $folhaVista->getAno(), $folhaVista->getMes(), $numero, $folhaVista->getCodigo(), $situacao, $ressalva, $aceitoEm, $ip, $navegador, $selfieSha256, $localizacao);
    }

    /**
     * Os dados associados da cifra da selfie do aceite ({@see \App\AssinaturaEletronica\Service\CofreDaSelfie::cifrarComContexto()}):
     * escritório, pessoa, competência e número do aceite. O marcador `ponto-aceite` separa do contexto do signatário
     * da Assinatura de documentos: o arquivo de um nunca abre como o do outro.
     */
    public static function contextoDaSelfie(int $escritorioId, int $pessoaId, int $ano, int $mes, int $numero): string
    {
        return sprintf('|ponto-aceite|escritorio:%d|pessoa:%d|competencia:%04d-%02d|aceite:%d', $escritorioId, $pessoaId, $ano, $mes, $numero);
    }

    /** O contexto da selfie de um aceite já montado: o mesmo na gravação e na leitura, porque sai da entidade. */
    public static function contextoDaSelfieDo(AceiteDaFolhaDoPonto $aceite): string
    {
        $escritorioId = $aceite->getTenant()?->getId() ?? throw new \LogicException('A selfie do aceite é de um escritório já gravado.');
        $pessoaId = $aceite->getUser()->getId() ?? throw new \LogicException('A selfie do aceite é de uma pessoa já gravada.');

        return self::contextoDaSelfie($escritorioId, $pessoaId, $aceite->getAno(), $aceite->getMes(), $aceite->getNumero());
    }

    public function canonico(): string
    {
        $valores = [
            $this->formato, self::TIPO, $this->escritorioId, $this->pessoaId, $this->ano, $this->mes, $this->numero,
            $this->codigoDaFolhaVista, $this->situacao->value, $this->ressalva, $this->aceitoEm->format(\DATE_ATOM),
            $this->ip, $this->navegador,
        ];
        if ($this->formato === self::FORMATO_SEM_SELFIE) {
            return self::json(array_combine(self::CHAVES, $valores));
        }
        $local = $this->localizacao;

        return self::json(array_combine(array_merge(self::CHAVES, self::CHAVES_DA_SELFIE), array_merge($valores, [
            $this->selfieSha256, $local?->latitude, $local?->longitude, $local?->precisao, $local?->lidaEm->format(\DATE_ATOM),
        ])));
    }

    /** @param array<string, mixed> $mapa */
    private static function json(array $mapa): string
    {
        return json_encode($mapa, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
    }

    /**
     * @throws \UnexpectedValueException quando o texto não é a forma canônica de um formato conhecido (1 ou 2) deste
     *                                   tipo (outro número, outro tipo, outras chaves, tipos trocados, ressalva
     *                                   incoerente com a situação, selfie sem localização ou o contrário)
     */
    public static function deCanonico(string $canonico): self
    {
        $dados = json_decode($canonico, true);
        $formato = \is_array($dados) ? ($dados['formato'] ?? null) : null;
        $chaves = $formato === self::FORMATO_SEM_SELFIE ? self::CHAVES : array_merge(self::CHAVES, self::CHAVES_DA_SELFIE);
        if (!\is_array($dados) || !\in_array($formato, [self::FORMATO_SEM_SELFIE, self::FORMATO], true) || array_keys($dados) !== $chaves || $dados['tipo'] !== self::TIPO) {
            throw new \UnexpectedValueException('Dados do aceite da folha fora do formato canônico.');
        }
        self::exigirTipos($dados);
        $situacao = self::situacaoDe($dados['situacao'], $dados['ressalva']);
        [$sha256, $localizacao] = $formato === self::FORMATO ? self::selfieDe($dados) : [null, null];

        return new self(
            $dados['escritorio_id'],
            $dados['pessoa_id'],
            $dados['ano'],
            $dados['mes'],
            $dados['numero'],
            $dados['codigo_folha_vista'],
            $situacao,
            $dados['ressalva'],
            self::dataDe($dados['aceito_em']),
            $dados['ip'],
            $dados['navegador'],
            $sha256,
            $localizacao,
            $formato,
        );
    }

    /**
     * A selfie e a localização do formato 2: as cinco nulas (aceite sem selfie) ou as cinco preenchidas, o sha256 em
     * hexadecimal minúsculo e os números como a Assinatura de documentos os grava (8, 8 e 2 casas).
     *
     * @param array<mixed> $dados
     *
     * @return array{?string, ?LocalizacaoDoAceite}
     *
     * @throws \UnexpectedValueException
     */
    private static function selfieDe(array $dados): array
    {
        $partes = array_map(static fn (string $chave): mixed => $dados[$chave], self::CHAVES_DA_SELFIE);
        if ($partes === [null, null, null, null, null]) {
            return [null, null];
        }
        [$sha256, $latitude, $longitude, $precisao, $em] = $partes;
        $certos = \is_string($sha256) && preg_match('/^[0-9a-f]{64}$/D', $sha256) === 1
            && self::decimal($latitude, 8) && self::decimal($longitude, 8) && self::decimal($precisao, 2) && \is_string($em);
        if (!$certos) {
            throw new \UnexpectedValueException('Selfie e localização do aceite da folha fora do formato canônico.');
        }

        return [$sha256, new LocalizacaoDoAceite($latitude, $longitude, $precisao, self::dataDe($em))];
    }

    /** @phpstan-assert-if-true string $valor */
    private static function decimal(mixed $valor, int $casas): bool
    {
        return \is_string($valor) && preg_match('/^-?\d{1,8}\.\d{' . $casas . '}$/D', $valor) === 1;
    }

    /**
     * @param array<mixed> $dados
     *
     * @throws \UnexpectedValueException
     */
    private static function exigirTipos(array $dados): void
    {
        $certos = self::idValido($dados['escritorio_id']) && self::idValido($dados['pessoa_id']) && self::idValido($dados['numero'])
            && is_int($dados['ano']) && $dados['ano'] >= 1000 && $dados['ano'] <= 9999
            && is_int($dados['mes']) && $dados['mes'] >= 1 && $dados['mes'] <= 12
            && is_string($dados['codigo_folha_vista']) && CodigoDaFolha::temFormato($dados['codigo_folha_vista'])
            && is_string($dados['situacao']) && is_string($dados['aceito_em'])
            && self::textoOuNulo($dados['ressalva']) && self::textoOuNulo($dados['ip']) && self::textoOuNulo($dados['navegador']);
        if (!$certos) {
            throw new \UnexpectedValueException('Dados do aceite da folha com tipos fora do formato canônico.');
        }
    }

    private static function idValido(mixed $valor): bool
    {
        return is_int($valor) && $valor >= 1;
    }

    private static function textoOuNulo(mixed $valor): bool
    {
        return $valor === null || is_string($valor);
    }

    /**
     * A situação conhecida e a ressalva coerente com ela, pela mesma regra da entidade: texto não vazio e com até 1.000
     * caracteres na ressalva, nulo no concordo.
     *
     * @throws \UnexpectedValueException
     */
    private static function situacaoDe(string $valor, ?string $ressalva): SituacaoDoAceiteDaFolha
    {
        $situacao = SituacaoDoAceiteDaFolha::tryFrom($valor) ?? throw new \UnexpectedValueException('Situação do aceite da folha desconhecida.');
        try {
            AceiteDaFolhaDoPonto::exigirRessalvaCoerente($situacao, $ressalva);
        } catch (\DomainException $incoerente) {
            throw new \UnexpectedValueException('Ressalva do aceite da folha incoerente com a situação.', 0, $incoerente);
        }

        return $situacao;
    }

    /** A data em DATE_ATOM, exatamente como a forma canônica escreve (sem data que o PHP "acerta" sozinho). */
    private static function dataDe(string $iso): \DateTimeImmutable
    {
        $data = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $iso);
        if ($data === false || $data->format(\DATE_ATOM) !== $iso) {
            throw new \UnexpectedValueException('Data do aceite da folha inválida.');
        }

        return $data;
    }
}
