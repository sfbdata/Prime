<?php

declare(strict_types=1);

namespace App\Ponto\Enum;

/**
 * A decisão da pessoa na janela "Cadastro facial" (M19.1, spec facial-sem-fornecedor-m19-1, seção 4): autorizou o uso
 * do reconhecimento facial no ponto ou não autorizou. Sem linha em `ponto_cadastro_facial`, a pessoa ainda não decidiu
 * (ou excluiu o cadastro): "sem_cadastro", que não é um caso daqui porque não é gravado.
 */
enum SituacaoDoCadastroFacial: string
{
    case Autorizado = 'autorizado';
    case Recusado   = 'recusado';

    /** O que as respostas JSON dizem quando não há linha. */
    public const SEM_CADASTRO = 'sem_cadastro';
}
