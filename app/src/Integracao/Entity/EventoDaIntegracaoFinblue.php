<?php

declare(strict_types=1);

namespace App\Integracao\Entity;

/**
 * O último acontecimento do vínculo com o FinBlue. Fica numa coluna da própria integração para que cada mudança caia
 * no registro de auditoria com um nome claro: o "Histórico da integração" do modal é lido de lá
 * ({@see \App\Integracao\Service\HistoricoDaIntegracaoFinblue}), sem tabela de evento (decisão do Samuel, 02/12/2026).
 */
enum EventoDaIntegracaoFinblue: string
{
    case CodigoGerado = 'codigo_gerado';
    case CodigoCancelado = 'codigo_cancelado';
    case Vinculado = 'vinculado';
    case SincronizacaoPedida = 'sincronizacao_pedida';
    case Desvinculado = 'desvinculado';
    case DesvinculadoPeloFinblue = 'desvinculado_pelo_finblue';
    case ContratoLigado = 'contrato_ligado';
    case ContratoDesligado = 'contrato_desligado';
    case IdentificacaoLigada = 'identificacao_ligada';
    case IdentificacaoDesligada = 'identificacao_desligada';
    case DocsPorReferencia = 'docs_por_referencia';
    case DocsPorCopia = 'docs_por_copia';
}
