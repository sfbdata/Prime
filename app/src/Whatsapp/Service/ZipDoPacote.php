<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Pasta\Service\NomesDeEntradaDoZip;
use App\Shared\Armazenamento\AreaTemporariaPrivada;
use App\Shared\Armazenamento\ArquivoEmprestado;
use App\Shared\Armazenamento\ArquivoGeradoParaEntrega;
use App\Shared\Armazenamento\Exception\ArquivoNaoEncontrado;
use App\Shared\Armazenamento\Exception\FalhaNoTemporario;
use App\Shared\Armazenamento\MaterializadorDeArquivo;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use Psr\Log\LoggerInterface;

/**
 * Monta o ZIP do "Pacote com link seguro" (molde: `MontarZipDeDocumentosUseCase`). O ZIP nasce numa
 * {@see AreaTemporariaPrivada} e sai como {@see ArquivoGeradoParaEntrega} (a entrega o apaga depois de enviar). Cada
 * arquivo entra pelo caminho EMPRESTADO, por chave; o nome da entrada é o nome original saneado e sem repetição.
 * Arquivo que sumiu do armazenamento fica de fora (log com ids, sem nome de arquivo). Sem nenhum arquivo, devolve null.
 */
final readonly class ZipDoPacote
{
    private const FINALIDADE = 'zipwhatsapp';

    public function __construct(
        private MaterializadorDeArquivo $materializador,
        private LoggerInterface $logger,
    ) {
    }

    /** @param list<AnexoDoWhatsapp> $anexos */
    public function montar(array $anexos): ?ArquivoGeradoParaEntrega
    {
        $area = AreaTemporariaPrivada::criar(self::FINALIDADE);
        try {
            $caminho = $area->caminho() . '/pacote.zip';
            $zip = new \ZipArchive();
            if (true !== $zip->open($caminho, \ZipArchive::CREATE | \ZipArchive::EXCL)) {
                throw new FalhaNoTemporario('Não foi possível criar o .zip do pacote do WhatsApp.');
            }
            /** @var list<ArquivoEmprestado> $emprestados vivem até o close(), onde a libzip lê */
            $emprestados = $this->acrescentar($zip, $anexos);
            if ([] === $emprestados) {
                $zip->close();

                return null;
            }
            if (!$zip->close()) {
                throw new FalhaNoTemporario('Não foi possível fechar o .zip do pacote do WhatsApp: ' . $zip->getStatusString());
            }

            return ArquivoGeradoParaEntrega::retirarDa($area, $caminho, self::FINALIDADE);
        } finally {
            $area->liberar();
        }
    }

    /**
     * @param list<AnexoDoWhatsapp> $anexos
     *
     * @return list<ArquivoEmprestado>
     */
    private function acrescentar(\ZipArchive $zip, array $anexos): array
    {
        $nomes = new NomesDeEntradaDoZip();
        $emprestados = [];
        foreach ($anexos as $anexo) {
            try {
                $emprestado = $this->materializador->paraLeitura(ChavesDeWhatsapp::anexo($anexo));
            } catch (ArquivoNaoEncontrado) {
                $this->logger->warning('Anexo do WhatsApp sem arquivo no armazenamento ficou fora do pacote.', ['anexo_id' => $anexo->getId()]);

                continue;
            }
            $entrada = $nomes->reservar('', $anexo->getNomeOriginal() ?? ('arquivo-' . $anexo->getId()));
            if (!$zip->addFile($emprestado->caminho(), $entrada)) {
                throw new FalhaNoTemporario('Não foi possível acrescentar um arquivo ao .zip do pacote do WhatsApp.');
            }
            $zip->setCompressionName($entrada, \ZipArchive::CM_STORE);
            $emprestados[] = $emprestado;
        }

        return $emprestados;
    }
}
