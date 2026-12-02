<?php

declare(strict_types=1);

namespace App\Ponto\Armazenamento;

use App\Entity\Tenant\Tenant;
use App\Ponto\Entity\AceiteDaFolhaDoPonto;
use App\Ponto\Entity\JustificativaPonto;
use App\Ponto\Entity\RegistroPonto;
use App\Shared\Armazenamento\CategoriaDeArquivo;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Shared\Armazenamento\EscopoDeArquivo;
use App\Shared\Armazenamento\Exception\ChaveDeArquivoInvalida;
use App\Shared\Armazenamento\NovoArquivo;

/**
 * Traduz o anexo (atestado) da justificativa de ponto em {@see ChaveDeArquivo} (E2.2, risco ALTO) e, desde a M16.1, a
 * selfie cifrada do aceite da folha (`selfieDoAceite()` e `novaSelfieDoAceite()`) e, desde a M19.1 (PR 4), a foto cifrada
 * da batida facial (`fotoFacial()`).
 *
 * Duas formas, e a diferença não é conveniência:
 *
 *  - `anexoDeJustificativa()` lê o nome do getter. Serve às rotas de download, onde a entidade
 *    veio do banco agora e o getter é a verdade.
 *  - `anexoDeJustificativaPorNome()` recebe o nome de fora e tira **só o escopo** da entidade
 *    dona. Serve ao lote (`SubstituirAnexoDoLoteUseCase`): ali o anexo antigo é lido por projeção
 *    escalar sob a trava — o getter pode estar velho, lição registrada no próprio UseCase — e o
 *    anexo novo, no rollback, ainda não foi persistido em ninguém.
 *
 * Nas duas, o escopo sai da entidade persistida, nunca do `$tenant` que o UseCase recebe por
 * parâmetro (R1). O diretório de justificativas é plano e compartilhado por todos os escritórios,
 * então um tenant errado aqui seria invisível no disco de hoje.
 */
final class ChavesDePonto
{
    private function __construct()
    {
    }

    public static function anexoDeJustificativa(JustificativaPonto $justificativa): ChaveDeArquivo
    {
        $anexo = $justificativa->getAnexoPath();

        if ($anexo === null) {
            throw new ChaveDeArquivoInvalida('Esta justificativa não possui anexo; não há chave a montar.');
        }

        return self::anexoDeJustificativaPorNome($justificativa, $anexo);
    }

    public static function anexoDeJustificativaPorNome(JustificativaPonto $dona, string $nomeArquivo): ChaveDeArquivo
    {
        return new ChaveDeArquivo(
            self::escopoDe($dona->getTenant()),
            CategoriaDeArquivo::JUSTIFICATIVA_ANEXO,
            $nomeArquivo,
        );
    }

    /**
     * Anexo novo que SUBSTITUI o de uma justificativa existente (E2.4A). O nome é cunhado pelo
     * storage (D8); o escopo sai da justificativa dona, como em {@see anexoDeJustificativaPorNome()}.
     */
    public static function novoAnexoDeJustificativa(JustificativaPonto $dona, string $extensao): NovoArquivo
    {
        return new NovoArquivo(self::escopoDe($dona->getTenant()), CategoriaDeArquivo::JUSTIFICATIVA_ANEXO, $extensao);
    }

    /**
     * Anexo novo de um LOTE que ainda não existe (E2.4A) — a única forma que recebe `Tenant`.
     *
     * Nas duas portas de criação (`PontoController::novaJustificativa`,
     * `TenantController::novaJustificativaAdmin`) o arquivo é gravado **antes** das N
     * justificativas que vão apontar para ele: essa ordem é da E1 (arquivo antes do banco,
     * remoção no catch do flush) e não muda aqui. Não há entidade dona para consultar. O tenant
     * informado é a mesma variável que, linhas abaixo, vai para `setTenant()` de cada
     * justificativa do lote — e é dela que {@see anexoDeJustificativa()} tira o escopo na leitura.
     * Onde a justificativa já existe, use {@see novoAnexoDeJustificativa()}.
     */
    public static function novoAnexoDeLote(Tenant $tenant, string $extensao): NovoArquivo
    {
        return new NovoArquivo(self::escopoDe($tenant), CategoriaDeArquivo::JUSTIFICATIVA_ANEXO, $extensao);
    }

    /**
     * A selfie cifrada do aceite da folha assinado com selfie (M16.1); nula sem selfie. O escopo é o escritório do
     * aceite, que é o da folha vista.
     */
    public static function selfieDoAceite(AceiteDaFolhaDoPonto $aceite): ?ChaveDeArquivo
    {
        $nome = $aceite->getSelfieChave();

        return $nome === null ? null : new ChaveDeArquivo(self::escopoDe($aceite->getTenant()), CategoriaDeArquivo::PONTO_SELFIE_DO_ACEITE, $nome);
    }

    /**
     * Selfie nova do aceite, gravada na assinatura (o arquivo cifrado pelo {@see \App\AssinaturaEletronica\Service\CofreDaSelfie},
     * com a extensão `cifrado`). O aceite já existe (ainda sem id) quando o arquivo é gravado: o escopo sai dele.
     */
    public static function novaSelfieDoAceite(AceiteDaFolhaDoPonto $aceite, string $extensao): NovoArquivo
    {
        return new NovoArquivo(self::escopoDe($aceite->getTenant()), CategoriaDeArquivo::PONTO_SELFIE_DO_ACEITE, $extensao);
    }

    /** O nome da foto da batida facial: `AAAA-MM-r<registro>.cifrado`, o mês da batida na frente (a purga lê dele). */
    public const PADRAO_DA_FOTO_FACIAL = '/^(\d{4}-\d{2})-r\d+\.cifrado$/';

    /**
     * A foto cifrada da batida com o rosto conferido (M19.1, PR 4). Sem coluna: o nome é determinístico, com o mês da
     * batida e o id dela, para a purga achar os meses vencidos listando o diretório do escritório (categoria isolada). O
     * escopo e o nome saem da batida já gravada (com id).
     */
    public static function fotoFacial(RegistroPonto $batida): ChaveDeArquivo
    {
        $id = $batida->getId() ?? throw new ChaveDeArquivoInvalida('A foto da batida facial é de uma batida já gravada.');
        $momento = $batida->getDataHora() ?? throw new ChaveDeArquivoInvalida('A foto da batida facial precisa da hora da batida.');

        return new ChaveDeArquivo(self::escopoDe($batida->getTenant()), CategoriaDeArquivo::PONTO_FOTO_FACIAL, sprintf('%s-r%d.cifrado', $momento->format('Y-m'), $id));
    }

    /** O mês (`AAAA-MM`) da foto da batida facial pelo nome, ou null para nome fora do padrão (que a purga não toca). */
    public static function mesDaFotoFacial(ChaveDeArquivo $chave): ?string
    {
        if ($chave->categoria !== CategoriaDeArquivo::PONTO_FOTO_FACIAL || preg_match(self::PADRAO_DA_FOTO_FACIAL, $chave->nome, $partes) !== 1) {
            return null;
        }

        return $partes[1];
    }

    private static function escopoDe(?Tenant $tenant): EscopoDeArquivo
    {
        $id = $tenant?->getId();

        if ($id === null) {
            throw new ChaveDeArquivoInvalida(
                'Não dá para montar a chave de armazenamento de arquivo do Ponto sem o escritório dono.',
            );
        }

        return EscopoDeArquivo::deTenant($id);
    }
}
