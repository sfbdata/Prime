<?php

declare(strict_types=1);

namespace App\Ponto\Service;

/**
 * Os campos do envio na batida (spec ponto-desenho-0811 §3 "Hora do servidor" e "Fila sem internet", §5 E13 e E14): o
 * identificador do envio, feito no navegador no toque e repetido em toda nova tentativa, e a hora do relógio do
 * aparelho. Os dois são opcionais: sem eles a batida segue como sempre (o atalho antigo e a página em cache continuam
 * funcionando).
 *
 * Na batida normal a hora oficial é a do servidor na chegada, um único instante por pedido, e a hora do aparelho fica só
 * como informação: inválida ou ausente, vira null e nunca recusa.
 *
 * Na batida guardada sem internet (`semInternet: true`, E14) vale a hora do aparelho, dentro de dois limites: no máximo
 * {@see self::TETO_DA_FILA_HORAS} horas antes da chegada (decisão do Coordenador de 09/11/2026) e no máximo
 * {@see self::TOLERANCIA_DO_RELOGIO_SEGUNDOS} segundos à frente dela; dentro da tolerância, vale a chegada. A batida
 * guardada em outra conta ou outro escritório volta 409, e a fila a mantém guardada: o controller confere isso logo
 * depois da autenticação ({@see self::deOutraConta()}), antes da permissão do escritório da sessão.
 *
 * Hora ancorada (spec `docs/specs/ponto-gps-melhor-leitura.md` §4.2): a tela pode mandar também `horaAncorada` (a hora
 * do servidor estimada pelo relógio de tempo decorrido, sem o relógio de parede do aparelho) e `deslocamentoDoServidor`
 * (o deslocamento medido quando a tela abriu). Os dois só valem juntos e só na batida guardada sem internet; um deles
 * ausente ou inválido, os dois são ignorados e vale a regra acima. Com os dois válidos, o momento escolhido sai da
 * tabela H1, H2 e H3 ({@see self::momentoDaFila()}), e os mesmos dois limites valem sobre ele. A divergência entre as
 * horas ({@see DivergenciaDeHora}) nunca recusa: vai junto do envio lido, para a trilha.
 */
final class EnvioDaBatida
{
    /** O teto de idade da batida guardada sem internet (P20, decisão do Coordenador de 09/11/2026). */
    public const TETO_DA_FILA_HORAS = 72;

    /** Quanto o relógio do aparelho pode estar à frente da hora oficial sem recusar a batida guardada. */
    public const TOLERANCIA_DO_RELOGIO_SEGUNDOS = 120;

    /** O maior deslocamento aceito entre o relógio do servidor e o do aparelho, em módulo: 10 anos de 365 dias. */
    public const DESLOCAMENTO_MAXIMO_MS = 10 * 365 * 24 * 3600 * 1000;

    public const MENSAGEM_ID_INVALIDO = 'Identificador do envio inválido.';
    public const MENSAGEM_JA_REGISTRADA = 'Esta batida já tinha sido registrada.';
    public const MENSAGEM_FILA_INCOMPLETA = 'A batida guardada sem internet chegou incompleta e não foi registrada.';
    public const MENSAGEM_OUTRA_CONTA = 'Esta batida foi guardada em outra conta ou escritório e não foi enviada.';
    public const MENSAGEM_FILA_VENCIDA = 'Esta batida ficou guardada sem internet por mais de %d horas e não pode mais ser enviada. Peça o esquecimento de registro do dia.';
    public const MENSAGEM_RELOGIO_ADIANTADO = 'O relógio deste aparelho está adiantado em relação à hora oficial, e a batida guardada sem internet não pôde ser enviada. Acerte o relógio e peça o esquecimento de registro do dia.';

    /** @var array<string, string> texto da constante => chave no catálogo `ponto_servidor` (idioma-ponto-php B2) */
    public const CHAVE_DO_TEXTO = [
        self::MENSAGEM_ID_INVALIDO => 'ponto_servidor.batida.envio.id_invalido',
        self::MENSAGEM_JA_REGISTRADA => 'ponto_servidor.batida.envio.ja_registrada',
        self::MENSAGEM_FILA_INCOMPLETA => 'ponto_servidor.batida.envio.fila_incompleta',
        self::MENSAGEM_OUTRA_CONTA => 'ponto_servidor.batida.envio.outra_conta',
        self::MENSAGEM_FILA_VENCIDA => 'ponto_servidor.batida.envio.fila_vencida',
        self::MENSAGEM_RELOGIO_ADIANTADO => 'ponto_servidor.batida.envio.relogio_adiantado',
    ];

    /** UUID v4, já em minúsculas. */
    private const FORMATO_DO_ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    /** O maior epoch em milissegundos com o ano em quatro dígitos (9999-12-31 23:59:59.999 UTC). */
    private const MAIOR_HORA_EM_MS = 253402300799999;

