<?php

declare(strict_types=1);

namespace App\Integracao\Entity;

use App\Pasta\Entity\PastaDocumento;

/**
 * Os dois documentos da pasta que podem sair para o FinBlue (contrato §4.1, item 4, campo `tipo`), cada um
 * ligado por uma chave da tela ({@see IntegracaoFinblue::tiposDeDocumentoLigados()}). Lista fechada: documento de outra
 * categoria só sai com o "Sim" do escritório a um destes dois tipos.
 */
enum TipoDeDocumentoDoFinblue: string
{
    case ContratoDeHonorarios = 'contrato_honorarios';
    case Identificacao = 'identificacao';

    /** A categoria exata marcada no documento da pasta. */
    public function categoria(): string
    {
        return match ($this) {
            self::ContratoDeHonorarios => PastaDocumento::CATEGORIA_CONTRATO,
            self::Identificacao => PastaDocumento::CATEGORIA_IDENTIFICACAO,
        };
    }

    /** Nulo: a categoria, sozinha, não diz que o documento pode sair. */
    public static function daCategoria(string $categoria): ?self
    {
        foreach (self::cases() as $tipo) {
            if ($tipo->categoria() === $categoria) {
                return $tipo;
            }
        }

        return null;
    }
}
