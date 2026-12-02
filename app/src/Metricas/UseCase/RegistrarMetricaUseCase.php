<?php

declare(strict_types=1);

namespace App\Metricas\UseCase;

use App\Metricas\Enum\TipoDeMetrica;
use App\Metricas\Repository\MetricaDiaRepository;
use App\Metricas\Service\ModuloDaTela;
use Psr\Clock\ClockInterface;

/**
 * Soma 1 na contagem do dia (spec docs/specs/metricas-e-consentimento-login-v137.md §3). Quem dispara: POST /metricas,
 * público, mandado pelo public/js/metricas.js.
 *
 * O servidor não confia no navegador: tipo e chave são conferidos aqui. Fora da regra, não grava e devolve false (o
 * controller responde 204 do mesmo jeito, para quem manda lixo não aprender o que vale).
 *   acesso e erro: sem chave (qualquer chave enviada é ignorada);
 *   tela: o caminho vira o nome do módulo (ModuloDaTela);
 *   conversao: só os nomes da lista;
 *   origem: [a-z0-9_-], de 1 a 24 caracteres.
 * O dia é o de America/Sao_Paulo.
 */
final class RegistrarMetricaUseCase
{
    public const CONVERSOES = ['Pedido de espaço', 'Assinatura de espaço', 'Conta criada'];
    private const ORIGEM = '/^[a-z0-9_-]{1,24}$/';
    private const FUSO = 'America/Sao_Paulo';

    public function __construct(
        private readonly MetricaDiaRepository $metricas,
        private readonly ModuloDaTela $modulos,
        private readonly ClockInterface $clock,
    ) {
    }

    public function executar(?string $tipo, ?string $chave): bool
    {
        $tipoDaMetrica = TipoDeMetrica::tryFrom((string) $tipo);
        if ($tipoDaMetrica === null) {
            return false;
        }
        $chaveFinal = $this->chaveValida($tipoDaMetrica, (string) $chave);
        if ($chaveFinal === null) {
            return false;
        }
        $this->metricas->somarUm($this->hoje(), $tipoDaMetrica, $chaveFinal);

        return true;
    }

    private function chaveValida(TipoDeMetrica $tipo, string $chave): ?string
    {
        return match ($tipo) {
            TipoDeMetrica::Acesso, TipoDeMetrica::Erro => '',
            TipoDeMetrica::Tela => $this->modulos->doCaminho($chave),
            TipoDeMetrica::Conversao => \in_array($chave, self::CONVERSOES, true) ? $chave : null,
            TipoDeMetrica::Origem => preg_match(self::ORIGEM, $chave) === 1 ? $chave : null,
        };
    }

    private function hoje(): \DateTimeImmutable
    {
        $agora = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone(self::FUSO));

        return new \DateTimeImmutable($agora->format('Y-m-d'));
    }
}
