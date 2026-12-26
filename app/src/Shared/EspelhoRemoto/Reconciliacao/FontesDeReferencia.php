<?php

declare(strict_types=1);

namespace App\Shared\EspelhoRemoto\Reconciliacao;

use App\Shared\Armazenamento\CategoriaDeArquivo;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Shared\Armazenamento\EscopoDeArquivo;
use App\Shared\Armazenamento\Exception\ChaveDeArquivoInvalida;
use Doctrine\DBAL\Connection;

/**
 * Os arquivos que o BANCO diz que existem — as dez fontes (oito colunas da P1, mais os documentos de
 * acordo e de carteira da cobrança, hoje vazios em produção) (spec P2 §3.4), e as três que vieram
 * depois: documento de demanda e arquivos do currículo do Trabalho Externo e imagem da campanha do
 * Comercial (decisão do dono de 23/10), e a foto do cliente (coluna `cliente.foto`, #345). Em 04/11, as seis que faltavam para ligar
 * o espelho: foto da pasta, logo do escritório, anexo do chat da IA, versão de documento jurídico,
 * comprovante de recompensa e imagem de artigo do blog (as quatro últimas sem escritório: escopo global).
 *
 * Anexo de tarefa: só os valores LEGADOS (caminho público, começa por `/`). O anexo novo do despacho
 * é documento da pasta (`pasta_documento:<id>` na coluna) e já entra pela fonte `pasta_documento`.
 *
 * Currículo: os arquivos moram no JSON `arquivos` (tipo → chave e nome original); cada arquivo é uma
 * referência, com o id da linha do currículo. Sem arquivo, a coluna é `[]` (array, não objeto), e o
 * `json_each` recusaria; o `CASE` troca por `{}`, para o currículo vazio não abortar a reconciliação.
 *
 * Por DBAL, sem filtro de escritório nem de lixeira: a reconciliação olha o acervo inteiro, de todos
 * os escritórios, inclusive documento na lixeira (o arquivo existe no disco e tem de existir no
 * espelho). O escopo de cada chave sai da coluna de escritório da PRÓPRIA linha (a do chamado, no
 * anexo de chamado) — o mesmo que as fábricas `ChavesDe*` tiram da entidade.
 *
 * ⚠️ Imagens do editor (`pastas/{t}/`) não têm linha no banco: vivem dentro do HTML da peça. Não
 * entram aqui; ficam para a reconciliação contra o inventário do disco.
 */
