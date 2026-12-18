<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Shared\Armazenamento\AreaTemporariaPrivada;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\ArquivoArmazenado;
use App\Shared\Armazenamento\FonteDeConteudo;
use App\Shared\Armazenamento\RemocaoAposTransacao;
use App\Shared\Armazenamento\Sha256DeArquivo;
use App\Shared\Doctrine\Transacao\TransacaoComArquivoNovo;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Armazenamento\TiposDeArquivoRecebido;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\SituacaoDoAnexo;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Meta\MidiaNaMeta;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Service\CofreDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Baixa da Meta o arquivo de um anexo recebido e o guarda no armazenamento do escritório (roda no worker).
 *
 * 1. Só anexo ainda `baixando`: a fila pode entregar o pedido duas vezes.
 * 2. Pede à Meta o endereço da mídia (vale 5 minutos; nova tentativa pede outro) e baixa para um temporário privado,
 *    até 100 MB.
 * 3. Confere o sha256 que a Meta informou e o tipo pelo CONTEÚDO: hash diferente ou tipo fora da lista
 *    (`TiposDeArquivoRecebido`) recusa o arquivo, marca o anexo como `falha` e registra na trilha.
 * 4. Grava pela fábrica do domínio (`ChavesDeWhatsapp`) e confirma pela `TransacaoComArquivoNovo`: se o COMMIT
 *    comprovadamente não aconteceu, o arquivo novo sai. Se o anexo foi apagado durante o download (PR 2.4a), o arquivo
 *    novo também sai e o anexo continua apagado.
 *
 * Meta fora do ar, limite de chamadas ou erro do servidor dela: a exceção sobe e a fila tenta de novo. Mídia que a
 * Meta não tem mais, ou conexão desligada: o anexo fica `falha`.
 */
final readonly class BaixarMidiaDoWhatsappUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private ConexaoWhatsappRepository $conexoes,
        private CofreDoWhatsapp $cofre,
        private ClienteDaMeta $meta,
        private ArmazenamentoDeArquivos $armazenamento,
        private TransacaoComArquivoNovo $transacao,
        private TrilhaDoWhatsapp $trilha,
        private LoggerInterface $logger,
        private RemocaoAposTransacao $remocao,
    ) {
    }

    public function executar(int $anexoId): void
    {
        $anexo = $this->em->find(AnexoDoWhatsapp::class, $anexoId);
        if (!$anexo instanceof AnexoDoWhatsapp || SituacaoDoAnexo::Baixando !== $anexo->getSituacao() || null === $anexo->getMediaIdMeta()) {
            return;
        }
        $tenant = $anexo->getTenant();
        $conexao = null === $tenant ? null : $this->conexoes->doEscritorio($tenant);
        if (null === $conexao || !$conexao->estaConectada()) {
            $this->recusar($anexo, 'sem_conexao');

            return;
        }

        $area = AreaTemporariaPrivada::criar('whatsappmidia');
        try {
            $this->baixarEGuardar($anexo, $conexao, $area->caminho() . '/midia');
        } finally {
            $area->liberar();
        }
    }

    /** Confere o arquivo baixado (hash da Meta e tipo pelo conteúdo) e só então o guarda por chave. */
    private function baixarEGuardar(AnexoDoWhatsapp $anexo, ConexaoWhatsapp $conexao, string $destino): void
    {
        $midia = $this->baixar($anexo, $conexao, $destino);
        if (null === $midia) {
            return;
        }

        $sha256 = Sha256DeArquivo::deArquivoLocal($destino);
        if (null !== $midia->sha256 && !self::mesmoHash($midia->sha256, $sha256)) {
            $this->recusar($anexo, 'hash_diferente');

            return;
        }
        $mime = TiposDeArquivoRecebido::medir($destino);
        $extensao = TiposDeArquivoRecebido::extensaoDe($mime);
        if (null === $mime || null === $extensao) {
            $this->recusar($anexo, 'tipo_recusado', $mime);

            return;
        }

        $armazenado = $this->armazenamento->gravar(
            ChavesDeWhatsapp::novoAnexo($anexo, $extensao),
            FonteDeConteudo::deArquivoLocal($destino, consumirOrigem: true),
        );
        $this->guardar($anexo, $armazenado, $mime, $sha256);
    }

    private function guardar(AnexoDoWhatsapp $anexo, ArquivoArmazenado $armazenado, string $mime, string $sha256): void
    {
        $guardado = $this->transacao->executar(
            function () use ($anexo, $armazenado, $mime, $sha256): bool {
                // Trava a linha e relê: o anexo apagado enquanto baixava (PR 2.4a: "Apagar aqui", apagar o arquivo,
                // B6) não volta a existir.
                $this->em->refresh($anexo, LockMode::PESSIMISTIC_WRITE);
                if (SituacaoDoAnexo::Baixando !== $anexo->getSituacao()) {
                    return false;
                }
                $anexo->disponibilizar($armazenado->chave->nome, $armazenado->tamanhoBytes, $mime, $sha256);

                return true;
            },
            static fn (): array => [$armazenado->chave],
            'whatsapp: anexo recebido',
        );
        if (!$guardado) {
            // O banco já confirmou sem nenhuma linha apontando para o arquivo novo: ele sai agora.
            $this->remocao->remover([$armazenado->chave], 'whatsapp: anexo apagado durante o download');
        }
    }

    /**
     * Pede a URL à Meta e baixa para `$destino`. Falha passageira sobe (a fila tenta de novo); a definitiva recusa o
     * anexo e devolve nulo.
     */
    private function baixar(AnexoDoWhatsapp $anexo, ConexaoWhatsapp $conexao, string $destino): ?MidiaNaMeta
    {
        try {
            $acesso = $this->cofre->acessoDe($conexao);
            $midia = $this->meta->localizarMidia($acesso, (string) $anexo->getMediaIdMeta());
            $this->meta->baixarMidia($acesso, $midia, $destino, TiposDeArquivoRecebido::LIMITE_BYTES);

            return $midia;
        } catch (FalhaNaMeta $falha) {
            if ($falha->passageira()) {
                throw $falha;
            }
            $this->logger->warning('Mídia do WhatsApp não baixada.', ['anexo' => $anexo->getId(), 'codigo' => $falha->codigo]);
            $this->recusar($anexo, 'meta_' . $falha->codigo);

            return null;
        }
    }

    /**
     * A fila desistiu do download (as tentativas acabaram, por exemplo com a Meta fora do ar): o anexo que ainda está
     * baixando vira `falha`, com o motivo na trilha, em vez de ficar baixando para sempre.
     */
    public function desistir(int $anexoId): void
    {
        $anexo = $this->em->find(AnexoDoWhatsapp::class, $anexoId);
        if ($anexo instanceof AnexoDoWhatsapp && SituacaoDoAnexo::Baixando === $anexo->getSituacao()) {
            $this->recusar($anexo, 'tentativas_esgotadas');
        }
    }

    /** O anexo fica `falha` e a trilha registra o motivo (sem conteúdo nenhum do arquivo). */
    private function recusar(AnexoDoWhatsapp $anexo, string $motivo, ?string $mime = null): void
    {
        $this->em->wrapInTransaction(function () use ($anexo, $motivo, $mime): void {
            $anexo->falhar();
            $tenant = $anexo->getTenant();
            \assert(null !== $tenant);
            $dados = ['anexo_id' => $anexo->getId(), 'motivo' => $motivo];
            if (null !== $mime) {
                $dados['tipo'] = mb_substr($mime, 0, 100);
            }
            $this->trilha->acrescentar(
                $tenant,
                CategoriaDaTrilha::Geral,
                'anexo_recusado',
                $dados,
                conversaId: $anexo->getMensagem()->getConversa()->getId(),
            );
            $this->em->flush();
        });
    }

    /** A Meta informa o sha256 em hexadecimal; aceita também em base64, por garantia. */
    private static function mesmoHash(string $daMeta, string $medidoHex): bool
    {
        $daMeta = trim($daMeta);
        if (1 === preg_match('/^[0-9a-f]{64}$/i', $daMeta)) {
            return hash_equals($medidoHex, strtolower($daMeta));
        }
        $binario = base64_decode($daMeta, true);

        return false !== $binario && hash_equals($medidoHex, bin2hex($binario));
    }
}