    /** A chave no catálogo de uma das constantes MENSAGEM_*; qualquer outro texto é erro de programação. */
    public static function chaveDe(string $texto): string
    {
        return self::CHAVE_DO_TEXTO[$texto] ?? throw new \LogicException(sprintf('Texto do envio sem chave no catálogo: "%s".', $texto));
    }

    /**
     * O texto de uma das constantes MENSAGEM_*, com a chave para o controller traduzir; `{horas}` na da fila vencida.
     *
     * @param array<string, string> $parametros
     */
    public static function texto(string $texto, array $parametros = []): TextoDoPonto
    {
        return TextoDoPonto::de(self::chaveDe($texto), $texto, $parametros);
    }

    /**
     * @param array<mixed> $dados        o JSON da batida
     * @param int          $usuarioId    a pessoa logada
     * @param int          $escritorioId o escritório atual da sessão
     */
    public function ler(array $dados, int $usuarioId, int $escritorioId, \DateTimeImmutable $chegada): EnvioLidoDaBatida
    {
        $idEnvio = $this->idEnvio($dados['idEnvio'] ?? null);
        if ($idEnvio === false) {
            return EnvioLidoDaBatida::recusado($chegada, new RecusaDoEnvio(422, self::texto(self::MENSAGEM_ID_INVALIDO)));
        }
        $horaAparelho = $this->horaAparelho($dados['horaAparelho'] ?? null);
        if (($dados['semInternet'] ?? false) !== true) {
            return new EnvioLidoDaBatida($chegada, $chegada, $idEnvio, $horaAparelho);
        }
        $conta = $dados['usuarioId'] ?? null;
        $escritorio = $dados['escritorioId'] ?? null;
        if ($idEnvio === null || $horaAparelho === null || !is_int($conta) || !is_int($escritorio)) {
            return EnvioLidoDaBatida::recusado($chegada, new RecusaDoEnvio(422, self::texto(self::MENSAGEM_FILA_INCOMPLETA)));
        }
        // Sem a hora ancorada, o escolhido é a hora do aparelho, como sempre; os limites valem sobre o escolhido.
        [$escolhido, $divergencia] = $this->momentoDaFila($dados, (int) $dados['horaAparelho'], $horaAparelho);
        $recusa = $this->deOutraConta($dados, $usuarioId, $escritorioId) ?? $this->recusaPelaHora($escolhido, $chegada);
        $momento = $escolhido > $chegada ? $chegada : $escolhido;

        return new EnvioLidoDaBatida($chegada, $momento, $idEnvio, $horaAparelho, semInternet: true, recusaDaFila: $recusa, divergenciaDeHora: $divergencia);
    }

    /**
     * O momento da batida guardada sem internet pela tabela da spec (`ponto-gps-melhor-leitura.md` §4.2), com a
     * divergência quando há. `corrigida` é a hora do aparelho mais o deslocamento medido na abertura da tela:
     *
     * - H1, `|corrigida - ancorada| <= 120 s`: vale a maior entre a corrigida e a ancorada (o momento); diverge só se o
     *   relógio do aparelho estava errado desde a abertura (`|aparelho - momento| > 120 s`);
     * - H2, `corrigida < ancorada - 120 s` (o relógio do aparelho foi atrasado depois da abertura): vale a ancorada;
     * - H3, `corrigida > ancorada + 120 s` (o relógio foi adiantado, ou o tempo decorrido parou com o aparelho dormindo):
     *   vale a hora do aparelho, como antes. O tempo decorrido pode parar, mas nunca corre mais que o real: a ancorada
     *   pode ficar para trás, nunca à frente, e trocar a hora do aparelho por ela inventaria um horário.
     *
     * Sem os dois campos válidos: a hora do aparelho e nenhuma divergência.
     *
     * @param array<mixed> $dados o JSON da batida
     *
     * @return array{\DateTimeImmutable, ?DivergenciaDeHora}
     */
    private function momentoDaFila(array $dados, int $aparelhoMs, \DateTimeImmutable $horaAparelho): array
    {
        $ancoradaMs = $dados['horaAncorada'] ?? null;
        $deslocamentoMs = $dados['deslocamentoDoServidor'] ?? null;
        if (!is_int($ancoradaMs)) {
            return [$horaAparelho, null];
        }
        $ancorada = $this->horaAparelho($ancoradaMs);
        if ($ancorada === null || !is_int($deslocamentoMs) || $deslocamentoMs > self::DESLOCAMENTO_MAXIMO_MS || $deslocamentoMs < -self::DESLOCAMENTO_MAXIMO_MS) {
            return [$horaAparelho, null];
        }

        $tolerancia = self::TOLERANCIA_DO_RELOGIO_SEGUNDOS * 1000;
        $corrigidaMs = $aparelhoMs + $deslocamentoMs;
        $diferenca = $corrigidaMs - $ancoradaMs;
        if ($diferenca > $tolerancia) {
            return [$horaAparelho, new DivergenciaDeHora($aparelhoMs, $ancoradaMs, $deslocamentoMs, DivergenciaDeHora::CASO_H3, DivergenciaDeHora::VALEU_APARELHO, $aparelhoMs)];
        }
        if ($diferenca < -$tolerancia) {
            return [$ancorada, new DivergenciaDeHora($aparelhoMs, $ancoradaMs, $deslocamentoMs, DivergenciaDeHora::CASO_H2, DivergenciaDeHora::VALEU_ANCORADA, $ancoradaMs)];
        }

        // H1: a maior entre a corrigida e a ancorada. A ancorada só erra para trás (aparelho dormindo, latência da carga):
        // com o relógio do aparelho sem mexer, a corrigida é a hora certa do servidor, e valer a ancorada 90 s atrasada
        // gravaria a batida 90 s antes do real, sem rastro. A corrigida fica a até 120 s da ancorada (válida aqui); se
        // mesmo assim não der uma hora possível, vale a ancorada.
        $momento = $corrigidaMs > $ancoradaMs ? $this->horaAparelho($corrigidaMs) : null;
        [$momentoMs, $escolhido, $valeu] = $momento !== null
            ? [$corrigidaMs, $momento, DivergenciaDeHora::VALEU_CORRIGIDA]
            : [$ancoradaMs, $ancorada, DivergenciaDeHora::VALEU_ANCORADA];
        // Diverge só se o relógio do aparelho estava errado desde a abertura: longe do momento escolhido.
        $diverge = abs($aparelhoMs - $momentoMs) > $tolerancia;

        return [$escolhido, $diverge ? new DivergenciaDeHora($aparelhoMs, $ancoradaMs, $deslocamentoMs, DivergenciaDeHora::CASO_H1, $valeu, $momentoMs) : null];
    }

