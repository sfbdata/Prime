<?php

declare(strict_types=1);

namespace App\Cobranca\UseCase;

use App\Cobranca\Armazenamento\ChavesDeCobranca;
use App\Cobranca\Entity\Acordo;
use App\Cobranca\Entity\AcordoDocumento;
use App\Cobranca\Enum\CategoriaDocumentoAcordo;
use App\Cobranca\Exception\ArquivoMuitoGrandeException;
use App\Cobranca\Exception\TipoArquivoNaoPermitidoException;
use App\Cobranca\Repository\AcordoDocumentoRepository;
use App\Entity\Tenant\Tenant;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Http\FonteDeUploadHttp;
use App\Shared\Service\ConferenteDeTipoDeArquivo;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Envia (faz upload de) um documento para um Acordo (Ajuste #4): termo de acordo, contrato e
 * outros arquivos relevantes no nível do acordo. Exibido na aba "Documentos" da tela do acordo,
 * lista simples e cronológica (sem drill-down).
 *
 * Espelha `EnviarDocumentoUseCase` (documentos de Caso): mesma whitelist de MIME + limites
 * (`EnviarDocumentoUseCase::MIME_LIMITS`, fonte ÚNICA — sem duplicar) e o arquivo físico é salvo
 * no MESMO diretório flat dos documentos de caso — `<cobrancasUploadsDir>/<tenantId>/<hash>`
 * (decisão deliberada: a purga apaga `cobrancas/<tenantId>` inteiro, por prefixo —
 * `ArmazenamentoComPrefixo::excluirPrefixo`, desde a E2.5 —; um diretório fora dele deixaria PII
 * órfã em disco ao purgar o tenant). `caminhoArquivo` guarda só o hash.
 */
final class EnviarDocumentoAcordoUseCase
{
    public function __construct(
        private readonly AcordoDocumentoRepository $documentoRepository,
        private readonly ArmazenamentoDeArquivos $armazenamento,
    ) {
    }

    public function executar(
        Acordo $acordo,
        UploadedFile $file,
        CategoriaDocumentoAcordo $categoria,
        ?string $observacao,
        Tenant $tenant,
    ): AcordoDocumento {
        // Guarda multi-tenant: só se anexa documento a acordo do próprio escritório.
        if ($acordo->getTenant() !== $tenant) {
            throw new AccessDeniedException('Acordo não pertence ao tenant do usuário.');
        }

        $mimeType = ConferenteDeTipoDeArquivo::tipoDoArquivo($file->getPathname(), $file->getMimeType() ?? '', $file->getClientOriginalName());

        if (!array_key_exists($mimeType, EnviarDocumentoUseCase::MIME_LIMITS)) {
            throw new TipoArquivoNaoPermitidoException($mimeType);
        }

        $tamanho = (int) $file->getSize();
        $limite  = EnviarDocumentoUseCase::MIME_LIMITS[$mimeType];

        if ($tamanho > $limite) {
            throw new ArquivoMuitoGrandeException($file->getClientOriginalName(), $limite);
        }

        // Isolamento físico por tenant no disco — MESMO diretório flat dos documentos de caso
        // (a purga não é recursiva; não criar subdiretório novo): é a categoria
        // COBRANCA_DOCUMENTO da fábrica que garante isso. O escopo sai do ACORDO,
        // nunca do parâmetro `$tenant` (R1).
        $upload     = FonteDeUploadHttp::de($file);
        $armazenado = $upload->gravarEm($this->armazenamento, ChavesDeCobranca::novoDocumentoDeAcordo($acordo, $upload->extensao));
        $hash       = $armazenado->chave->nome;

        $documento = new AcordoDocumento();
        $documento->setAcordo($acordo);
        $documento->setTenant($tenant);
        $documento->setTitulo($file->getClientOriginalName());
        $documento->setCategoria($categoria);
        $documento->setObservacao(($observacao !== null && $observacao !== '') ? $observacao : null);
        $documento->setCaminhoArquivo($hash);
        $documento->setNomeOriginal($file->getClientOriginalName());
        $documento->setMimeType($mimeType);
        // D30: o tamanho é o que o storage mediu depois de gravar — o mesmo critério dos
        // documentos de caso, que a whitelist acima já obriga a espelhar.
        $documento->setTamanhoBytes($armazenado->tamanhoBytes);

        $this->documentoRepository->salvar($documento, flush: true);

        return $documento;
    }
}
