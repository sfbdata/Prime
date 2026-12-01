<?php

declare(strict_types=1);

namespace App\ServiceDesk\UseCase;

use App\Master\Repository\ConfiguracaoGlobalRepository;
use App\ServiceDesk\DTO\AtendimentoCobradoOutput;
use App\ServiceDesk\DTO\PainelDoServiceDeskOutput;
use App\ServiceDesk\DTO\ServicoDoServiceDeskOutput;
use App\ServiceDesk\Enum\ChaveDaCobranca;
use App\ServiceDesk\Repository\MovimentoDeSaldoRepository;
use App\ServiceDesk\Repository\ServicoDoServiceDeskRepository;
use Psr\Clock\ClockInterface;

/**
 * Monta o estado da aba Service Desk do Financeiro do Master: as cinco chaves (com o padrão onde o Master ainda não
 * gravou: só "cobrar" desligada), os serviços na ordem da tela e os atendimentos cobrados (dado real do razão do saldo,
 * de todos os escritórios; o mês é o corrente no fuso de São Paulo). Só leitura; quem chama garante que é Master.
 */
final class ConsultarPainelDoServiceDeskUseCase
{
    /** Quantas linhas "Atendimentos cobrados" mostra. */
    public const LIMITE_DA_LISTA = 50;

    public function __construct(
        private readonly ConfiguracaoGlobalRepository $configuracoes,
        private readonly ServicoDoServiceDeskRepository $servicos,
        private readonly MovimentoDeSaldoRepository $movimentos,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(): PainelDoServiceDeskOutput
    {
        $linha = $this->configuracoes->buscarUnica();
        $chaves = [];
        foreach (ChaveDaCobranca::cases() as $chave) {
            $chaves[$chave->value] = $linha?->getCobrancaDoServiceDesk($chave->value) ?? $chave->padrao();
        }

        $fuso = new \DateTimeZone('America/Sao_Paulo');
        $inicio = $this->relogio->now()->setTimezone($fuso)->modify('first day of this month')->setTime(0, 0);
        // As datas do razão são gravadas no fuso do PHP: os limites do mês vão nesse mesmo fuso.
        $dados = $this->movimentos->atendimentosCobradosParaOMaster(
            $inicio->setTimezone(new \DateTimeZone(date_default_timezone_get())),
            $inicio->modify('+1 month')->setTimezone(new \DateTimeZone(date_default_timezone_get())),
            self::LIMITE_DA_LISTA,
        );

        return new PainelDoServiceDeskOutput(
            $chaves,
            array_map(ServicoDoServiceDeskOutput::daEntidade(...), $this->servicos->listar()),
            $dados['faturadoCentavos'],
            $dados['pagosNoMes'],
            $dados['aReceberCentavos'],
            $dados['aguardando'],
            array_map(static fn (array $a): AtendimentoCobradoOutput => new AtendimentoCobradoOutput(
                $a['id'],
                $a['criadoEm']->setTimezone($fuso)->format('Y-m-d'),
                $a['conta'],
                $a['servico'],
                $a['forma'],
                $a['valorCentavos'],
                $a['situacao'],
            ), $dados['atendimentos']),
        );
    }
}
