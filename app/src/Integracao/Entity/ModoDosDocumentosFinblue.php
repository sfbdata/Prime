<?php

declare(strict_types=1);

namespace App\Integracao\Entity;

/**
 * Como os documentos da pasta chegam ao FinBlue (desenho bj-config-v3.js, bloco "Documentos da pasta enviados ao
 * FinBlue"): por referência (o arquivo fica no BlueJus e o FinBlue guarda o atalho) ou por cópia (o FinBlue guarda um
 * arquivo próprio). O padrão é a referência.
 */
enum ModoDosDocumentosFinblue: string
{
    case Referencia = 'referencia';
    case Copia = 'copia';
}
