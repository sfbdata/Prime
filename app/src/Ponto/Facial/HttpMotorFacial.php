<?php

declare(strict_types=1);

namespace App\Ponto\Facial;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * O cliente do serviço `facial` (M19.1, spec `docs/specs/facial-sem-fornecedor-m19-1.md`, seção 3), no molde do
 * `HttpValidadorDeCadeia`. Cliente HTTP nomeado `ponto_facial.client` (`config/packages/ponto_facial.yaml`): 5 s de
 * teto e nenhum redirecionamento.
 *
 * Configuração: `PONTO_FACIAL_URL` e `PONTO_FACIAL_TOKEN`, sem os espaços das pontas (também o `\x0C`); vazia ou só com
 * espaços = não configurado (a {@see EscolhaDoMotorFacial} entrega o {@see MotorFacialNaoConfigurado}).
 *
 * O pedido: `POST /analisar` com `Authorization: Bearer <token>` e o JSON `{"desafio": lado, "quadros": [base64]}`.
 * Quantidade de quadros fora de 6 a 12, ou quadro acima de 60 KB, nem é enviado: volta `quadros_invalidos`.
 *
 * As respostas:
 * - `200` com `ok: true`, o vetor de 128 números e `vida.passou: true`: {@see ResultadoFacial::aprovado()};
 * - `200` com `ok: false` e um motivo do protocolo: {@see ResultadoFacial::recusado()};
 * - qualquer outra coisa (falha de transporte, tempo esgotado, `5xx`, `4xx`, JSON ruim, `200` fora do protocolo):
 *   {@see ResultadoFacial::indisponivel()}, nunca exceção, para a batida seguir pelo sistema (decisão P2). `5xx` e
 *   falha de transporte avisam no log; o resto é erro do nosso lado e vai como erro.
 *
 * A consulta de pose (`POST /pose`, {@see self::pose()}) tem prazo próprio de 2 s e só escreve no log no nível de
 * depuração: a tela chama até 3 vezes por segundo, e a falha que importa aparece na análise.
 *
 * O log leva só rota, quantidade de quadros, situação, motivo e tempo; nunca quadro, vetor, token ou corpo da resposta.
 */
final class HttpMotorFacial implements MotorFacial
{
    /** Os espaços das pontas que saem da URL e do token: os do `trim()` padrão e o `\x0C` (avanço de página). */
    public const ESPACOS = " \t\n\r\0\x0B\x0C";

    private const ROTA = '/analisar';

    private const ROTA_DA_POSE = '/pose';

    /** O prazo da consulta de pose, em segundos: depois disso a resposta já não serve para guiar a pessoa. */
    private const PRAZO_DA_POSE = 2;

    private readonly string $url;

    private readonly string $token;

    public function __construct(
        #[Target('ponto_facial.client')]
        private readonly HttpClientInterface $http,
        private readonly LoggerInterface $logger,
        #[Autowire(env: 'PONTO_FACIAL_URL')]
        string $url,
        #[Autowire(env: 'PONTO_FACIAL_TOKEN')]
        #[\SensitiveParameter]
        string $token,
    ) {
        $this->url = rtrim(trim($url, self::ESPACOS), '/');
        $this->token = trim($token, self::ESPACOS);
    }

    public function configurado(): bool
    {
        return $this->url !== '' && $this->token !== '';
    }

    public function analisar(string $lado, array $quadrosJpeg): ResultadoFacial
    {
        self::exigirLado($lado);
        $contexto = ['rota' => self::ROTA, 'quadros' => \count($quadrosJpeg)];
        if (!$this->configurado()) {
            $this->logger->info('Serviço facial não configurado: nenhum pedido enviado.', $contexto);

            return ResultadoFacial::indisponivel();
        }
        if (!self::quadrosNoProtocolo($quadrosJpeg)) {
            $this->logger->info('Serviço facial: quadros fora do protocolo, não enviados.', $contexto);

            return ResultadoFacial::recusado(ResultadoFacial::MOTIVO_QUADROS_INVALIDOS);
        }

        $inicio = hrtime(true);
        $resposta = $this->enviar($lado, $quadrosJpeg, $contexto, $inicio);
        if ($resposta === null) {
            return ResultadoFacial::indisponivel();
        }
        [$situacao, $corpo, $tipo] = $resposta;

        return $this->interpretar($situacao, self::json($corpo, $tipo), $contexto + ['situacao' => $situacao, 'ms' => self::ms($inicio)]);
    }

    public function pose(string $lado, string $quadroJpeg): PoseDoRosto
    {
        self::exigirLado($lado);
        if (!$this->configurado()) {
            return new PoseDoRosto(ResultadoFacial::MOTIVO_INDISPONIVEL);
        }
        if ($quadroJpeg === '' || \strlen($quadroJpeg) > self::QUADRO_MAXIMO) {
            return new PoseDoRosto(ResultadoFacial::MOTIVO_QUADROS_INVALIDOS);
        }

        try {
            $resposta = $this->http->request('POST', $this->url . self::ROTA_DA_POSE, [
                'headers' => ['Authorization' => 'Bearer ' . $this->token],
                'json' => ['desafio' => $lado, 'quadro' => base64_encode($quadroJpeg)],
                'timeout' => self::PRAZO_DA_POSE,
                'max_duration' => self::PRAZO_DA_POSE,
            ]);
            $situacao = $resposta->getStatusCode();
            $json = self::json($resposta->getContent(false), $resposta->getHeaders(false)['content-type'][0] ?? '');
        } catch (ExceptionInterface $falha) {
            $this->logger->debug('Serviço facial: consulta de pose sem resposta.', ['rota' => self::ROTA_DA_POSE, 'falha' => $falha::class]);

            return new PoseDoRosto(ResultadoFacial::MOTIVO_INDISPONIVEL);
        }

        return self::poseDoProtocolo($situacao, $json);
    }

