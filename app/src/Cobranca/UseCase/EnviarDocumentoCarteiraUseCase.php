<?php

declare(strict_types=1);

namespace App\Cobranca\UseCase;

use App\Cobranca\Armazenamento\ChavesDeCobranca;
use App\Cobranca\Entity\Carteira;
use App\Cobranca\Entity\CarteiraDocumento;
use App\Cobranca\Enum\CategoriaDocumentoCarteira;
use App\Cobranca\Exception\ArquivoMuitoGrandeException;
use App\Cobranca\Exception\TipoArquivoNaoPermitidoException;
use App\Cobranca\Repository\CarteiraDocumentoRepository;
use App\Entity\Tenant\Tenant;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Http\FonteDeUploadHttp;
use App\Shared\Service\ConferenteDeTipoDeArquivo;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Envia (faz upload de) um documento para a Carteira de Cobrança (Ajuste #5): atas de reunião,
 * contratos e outros arquivos relevantes no nível da carteira — não do caso. Área exibida logo
 * abaixo da configuração da carteira, lista simples e cronológica (sem drill-down).
 *
 * Espelha `EnviarDocumentoUseCase` (documentos de Caso): mesma whitelist de MIME + limites
 * (`EnviarDocumentoUseCase::MIME_LIMITS`, fonte ÚNICA — sem duplicar) e o arquivo físico é salvo
 * no MESMO diretório flat dos documentos de caso — `<cobrancasUploadsDir>/<tenantId>/<hash>`
 * (decisão deliberada: a purga apaga `cobrancas/<tenantId>` inteiro, por prefixo —
 * `ArmazenamentoComPrefixo::excluirPrefixo`, desde a E2.5 —; um diretório fora dele deixaria PII
 * órfã em disco ao purgar o tenant). `caminhoArquivo` guarda só o hash.
 */
final class EnviarDocumentoCarteiraUseCase
{
    public function __construct(
        private readonly CarteiraDocumentoRepository $documentoRepository,
        private readonly ArmazenamentoDeArquivos $armazenamento,
    ) {
    }

    public function executar(
        Carteira $carteira,
        UploadedFile $file,
        CategoriaDocumentoCarteira $categoria,
        ?string $observacao,
        Tenant $tenant,
    ): CarteiraDocumento {
        // Guarda multi-tenant: só se anexa documento a carteira do próprio escritório.
        if ($carteira->getTenant() !== $tenant) {
            throw new AccessDeniedException('Carteira não pertence ao tenant do usuário.');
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
        // COBRANCA_DOCUMENTO da fábrica que garante isso. O escopo sai da CARTEIRA,
        // nunca do parâmetro `$tenant` (R1).
        $upload     = FonteDeUploadHttp::de($file);
        $armazenado = $upload->gravarEm($this->armazenamento, ChavesDeCobranca::novoDocumentoDeCarteira($carteira, $upload->extensao));
        $hash       = $armazenado->chave->nome;

        $documento = new CarteiraDocumento();
        $documento->setCarteira($carteira);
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