final class FontesDeReferencia implements FonteDeReferencias
{
    /** @var array<string, array{sql: string, categoria: CategoriaDeArquivo}> */
    private const FONTES = [
        'pasta_documento' => ['sql' => 'SELECT id, tenant_id AS tenant, caminho_arquivo AS valor FROM pasta_documento WHERE caminho_arquivo IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::PASTA_DOCUMENTO],
        'cliente_documento' => ['sql' => 'SELECT id, tenant_id AS tenant, caminho_arquivo AS valor FROM cliente_documento WHERE caminho_arquivo IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::CLIENTE_DOCUMENTO],
        'justificativa_ponto' => ['sql' => 'SELECT min(id) AS id, tenant_id AS tenant, anexo_path AS valor FROM justificativa_ponto WHERE anexo_path IS NOT NULL GROUP BY tenant_id, anexo_path ORDER BY 1', 'categoria' => CategoriaDeArquivo::JUSTIFICATIVA_ANEXO],
        'user_profiles' => ['sql' => 'SELECT id, NULL AS tenant, foto_url AS valor FROM user_profiles WHERE foto_url IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::FOTO_PERFIL],
        'cobranca_documento' => ['sql' => 'SELECT id, tenant_id AS tenant, caminho_arquivo AS valor FROM cobranca_documento WHERE caminho_arquivo IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::COBRANCA_DOCUMENTO],
        'cobranca_acordo_documento' => ['sql' => 'SELECT id, tenant_id AS tenant, caminho_arquivo AS valor FROM cobranca_acordo_documento WHERE caminho_arquivo IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::COBRANCA_DOCUMENTO],
        'cobranca_carteira_documento' => ['sql' => 'SELECT id, tenant_id AS tenant, caminho_arquivo AS valor FROM cobranca_carteira_documento WHERE caminho_arquivo IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::COBRANCA_DOCUMENTO],
        'chamado_anexo' => ['sql' => 'SELECT a.id, c.tenant_id AS tenant, a.nome_arquivo AS valor FROM chamado_anexo a JOIN chamado c ON c.id = a.chamado_id WHERE a.nome_arquivo IS NOT NULL ORDER BY a.id', 'categoria' => CategoriaDeArquivo::CHAMADO_ANEXO],
        'kanban_anexo' => ['sql' => 'SELECT id, tenant_id AS tenant, caminho AS valor FROM kanban_anexo WHERE caminho IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::KANBAN_ANEXO],
        'tarefa_mensagem' => ['sql' => "SELECT id, tenant_id AS tenant, arquivo_anexo AS valor FROM tarefa_mensagem WHERE arquivo_anexo LIKE '/%' ORDER BY id", 'categoria' => CategoriaDeArquivo::TAREFA_ANEXO],
        'trabalho_externo_documento' => ['sql' => 'SELECT d.id, e.tenant_id AS tenant, d.nome_armazenado AS valor FROM trabalho_externo_documento d JOIN trabalho_externo_demanda e ON e.id = d.demanda_id ORDER BY d.id', 'categoria' => CategoriaDeArquivo::TRABALHO_EXTERNO_DOCUMENTO],
        'trabalho_externo_curriculo' => ['sql' => "SELECT c.id, NULL AS tenant, a.value->>'chave' AS valor FROM trabalho_externo_curriculo c CROSS JOIN LATERAL json_each(CASE WHEN json_typeof(c.arquivos) = 'object' THEN c.arquivos ELSE '{}'::json END) a WHERE a.value->>'chave' IS NOT NULL ORDER BY c.id, a.key", 'categoria' => CategoriaDeArquivo::TRABALHO_EXTERNO_CURRICULO],
        'cliente_foto' => ['sql' => 'SELECT id, tenant_id AS tenant, foto AS valor FROM cliente WHERE foto IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::CLIENTE_FOTO],
        'comercial_imagem' => ['sql' => 'SELECT id, NULL AS tenant, nome_arquivo AS valor FROM comercial_imagem ORDER BY id', 'categoria' => CategoriaDeArquivo::COMERCIAL_IMAGEM],
        'pasta_foto' => ['sql' => 'SELECT id, tenant_id AS tenant, foto AS valor FROM pasta WHERE foto IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::PASTA_FOTO],
        'tenant_logo' => ['sql' => "SELECT id, id AS tenant, logo_chave AS valor FROM tenant WHERE logo_chave IS NOT NULL AND logo_chave <> '' ORDER BY id", 'categoria' => CategoriaDeArquivo::TENANT_LOGO],
        'voto_foto_candidatura' => ['sql' => 'SELECT id, tenant_id AS tenant, foto AS valor FROM voto.assembleia_opcao WHERE foto IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::VOTO_FOTO_CANDIDATURA],
        // A selfie cifrada do aceite da folha do Ponto (M16.1): o espelho copia o arquivo cifrado como está.
        'ponto_selfie_do_aceite' => ['sql' => 'SELECT id, tenant_id AS tenant, selfie_chave AS valor FROM ponto_folha_aceite WHERE selfie_chave IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::PONTO_SELFIE_DO_ACEITE],
        'voto_edital' => ['sql' => 'SELECT id, tenant_id AS tenant, edital_chave AS valor FROM voto.assembleia WHERE edital_chave IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::VOTO_EDITAL],
        // O arquivo que o cliente mandou pelo WhatsApp, já baixado da Meta (o anexo ainda baixando não tem chave).
        'whatsapp_anexo' => ['sql' => 'SELECT id, tenant_id AS tenant, chave AS valor FROM whatsapp_anexo WHERE chave IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::WHATSAPP_ANEXO],
        // A foto do perfil do cliente e a planilha de uma importação de consentimentos: mesma
        // pasta do escritório no WhatsApp (as colunas existem desde o 2.1; quem grava o arquivo chega em PRs seguintes).
        'whatsapp_contato_foto' => ['sql' => 'SELECT id, tenant_id AS tenant, foto_chave AS valor FROM whatsapp_contato WHERE foto_chave IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::WHATSAPP_ANEXO],
        'whatsapp_consentimento_importacao' => ['sql' => 'SELECT id, tenant_id AS tenant, importacao_chave AS valor FROM whatsapp_consentimento WHERE importacao_chave IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::WHATSAPP_ANEXO],
        // O PDF de uma conversa exportada (PR 2.6): mesma pasta do escritório no WhatsApp.
        'whatsapp_registro_exportado' => ['sql' => 'SELECT id, tenant_id AS tenant, arquivo_chave AS valor FROM whatsapp_registro_exportado ORDER BY id', 'categoria' => CategoriaDeArquivo::WHATSAPP_ANEXO],
        'chat_ia_anexo' => ['sql' => 'SELECT id, tenant_id AS tenant, chave AS valor FROM chat_ia_anexo ORDER BY id', 'categoria' => CategoriaDeArquivo::CHAT_IA_ANEXO],
        'inteligencia_documento_juridico_versao' => ['sql' => 'SELECT id, NULL AS tenant, nome_arquivo AS valor FROM inteligencia_documento_juridico_versao ORDER BY id', 'categoria' => CategoriaDeArquivo::INTELIGENCIA_DOCUMENTO_JURIDICO],
        'lancamento_de_recompensa' => ['sql' => 'SELECT id, NULL AS tenant, comprovante_chave AS valor FROM lancamento_de_recompensa WHERE comprovante_chave IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::RECOMPENSA_COMPROVANTE],
        'artigo_blog_imagem' => ['sql' => 'SELECT id, NULL AS tenant, chave AS valor FROM artigo_blog_imagem ORDER BY id', 'categoria' => CategoriaDeArquivo::BLOG_IMAGEM],
        // Assinatura de documentos: o PDF enviado e a logo própria do documento, e a logo padrão do escritório.
        'assinatura_documento_arquivo' => ['sql' => 'SELECT id, tenant_id AS tenant, arquivo_enviado_chave AS valor FROM assinatura_eletronica_documento WHERE arquivo_enviado_chave IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::ASSINATURA_DOCUMENTO],
        'assinatura_documento_logo' => ['sql' => 'SELECT id, tenant_id AS tenant, logo_chave AS valor FROM assinatura_eletronica_documento WHERE logo_chave IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::ASSINATURA_DOCUMENTO],
        'assinatura_configuracao_logo' => ['sql' => 'SELECT id, tenant_id AS tenant, logo_padrao_chave AS valor FROM assinatura_eletronica_configuracao WHERE logo_padrao_chave IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::ASSINATURA_DOCUMENTO],
        // A rubrica de quem assinou: o escritório vem do documento, a linha do signatário não tem tenant próprio.
        'assinatura_signatario_rubrica' => ['sql' => 'SELECT s.id, d.tenant_id AS tenant, s.rubrica_chave AS valor FROM assinatura_eletronica_signatario s JOIN assinatura_eletronica_documento d ON d.id = s.documento_id WHERE s.rubrica_chave IS NOT NULL ORDER BY s.id', 'categoria' => CategoriaDeArquivo::ASSINATURA_DOCUMENTO],
        // A selfie cifrada do nível Reforçada: mesmo escritório do documento; o espelho copia o arquivo cifrado como está.
        'assinatura_signatario_selfie' => ['sql' => 'SELECT s.id, d.tenant_id AS tenant, s.selfie_chave AS valor FROM assinatura_eletronica_signatario s JOIN assinatura_eletronica_documento d ON d.id = s.documento_id WHERE s.selfie_chave IS NOT NULL ORDER BY s.id', 'categoria' => CategoriaDeArquivo::ASSINATURA_DOCUMENTO],
        // O PDF final com selo do documento concluído (etapa 3): a prova que o escritório baixa e a pasta recebe.
        'assinatura_documento_final' => ['sql' => 'SELECT id, tenant_id AS tenant, arquivo_final_chave AS valor FROM assinatura_eletronica_documento WHERE arquivo_final_chave IS NOT NULL ORDER BY id', 'categoria' => CategoriaDeArquivo::ASSINATURA_DOCUMENTO],
        // As versões guardadas do PDF (etapa 5: original já assinado, PDF para assinar e devolvidas): o escritório vem do
        // documento, a linha da versão não tem tenant próprio.
        'assinatura_versao' => ['sql' => 'SELECT v.id, d.tenant_id AS tenant, v.arquivo_chave AS valor FROM assinatura_eletronica_versao v JOIN assinatura_eletronica_documento d ON d.id = v.documento_id ORDER BY v.id', 'categoria' => CategoriaDeArquivo::ASSINATURA_DOCUMENTO],
    ];

    /** As categorias sem escritório: o escopo é global, e a coluna de escritório não existe (vem NULL). */
    private const GLOBAIS = [
        CategoriaDeArquivo::FOTO_PERFIL,
        CategoriaDeArquivo::TRABALHO_EXTERNO_CURRICULO,
        CategoriaDeArquivo::COMERCIAL_IMAGEM,
        CategoriaDeArquivo::INTELIGENCIA_DOCUMENTO_JURIDICO,
        CategoriaDeArquivo::RECOMPENSA_COMPROVANTE,
        CategoriaDeArquivo::BLOG_IMAGEM,
    ];

    public function __construct(
        private readonly Connection $conexao,
        private readonly TradutorDeAnexoDeTarefa $tarefa,
    ) {
    }

    /** @return iterable<ReferenciaDeArquivo> */
    public function referencias(): iterable
    {
        foreach (self::FONTES as $fonte => ['sql' => $sql, 'categoria' => $categoria]) {
            foreach ($this->conexao->iterateAssociative($sql) as $linha) {
                yield $this->referencia($fonte, $categoria, $linha);
            }
        }
    }

    /** @param array<string, mixed> $linha */
    private function referencia(string $fonte, CategoriaDeArquivo $categoria, array $linha): ReferenciaDeArquivo
    {
        $id    = (int) $linha['id'];
        $valor = (string) $linha['valor'];

        try {
            $nome = $categoria === CategoriaDeArquivo::TAREFA_ANEXO ? $this->tarefa->nomeDoValorDaColuna($valor) : $valor;
            if ($nome === null) {
                throw new ChaveDeArquivoInvalida('valor de anexo de tarefa fora do formato');
            }

            $escopo = \in_array($categoria, self::GLOBAIS, true)
                ? EscopoDeArquivo::global()
                : EscopoDeArquivo::deTenant((int) ($linha['tenant'] ?? throw new ChaveDeArquivoInvalida('linha sem escritório')));

            return new ReferenciaDeArquivo($fonte, $id, new ChaveDeArquivo($escopo, $categoria, $nome), $categoria);
        } catch (ChaveDeArquivoInvalida $e) {
            return new ReferenciaDeArquivo($fonte, $id, null, $categoria);
        }
    }
}
