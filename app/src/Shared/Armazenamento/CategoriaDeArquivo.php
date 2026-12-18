<?php

declare(strict_types=1);

namespace App\Shared\Armazenamento;

/**
 * As nove categorias de arquivo persistente que o sistema realmente tem hoje (E2, §3.1).
 *
 * É um enum FECHADO de propósito: categoria nova obriga a acrescentar uma linha no
 * `ResolvedorDeCaminhoLocal` e outra no `MapaDeChaveParaCaminhoLocalTest`. Sem isso, um arquivo
 * novo nasceria sem lugar definido em disco e o defeito só apareceria em produção.
 *
 * **Isolamento físico não mora aqui.** Só cinco categorias têm subpasta por tenant no disco atual,
 * e a lista delas é o enum SEPARADO `CategoriaComIsolamentoFisico` — é ele, e não este, que as
 * operações por prefixo aceitam (D7). A razão de serem dois tipos e não uma flag neste: uma flag
 * seria consultável mas esquecível; um tipo separado torna a categoria plana **irrepresentável**
 * na assinatura de quem apaga por prefixo.
 */
enum CategoriaDeArquivo: string
{
    case PASTA_DOCUMENTO      = 'pasta_documento';
    case PASTA_IMAGEM_EDITOR  = 'pasta_imagem_editor';
    // A foto do cabeçalho da pasta sem cliente cadastrado. Plana, numa subpasta da raiz dos documentos de pasta; o
    // escopo é o escritório dono da pasta (`ChavesDePasta::foto`), e a purga a leva pelos registros de `pasta`.
    case PASTA_FOTO           = 'pasta_foto';
    case CLIENTE_DOCUMENTO    = 'cliente_documento';
    // A foto do cliente (cabeçalho da pasta). Plana, numa subpasta da raiz dos documentos de cliente; o escopo é o
    // escritório dono do cliente (`ChavesDeCliente::foto`), e a purga a leva pelos registros de `cliente`.
    case CLIENTE_FOTO         = 'cliente_foto';
    case CHAMADO_ANEXO        = 'chamado_anexo';
    case JUSTIFICATIVA_ANEXO  = 'justificativa_anexo';
    case FOTO_PERFIL          = 'foto_perfil';
    case COBRANCA_DOCUMENTO   = 'cobranca_documento';
    case KANBAN_ANEXO         = 'kanban_anexo';
    case TAREFA_ANEXO         = 'tarefa_anexo';
    // Documentos de demanda do Trabalho Externo. Plana como o Kanban: o escopo é o escritório
    // solicitante, dono da demanda (`ChavesDeTrabalhoExterno`).
    case TRABALHO_EXTERNO_DOCUMENTO = 'trabalho_externo_documento';
    // Arquivos do currículo do Trabalho Externo (foto, carteira da OAB, comprovante, currículo).
    // Escopo GLOBAL, como a foto de perfil: o currículo é do usuário, não de um escritório, e a
    // purga de escritório não o leva (`ChavesDeTrabalhoExterno::arquivoDoCurriculo`).
    case TRABALHO_EXTERNO_CURRICULO = 'trabalho_externo_curriculo';
    // A imagem da campanha do modo simples do Comercial (spec comercial-e-emails.md §12, F3i). Escopo
    // GLOBAL: é da plataforma (só o Master envia), não de um escritório, e sai por endereço público
    // (`/e/i/{token}.{ext}`) até vencer (`ChavesDeComercial`).
    case COMERCIAL_IMAGEM = 'comercial_imagem';
    // As versões ajustadas dos documentos jurídicos (Política de Privacidade, Termos de Uso, aceite da IA) que o
    // Master envia no bloco "Questões jurídicas" da aba "Configurações da I.A.". Escopo GLOBAL: são documentos da
    // plataforma, não de um escritório, e a purga de escritório não os leva (`ChavesDeInteligencia`).
    case INTELIGENCIA_DOCUMENTO_JURIDICO = 'inteligencia_documento_juridico';
    // O comprovante de um pagamento de recompensa registrado na baixa manual do Master (spec perfis-1.2-vs-25-10, F4).
    // Escopo GLOBAL: é da plataforma, não de um escritório, e a purga de escritório não o leva (`ChavesDeRecompensa`).
    case RECOMPENSA_COMPROVANTE = 'recompensa_comprovante';
    // A logo do escritório (tela Meu Escritório, spec meu-escritorio.md). Plana, numa subpasta da raiz dos documentos de
    // pasta; o escopo é o escritório dono (`ChavesDeTenant::logo`), e a coluna `tenant.logo_chave` guarda só o nome.
    case TENANT_LOGO = 'tenant_logo';
    // Os anexos (PDF, imagem, DOCX) das conversas do Chat I.A em página inteira. Plana, numa subpasta da raiz dos documentos
    // de pasta; o escopo é o escritório dono da conversa (`ChavesDeChatIa::anexo`) e a purga a leva pelos registros de
    // `chat_ia_anexo`.
    case CHAT_IA_ANEXO = 'chat_ia_anexo';
    // As imagens do corpo e da capa dos artigos dos blogs (spec painel-artigos-blogs.md, seção 4). Escopo GLOBAL: é
    // conteúdo da plataforma (só o Master envia), não de um escritório, e a purga de escritório não as leva. Plana,
    // numa subpasta da raiz dos documentos de pasta (`ChavesDoBlog`).
    case BLOG_IMAGEM = 'blog_imagem';
    // O PDF enviado e as logos próprias da tela Assinatura de documentos (spec assinatura-documentos-etapa-1.md).
    // ISOLADA por escritório em disco (`uploads/pastas/assinatura/<tenantId>/`), como as imagens do editor: está no
    // enum restrito `CategoriaComIsolamentoFisico`, e a purga leva o diretório inteiro do escritório.
    case ASSINATURA_DOCUMENTO = 'assinatura_documento';
    // A foto 3x4 da candidatura do Voto (desenho 18 VS 08.11.26, `.vFotoU`). Plana, numa subpasta da raiz dos documentos de
    // pasta; o escopo é o escritório dono da assembleia (`ChavesDoVoto::fotoDaCandidatura`), e a purga a leva pelos
    // registros de `voto.assembleia_opcao`. Entregue ao gestor (equipe) e à urna (link da unidade), nunca por caminho.
    case VOTO_FOTO_CANDIDATURA = 'voto_foto_candidatura';
    // O PDF do edital de convocação da assembleia do Voto (anexado na tela da assembleia e junto ao PDF do resultado). Plana,
    // numa subpasta da raiz dos documentos de pasta; o escopo é o escritório dono da assembleia (`ChavesDoVoto::edital`), e a
    // purga a leva pelos registros de `voto.assembleia`. Entregue só à equipe, por chave, nunca por caminho.
    case VOTO_EDITAL = 'voto_edital';
    // A selfie CIFRADA do aceite da folha do Ponto assinado com selfie e localização (spec ponto-folha-code128-e-selfie,
    // M16.1). Plana, numa subpasta da raiz dos documentos de pasta; o escopo é o escritório dono do aceite
    // (`ChavesDePonto::selfieDoAceite`), e a purga a leva pelos registros de `ponto_folha_aceite`. Nunca é entregue:
    // só a emissão da folha a decifra, para a miniatura.
    case PONTO_SELFIE_DO_ACEITE = 'ponto_selfie_do_aceite';
    // O ZIP de backup dos dados de uma pessoa (spec backup-e-exportacao-de-dados.md). Descartável: vence em 7 dias. ISOLADA
    // por escritório em disco (`uploads/pastas/backups/<tenantId>/`), está no enum restrito `CategoriaComIsolamentoFisico`
    // e NUNCA vai ao R2 (`PoliticaDeEspelhamento::NUNCA_ESPELHADAS`). A purga leva o diretório inteiro do escritório.
    case BACKUP_ZIP = 'backup_zip';
    // A foto cifrada da batida do Ponto com o rosto conferido (M19.1, PR 4), só com a opção "Guardar foto" do escritório.
    // ISOLADA por escritório em disco (`uploads/pastas/ponto-facial/<tenantId>/`), no enum restrito
    // `CategoriaComIsolamentoFisico`, e NUNCA vai ao R2 (`PoliticaDeEspelhamento::NUNCA_ESPELHADAS`). Sem coluna: o nome
    // `AAAA-MM-r<registro>.cifrado` (`ChavesDePonto::fotoFacial`) leva o mês, e a purga dos meses vencidos lista o
    // diretório do escritório; a purga do escritório leva o diretório inteiro.
    case PONTO_FOTO_FACIAL = 'ponto_foto_facial';
    // Os arquivos que os clientes mandam pelo WhatsApp do escritório (spec whatsapp-api-oficial-1812.md, PR 2.1), baixados da
    // Meta pelo worker. ISOLADA por escritório em disco (`uploads/pastas/whatsapp/<tenantId>/`), no enum restrito
    // `CategoriaComIsolamentoFisico`: a purga do escritório leva o diretório inteiro. Chave só pela `ChavesDeWhatsapp`.
    case WHATSAPP_ANEXO = 'whatsapp_anexo';

    /**
     * Existe para leitura e diagnóstico — NÃO é o guarda de D7.
     *
     * Quem apaga por prefixo recebe `CategoriaComIsolamentoFisico`, então nem chega a precisar
     * perguntar isto. Este método serve a quem só quer descrever o layout (documentação, teste do
     * mapa, mensagem de erro).
     */
    public function temIsolamentoFisicoNoDiscoLocal(): bool
    {
        return CategoriaComIsolamentoFisico::deCategoriaOuNull($this) !== null;
    }
}