    /**
     * Qualquer resposta fora do protocolo é indisponível, inclusive o 404 da imagem do serviço que ainda não tem a rota.
     *
     * @param array<mixed>|null $json
     */
    private static function poseDoProtocolo(int $situacao, ?array $json): PoseDoRosto
    {
        $pose = $json['pose'] ?? null;
        if ($situacao === 200 && \is_string($pose) && \in_array($pose, self::POSES, true)) {
            return PoseDoRosto::doServico($pose, $json['rosto'] ?? null);
        }

        return new PoseDoRosto($situacao === 400 && ($json['erro'] ?? null) === 'quadro_invalido'
            ? ResultadoFacial::MOTIVO_QUADROS_INVALIDOS
            : ResultadoFacial::MOTIVO_INDISPONIVEL);
    }

    private static function exigirLado(string $lado): void
    {
        if (!\in_array($lado, self::LADOS, true)) {
            throw new \InvalidArgumentException(\sprintf('Lado fora do protocolo do serviço facial: "%s".', $lado));
        }
    }

    /**
     * O `POST` do protocolo. Falha de transporte, tempo esgotado ou URL que o cliente HTTP recusa: nulo, com aviso no
     * log (nunca a exceção, que derrubaria a batida).
     *
     * @param list<string>         $quadrosJpeg
     * @param array<string, mixed> $contexto
     *
     * @return array{int, string, string}|null situação, corpo e `Content-Type` da resposta
     */
    private function enviar(string $lado, array $quadrosJpeg, array $contexto, int $inicio): ?array
    {
        try {
            $resposta = $this->http->request('POST', $this->url . self::ROTA, [
                'headers' => ['Authorization' => 'Bearer ' . $this->token],
                'json' => ['desafio' => $lado, 'quadros' => array_map(base64_encode(...), $quadrosJpeg)],
            ]);

            return [$resposta->getStatusCode(), $resposta->getContent(false), $resposta->getHeaders(false)['content-type'][0] ?? ''];
        } catch (ExceptionInterface $falha) {
            $this->logger->warning('Serviço facial fora do ar ou sem resposta a tempo.', $contexto + [
                'ms' => self::ms($inicio),
                'falha' => $falha::class,
            ]);

            return null;
        }
    }

    /**
     * O resultado do protocolo, ou indisponível.
     *
     * @param array<mixed>|null    $json
     * @param array<string, mixed> $contexto
     */
    private function interpretar(int $situacao, ?array $json, array $contexto): ResultadoFacial
    {
        if ($situacao === 200 && $json !== null) {
            $resultado = self::doProtocolo($json);
            if ($resultado !== null) {
                $this->logger->info('Serviço facial: análise feita.', $contexto + ['motivo' => $resultado->motivo]);

                return $resultado;
            }
        }
        $contexto += ['erro' => \is_string($json['erro'] ?? null) ? mb_substr($json['erro'], 0, 64) : null];
        if ($situacao >= 500) {
            $this->logger->warning('Serviço facial indisponível por enquanto.', $contexto);
        } else {
            $this->logger->error('Serviço facial: resposta de erro do nosso lado (cliente ou configuração) ou fora do protocolo.', $contexto);
        }

        return ResultadoFacial::indisponivel();
    }

    /** @param array<mixed> $json */
    private static function doProtocolo(array $json): ?ResultadoFacial
    {
        $ok = $json['ok'] ?? null;
        if ($ok === false) {
            $motivo = $json['motivo'] ?? null;

            return \is_string($motivo) && \in_array($motivo, ResultadoFacial::MOTIVOS_DO_SERVICO, true)
                ? ResultadoFacial::recusado($motivo)
                : null;
        }
        $vida = $json['vida'] ?? null;
        if ($ok !== true || !\is_array($vida) || ($vida['passou'] ?? null) !== true) {
            return null;
        }
        $vetor = self::vetor($json['vetor'] ?? null);

        return $vetor === null ? null : ResultadoFacial::aprovado($vetor);
    }

    /** @return list<float>|null os 128 números finitos, ou nulo se não for isso */
    private static function vetor(mixed $valor): ?array
    {
        if (!\is_array($valor) || !array_is_list($valor) || \count($valor) !== ResultadoFacial::TAMANHO_DO_VETOR) {
            return null;
        }
        $vetor = [];
        foreach ($valor as $numero) {
            if ((!\is_int($numero) && !\is_float($numero)) || !is_finite((float) $numero)) {
                return null;
            }
            $vetor[] = (float) $numero;
        }

        return $vetor;
    }

    /** @param list<string> $quadrosJpeg */
    private static function quadrosNoProtocolo(array $quadrosJpeg): bool
    {
        $quantidade = \count($quadrosJpeg);
        if ($quantidade < self::QUADROS_MINIMOS || $quantidade > self::QUADROS_MAXIMOS) {
            return false;
        }
        foreach ($quadrosJpeg as $quadro) {
            if ($quadro === '' || \strlen($quadro) > self::QUADRO_MAXIMO) {
                return false;
            }
        }

        return true;
    }

    /** @return array<mixed>|null o corpo como JSON, ou nulo se não for JSON */
    private static function json(string $corpo, string $tipo): ?array
    {
        if (!str_starts_with(strtolower(trim($tipo)), 'application/json')) {
            return null;
        }
        try {
            $json = json_decode($corpo, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_array($json) ? $json : null;
    }

    private static function ms(int $inicio): int
    {
        return intdiv(hrtime(true) - $inicio, 1_000_000);
    }
}
