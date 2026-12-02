<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Ponto\Armazenamento\ChavesDePonto;
use App\Ponto\Repository\ConfiguracaoDoPontoRepository;
use App\Shared\Armazenamento\ArmazenamentoComPrefixo;
use App\Shared\Armazenamento\CategoriaComIsolamentoFisico;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Shared\Armazenamento\EscopoDeArquivo;
use App\Shared\Armazenamento\RemocaoAposTransacao;
use Psr\Log\LoggerInterface;

/**
 * Apaga as fotos das batidas faciais vencidas (M19.1, spec facial-sem-fornecedor-m19-1, PR 4, item 6), no job
 * `app:purgar-dados-expirados`.
 *
 * Escritório por escritório: lista só a pasta dele (`uploads/pastas/ponto-facial/<escritório>/`) e apaga as fotos cujo
 * mês, tirado do nome (`AAAA-MM-r<batida>.cifrado`), ficou mais de {@see \App\Ponto\Entity\ConfiguracaoDoPonto::mesesDaFotoFacial()}
 * meses para trás do mês corrente. Ex.: em dezembro de 2026, com 12 meses, saem as de novembro de 2025 para trás.
 * Vale também para quem desligou a opção depois: a foto que ficou some no prazo escolhido.
 *
 * Só LISTA pelo prefixo; quem apaga é a {@see RemocaoAposTransacao} (não há transação aqui: a foto não tem linha no
 * banco). Falha num escritório vai ao log e não para os outros.
 */
final readonly class PurgarFotosFaciaisVencidasUseCase
{
    public function __construct(
        private ConfiguracaoDoPontoRepository $configuracoes,
        private ArmazenamentoComPrefixo $prefixos,
        private RemocaoAposTransacao $remocao,
        private LoggerInterface $logger,
    ) {
    }

    /** Devolve quantas fotos saíram (no ensaio, quantas sairiam). */
    public function executar(\DateTimeImmutable $agora, bool $ensaio = false): int
    {
        $total = 0;
        foreach ($this->configuracoes->todasParaAPurgaDasFotosFaciais() as $configuracao) {
            $escritorioId = (int) $configuracao->getTenant()?->getId();
            if ($escritorioId <= 0) {
                continue;
            }
            $limite = $agora->modify('first day of this month')->modify(sprintf('-%d months', $configuracao->mesesDaFotoFacial()))->format('Y-m');

            try {
                $vencidas = $this->vencidas($escritorioId, $limite);
                if ($ensaio) {
                    $total += \count($vencidas);

                    continue;
                }
                $total += $this->remocao->remover($vencidas, 'purga das fotos faciais vencidas do Ponto')->removidos;
            } catch (\Throwable $falha) {
                $this->logger->error('Facial do Ponto: a purga das fotos vencidas falhou neste escritório; os outros seguem.', [
                    'escritorio' => $escritorioId,
                    'erro' => $falha::class,
                ]);
            }
        }

        return $total;
    }

    /** @return list<ChaveDeArquivo> as fotos do escritório com o mês antes do limite ('AAAA-MM'). */
    private function vencidas(int $escritorioId, string $limite): array
    {
        $vencidas = [];
        foreach ($this->prefixos->listar(EscopoDeArquivo::deTenant($escritorioId), CategoriaComIsolamentoFisico::PONTO_FOTO_FACIAL) as $chave) {
            $mes = ChavesDePonto::mesDaFotoFacial($chave);
            if ($mes !== null && $mes < $limite) {
                $vencidas[] = $chave;
            }
        }

        return $vencidas;
    }
}
