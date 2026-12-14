<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Voto\Exception\ModeloDeAtaInvalidoException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * O papel timbrado (.docx) que o navegador junta a cada documento do Voto em Word, no campo `timbre`: o servidor lê os
 * bytes da requisição e nunca os guarda. O tamanho é conferido antes de ler.
 */
final class PapelTimbradoEnviado
{
    public function __construct(private readonly TranslatorInterface $tradutor)
    {
    }

    /**
     * Os bytes do modelo enviado, ou null se não veio.
     *
     * @throws ModeloDeAtaInvalidoException
     */
    public function ler(Request $request): ?string
    {
        $arquivo = $request->files->get('timbre');
        if (!$arquivo instanceof UploadedFile || UPLOAD_ERR_NO_FILE === $arquivo->getError()) {
            return null;
        }
        $grande = \in_array($arquivo->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (int) $arquivo->getSize() > DocxDaMinuta::TAMANHO_MAXIMO_DO_MODELO;
        if ($grande || !$arquivo->isValid()) {
            throw new ModeloDeAtaInvalidoException($this->tradutor->trans('voto.assembleia.gestor.minuta.' . ($grande ? 'modelo_grande' : 'modelo_invalido')));
        }

        return $arquivo->getContent();
    }
}
