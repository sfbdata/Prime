<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/**
 * Os motivos que o Master escolhe ao bloquear um artigo (a ordem `artigo.bloquear` exige um código curto). Os quatro
 * primeiros são as categorias da conferência do Med; os outros dois cobrem o resto da Resolução CFM 2.336/2023.
 */
enum MotivoDoBloqueioDoArtigo: string
{
    case PromessaDeResultado = 'promessa_de_resultado';
    case Superlativo = 'superlativo';
    case Sensacionalismo = 'sensacionalismo';
    case AutopromocaoComercial = 'autopromocao_comercial';
    case ImagemQueIdentificaPaciente = 'imagem_que_identifica_paciente';
    case OutroMotivo = 'outro_motivo';
}
