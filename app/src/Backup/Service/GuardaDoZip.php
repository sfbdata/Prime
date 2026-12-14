<?php

declare(strict_types=1);

namespace App\Backup\Service;

use App\Backup\Armazenamento\ChavesDeBackup;
use App\Backup\DTO\ZipNoDeposito;
use App\Backup\Entity\PedidoDeBackup;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Shared\Armazenamento\Exception\FalhaNoTemporario;
use App\Shared\Armazenamento\FonteDeConteudo;
use App\Shared\Armazenamento\RemocaoAposTransacao;
use App\Shared\Armazenamento\ResultadoDaRemocao;
use App\Shared\DepositoDeBackup\ChaveNoDeposito;
use App\Shared\DepositoDeBackup\DepositoDeBackup;
use App\Shared\DepositoDeBackup\FalhaNoDeposito;
use Psr\Log\LoggerInterface;

/**
 * Onde mora o ZIP de um backup: no depósito remoto (R2) ou, quando ele não está configurado ou falhou, no disco (spec
 * backup-e-exportacao-de-dados, seção 9).
 *
 * O pedido guarda só o nome do arquivo, e a {@see ChaveDeArquivo} dele (escritório + nome) identifica o ZIP nos dois
 * lugares. Não há coluna dizendo em qual: quem lê pergunta primeiro ao disco e depois ao depósito, e quem apaga apaga
 * nos dois. Assim o ZIP que já estava no disco antes do depósito continua valendo.
 */
final class GuardaDoZip
{
    public function __construct(
        private readonly ArmazenamentoDeArquivos $armazenamento,
        private readonly RemocaoAposTransacao $remocao,
        private readonly DepositoDeBackup $deposito,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Guarda o ZIP montado e devolve o nome dele. Só volta com o ZIP conferido no destino: quem chama pode descartar o
     * temporário depois. Falha no depósito não perde o backup, o ZIP fica no disco.
     *
     * @return array{nome: string, tamanhoBytes: int}
     */
    public function guardar(PedidoDeBackup $pedido, string $caminhoDoZip, string $sha256): array
    {
        if ($this->deposito->estaConfigurado()) {
            try {
                return $this->guardarNoDeposito($pedido, $caminhoDoZip, $sha256);
            } catch (\Throwable $e) {
                // Qualquer falha, e não só a do R2: perder o backup por causa do depósito nunca é aceitável.
                $this->logger->error('Backup {id} não foi ao depósito e ficou no disco: {erro}', [
                    'id'   => $pedido->getId(),
                    'erro' => $e instanceof FalhaNoDeposito ? $e->getMessage() : $e::class,
                ]);
            }
        }

        $armazenado = $this->armazenamento->gravar(
            ChavesDeBackup::novoZip($pedido),
            FonteDeConteudo::deArquivoLocal($caminhoDoZip, consumirOrigem: true),
        );

        return ['nome' => $armazenado->chave->nome, 'tamanhoBytes' => $armazenado->tamanhoBytes];
    }

    public function estaNoDisco(ChaveDeArquivo $zip): bool
    {
        return $this->armazenamento->existe($zip);
    }

    /**
     * O tamanho do ZIP no depósito, ou null quando ele não está lá (ou não há depósito).
     *
     * @throws FalhaNoDeposito quando não foi possível perguntar
     */
    public function tamanhoNoDeposito(ChaveDeArquivo $zip): ?int
    {
        if (!$this->deposito->estaConfigurado() || !ChaveNoDeposito::ehNomeDoDeposito($zip->nome)) {
            return null;
        }

        return $this->deposito->tamanhoDe(self::chaveRemota($zip));
    }

    /** @throws FalhaNoDeposito quando não foi possível perguntar */
    public function noDeposito(PedidoDeBackup $pedido): ?ZipNoDeposito
    {
        $zip     = ChavesDeBackup::zip($pedido);
        $tamanho = $this->tamanhoNoDeposito($zip);

        return $tamanho === null ? null : new ZipNoDeposito(self::chaveRemota($zip), $tamanho, (string) $pedido->getSha256());
    }

    /**
     * Apaga os ZIPs do disco e do depósito. Só depois do COMMIT, como a {@see RemocaoAposTransacao}, e com a mesma
     * política: nunca lança, e o que não saiu vai para o log e para o resultado.
     *
     * @param iterable<ChaveDeArquivo> $zips
     */
    public function apagar(iterable $zips, string $contexto): ResultadoDaRemocao
    {
        $removidos = 0;
        $ficaram   = [];
        foreach ($zips as $zip) {
            $doDisco    = $this->remocao->remover([$zip], $contexto);
            $doDeposito = $doDisco->removidos === 0 ? $this->apagarDoDeposito($zip, $contexto) : null;
            $removidos += $doDisco->removidos + (int) $doDeposito;
            if (!$doDisco->completa() || $doDeposito === false) {
                $ficaram[] = $zip->comoTexto();
            }
        }

        return new ResultadoDaRemocao($removidos, $ficaram);
    }

    /** @return array{nome: string, tamanhoBytes: int} */
    private function guardarNoDeposito(PedidoDeBackup $pedido, string $caminhoDoZip, string $sha256): array
    {
        $zip     = @fopen($caminhoDoZip, 'rb');
        $tamanho = @filesize($caminhoDoZip);
        if ($zip === false || $tamanho === false) {
            throw new FalhaNoTemporario('Não foi possível ler o ZIP do backup.');
        }

        try {
            $nome = ChaveNoDeposito::novoNome();
            $this->deposito->enviar(self::chaveRemota(ChavesDeBackup::zipPorNome($pedido, $nome)), $zip, $tamanho, $sha256);

            return ['nome' => $nome, 'tamanhoBytes' => $tamanho];
        } finally {
            fclose($zip);
        }
    }

    /** True: apagou. Null: não havia o que apagar. False: ficou lá, ou não deu para saber. */
    private function apagarDoDeposito(ChaveDeArquivo $zip, string $contexto): ?bool
    {
        try {
            if (!ChaveNoDeposito::ehNomeDoDeposito($zip->nome)) {
                return null;
            }
            // Sem configuração isto lança: um ZIP que não está no disco e não dá para procurar não conta como apagado.
            $chave = self::chaveRemota($zip);
            if ($this->deposito->tamanhoDe($chave) === null) {
                return null;
            }
            $this->deposito->excluir($chave);

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('ZIP de backup não removido do depósito; a expiração do bucket o recolhe: {chave} ({erro})', [
                'chave'    => $zip->comoTexto(),
                'contexto' => $contexto,
                'erro'     => $e->getMessage(),
            ]);

            return false;
        }
    }

    private static function chaveRemota(ChaveDeArquivo $zip): string
    {
        return ChaveNoDeposito::de($zip->escopo->tenantIdObrigatorio(), $zip->nome);
    }
}
