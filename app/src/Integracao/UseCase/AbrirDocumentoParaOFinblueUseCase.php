<?php

declare(strict_types=1);

namespace App\Integracao\UseCase;

use App\Integracao\DTO\ArquivoParaOFinblue;
use App\Integracao\DTO\ParametroDaConsulta;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Exception\DocumentoForaDoAlcanceException;
use App\Integracao\Exception\EscritorioForaDoArException;
use App\Integracao\Repository\DocumentosParaOFinblueRepository;
use App\Integracao\Service\AuditoriaDaLeituraPeloFinblue;
use App\Integracao\Service\ContaDoEscritorioNoAr;
use App\Pasta\Armazenamento\ChavesDePasta;
use App\Pasta\Entity\PastaDocumento;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Shared\Armazenamento\Exception\ChaveDeArquivoInvalida;
use Psr\Log\LoggerInterface;

/**
 * O FinBlue abre o arquivo de um documento (`GET /api/finblue/documentos/{id}/arquivo`). As regras da lista valem de
 * novo, na hora do pedido: o que ganhou cadeado ou segredo há um minuto já não abre. Tudo o que não pode sair dá a mesma
 * recusa, sem dizer o motivo.
 */
final class AbrirDocumentoParaOFinblueUseCase
{
    public function __construct(
        private readonly DocumentosParaOFinblueRepository $documentos,
        private readonly ContaDoEscritorioNoAr $contaNoAr,
        private readonly AuditoriaDaLeituraPeloFinblue $auditoria,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @throws EscritorioForaDoArException
     * @throws DocumentoForaDoAlcanceException
     */
    public function executar(IntegracaoFinblue $integracao, string $id): ArquivoParaOFinblue
    {
        $this->contaNoAr->exigir($integracao->getTenant());
        $documento = preg_match('/^[1-9]\d{0,9}$/D', $id) === 1 && (int) $id <= ParametroDaConsulta::ID_MAXIMO
            ? $this->documentos->disponivel($integracao->getTenant(), $integracao->tiposDeDocumentoLigados(), (int) $id)
            : null;
        if ($documento === null) {
            throw new DocumentoForaDoAlcanceException();
        }

        return new ArquivoParaOFinblue(
            $this->chave($documento),
            $documento->getNomeOriginal(),
            (int) $documento->getId(),
            (int) $documento->getPasta()?->getId(),
        );
    }

    /**
     * Grava a leitura na auditoria. O controller chama depois de ter a resposta de entrega pronta e antes de devolvê-la:
     * arquivo ausente não vira leitura que não houve, e, se a auditoria não gravar, o arquivo não sai.
     */
    public function registrarLeitura(IntegracaoFinblue $integracao, ArquivoParaOFinblue $arquivo): void
    {
        $this->auditoria->registrar($integracao->getTenant(), $arquivo->documentoId, $arquivo->pastaId);
    }

    /** Caminho impossível no banco é dado estragado: vira a recusa de sempre, e o aviso no log não leva caminho nem nome. */
    private function chave(PastaDocumento $documento): ChaveDeArquivo
    {
        try {
            return ChavesDePasta::documento($documento);
        } catch (ChaveDeArquivoInvalida) {
            // A exceção não vai junto: a mensagem dela traz o caminho gravado.
            $this->logger->error('FinBlue: documento com caminho de arquivo inválido no banco.', [
                'documento_id' => $documento->getId(),
                'tenant_id' => $documento->getTenant()?->getId(),
            ]);

            throw new DocumentoForaDoAlcanceException();
        }
    }
}