    /**
     * A batida guardada sem internet em outra conta ou em outro escritório (409), lida só do que o pedido traz. Não
     * depende da permissão nem do escritório da sessão (que pode faltar): a sessão pode já estar em outro escritório,
     * sem o módulo de ponto, e a fila só mantém guardada a batida que volta 409. Conta ou escritório ausente ou inválido
     * não é "outra conta": cai na recusa da fila incompleta de {@see self::ler()}.
     *
     * @param array<mixed> $dados o JSON da batida
     */
    public function deOutraConta(array $dados, int $usuarioId, ?int $escritorioId): ?RecusaDoEnvio
    {
        if (($dados['semInternet'] ?? false) !== true) {
            return null;
        }
        $conta = $dados['usuarioId'] ?? null;
        $escritorio = $dados['escritorioId'] ?? null;
        $outra = (is_int($conta) && $conta !== $usuarioId) || (is_int($escritorio) && $escritorio !== $escritorioId);

        return $outra ? new RecusaDoEnvio(409, self::texto(self::MENSAGEM_OUTRA_CONTA)) : null;
    }

    /** A batida guardada além do teto de idade, ou com o relógio do aparelho adiantado além da tolerância. */
    private function recusaPelaHora(\DateTimeImmutable $horaAparelho, \DateTimeImmutable $chegada): ?RecusaDoEnvio
    {
        $atrasoEmMicrossegundos = self::microssegundos($chegada) - self::microssegundos($horaAparelho);
        if ($atrasoEmMicrossegundos > self::TETO_DA_FILA_HORAS * 3600 * 1_000_000) {
            return new RecusaDoEnvio(422, self::texto(self::MENSAGEM_FILA_VENCIDA, ['horas' => (string) self::TETO_DA_FILA_HORAS]));
        }
        if (-$atrasoEmMicrossegundos > self::TOLERANCIA_DO_RELOGIO_SEGUNDOS * 1_000_000) {
            return new RecusaDoEnvio(422, self::texto(self::MENSAGEM_RELOGIO_ADIANTADO));
        }

        return null;
    }

    /** O identificador em minúsculas; null quando não veio; false quando veio fora do formato. */
    private function idEnvio(mixed $valor): string|false|null
    {
        if ($valor === null) {
            return null;
        }
        if (!is_string($valor)) {
            return false;
        }
        $normalizado = strtolower(trim($valor));

        return preg_match(self::FORMATO_DO_ID, $normalizado) === 1 ? $normalizado : false;
    }

    /** O epoch em milissegundos do aparelho, no fuso padrão do PHP; null quando não é um inteiro possível. */
    private function horaAparelho(mixed $valor): ?\DateTimeImmutable
    {
        if (!is_int($valor) || $valor < 0 || $valor > self::MAIOR_HORA_EM_MS) {
            return null;
        }
        $instante = \DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%06d', intdiv($valor, 1000), ($valor % 1000) * 1000));

        return $instante === false ? null : $instante->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    /** O instante em microssegundos desde a época, sem os desvios de fuso e de horário de verão de `modify()`. */
    private static function microssegundos(\DateTimeImmutable $instante): int
    {
        return $instante->getTimestamp() * 1_000_000 + (int) $instante->format('u');
    }
}
