<?php

declare(strict_types=1);

namespace App\Master\Service;

/**
 * Catálogo FIXO das telas e funções que o Master liga e desliga para todas as contas
 * (spec docs/specs/perfis-1.2-telas-e-recursos.md, R1, R3, R8 e §4).
 *
 * Ordem, rótulos, ícones, grupos e descrições copiados do `bj-recursos.js` do desenho
 * (docs/design/perfis-1.2/bj-recursos.js): 20 linhas e 19 chaves (com o Voto, do desenho 18), porque "Contribua" (tela) e
 * "Contribua (atalho)" dividem a chave `contribua` e mudam juntas. Depois do desenho entrou a tela
 * "Assinatura de documentos" (spec assinatura-documentos-etapa-1.md, seção 5): 21 linhas e 20 chaves. Depois, a tela
 * "Ponto Eletrônico" e a função "Ponto: geolocalização" (spec ponto-desenho-0811.md, E7 e P95): 23 linhas e 22 chaves.
 * Depois, as funções "Ponto: comprovante em imagem" (E15) e "Ponto: alertas de intervalo" (E11): 25 linhas e 24 chaves.
 * Depois, as funções "Ponto: validação em tela cheia", "Ponto: sons" e "Ponto: lembrete de saída" (E8): 28 linhas e
 * 27 chaves. Depois, a função "Ponto: aceite da folha" (E16): 29 linhas e 28 chaves. Depois, a função "Indique e ganhe"
 * (desenho da Contribua de 14 e 15/11): 30 linhas e 29 chaves. Depois, a função "Conector de I.A." (spec
 * mcp-remoto-oauth.md, decisão 14.a, nível 1): 31 linhas e 30 chaves. Depois, os 8 blocos da tela Contribuição
 * (pedido do Farlei de 01/12/2026, M1; desenho "05 - Perfis 1.2 - VS 03.11.26", aba Financeiro): 39 linhas e 38 chaves.
 * Depois, a função "Ponto: assinatura da folha com selfie e localização" (spec ponto-folha-code128-e-selfie, M16.1):
 * 40 linhas e 39 chaves. Depois, a função "Ponto: reconhecimento facial" (spec facial-sem-fornecedor-m19-1, M19.1):
 * 41 linhas e 40 chaves.
 *
 * O mapa de rotas (§4) mora aqui também, para haver uma fonte só: o guarda de rota
 * ({@see \App\Master\EventListener\BloqueioDeRecursoDesativado}) e a faixa do Master perguntam
 * a este catálogo qual chave uma rota representa. Chave sem rota (tema, instalar, privacidade,
 * as que ainda não existem) age só pelo menu, via `recurso_visivel()`.
 */
final class CatalogoDeRecursos
{
    public const GRUPO_TELAS = 'Telas';
    public const GRUPO_MENU = 'Menu do usuário';
    public const GRUPO_FUNCOES = 'Funções';
    public const GRUPO_CONTRIBUICAO = 'Tela Contribuição';

    /**
     * g = grupo, chave, t = título, ic = ícone, d = descrição (só nas Funções), tela = é uma tela
     * inteira (tinha `arq` no protótipo), base = essencial (não desliga).
     *
     * @var list<array{g: string, chave: string, t: string, ic: string, d: ?string, tela: bool, base: bool}>
     */
    public const LINHAS = [
        ['g' => self::GRUPO_TELAS, 'chave' => 'dashboard', 't' => 'Dashboard', 'ic' => 'bi-speedometer2', 'd' => null, 'tela' => true, 'base' => false],
        ['g' => self::GRUPO_TELAS, 'chave' => 'expedientes', 't' => 'Pasta (Expedientes)', 'ic' => 'bi-folder2-open', 'd' => null, 'tela' => true, 'base' => false],
        ['g' => self::GRUPO_TELAS, 'chave' => 'lista', 't' => 'Expediente · lista de pastas', 'ic' => 'bi-list-ul', 'd' => null, 'tela' => true, 'base' => true],
        ['g' => self::GRUPO_TELAS, 'chave' => 'metas', 't' => 'Minhas Metas', 'ic' => 'bi-bullseye', 'd' => null, 'tela' => true, 'base' => false],
        ['g' => self::GRUPO_TELAS, 'chave' => 'trabalho', 't' => 'Trabalho Externo', 'ic' => 'bi-briefcase', 'd' => null, 'tela' => true, 'base' => false],
        ['g' => self::GRUPO_TELAS, 'chave' => 'peticionar', 't' => 'Peticionar', 'ic' => 'bi-file-earmark-text', 'd' => null, 'tela' => true, 'base' => false],
        ['g' => self::GRUPO_TELAS, 'chave' => 'meuperfil', 't' => 'Meu Perfil', 'ic' => 'bi-person', 'd' => null, 'tela' => true, 'base' => true],
        ['g' => self::GRUPO_TELAS, 'chave' => 'contribua', 't' => 'Contribua', 'ic' => 'bi-heart', 'd' => null, 'tela' => true, 'base' => false],
        // Ponto Eletrônico (docs/specs/ponto-desenho-0811.md, E7): nasce ligada, sem linha em recurso_estado (P96).
        ['g' => self::GRUPO_TELAS, 'chave' => 'ponto', 't' => 'Ponto Eletrônico', 'ic' => 'bi-fingerprint', 'd' => null, 'tela' => true, 'base' => false],
        // BlueJus Voto (docs/specs/bluejus-voto.md): rótulo e ícone do bj-recursos.js de docs/design/redesign-08-11-26.
        // Nasce desligado pela Version20261109120000: só o Master vê até a liberação.
        ['g' => self::GRUPO_TELAS, 'chave' => 'voto', 't' => 'Voto', 'ic' => 'bi-archive', 'd' => null, 'tela' => true, 'base' => false],
        ['g' => self::GRUPO_TELAS, 'chave' => 'pushpub', 't' => 'Push compartilhado (link público)', 'ic' => 'bi-link-45deg', 'd' => null, 'tela' => true, 'base' => false],
        ['g' => self::GRUPO_TELAS, 'chave' => 'vagaspub', 't' => 'Vagas públicas (link)', 'ic' => 'bi-megaphone', 'd' => null, 'tela' => true, 'base' => false],
        // Nasce desligada (a M1 grava `ativo = false`) até a etapa 3 da Assinatura.
        ['g' => self::GRUPO_TELAS, 'chave' => 'assinatura', 't' => 'Assinatura de documentos', 'ic' => 'bi-pen', 'd' => null, 'tela' => true, 'base' => false],
        // WhatsApp pela API oficial da Meta (docs/specs/whatsapp-api-oficial-1812.md, A8): nasce desligada pela
        // Version20261218110000; soma-se à liberação por escritório e à permissão `modules.whatsapp.view`.
        ['g' => self::GRUPO_TELAS, 'chave' => 'whatsapp', 't' => 'WhatsApp', 'ic' => 'bi-whatsapp', 'd' => null, 'tela' => true, 'base' => false],
        ['g' => self::GRUPO_MENU, 'chave' => 'instalar', 't' => 'Instalar aplicativo', 'ic' => 'bi-download', 'd' => null, 'tela' => false, 'base' => false],
        ['g' => self::GRUPO_MENU, 'chave' => 'idioma', 't' => 'Idioma', 'ic' => 'bi-translate', 'd' => null, 'tela' => false, 'base' => false],
        ['g' => self::GRUPO_MENU, 'chave' => 'tema', 't' => 'Tema escuro', 'ic' => 'bi-moon-stars', 'd' => null, 'tela' => false, 'base' => false],
        ['g' => self::GRUPO_MENU, 'chave' => 'novidades', 't' => 'Novidades', 'ic' => 'bi-stars', 'd' => null, 'tela' => false, 'base' => false],
        ['g' => self::GRUPO_MENU, 'chave' => 'ajuda', 't' => 'Ajuda e atalhos', 'ic' => 'bi-question-circle', 'd' => null, 'tela' => false, 'base' => false],
        ['g' => self::GRUPO_MENU, 'chave' => 'privacidade', 't' => 'Política de Privacidade', 'ic' => 'bi-shield-lock', 'd' => null, 'tela' => false, 'base' => false],
        ['g' => self::GRUPO_MENU, 'chave' => 'contribua', 't' => 'Contribua (atalho)', 'ic' => 'bi-heart', 'd' => null, 'tela' => false, 'base' => false],
        // Indique e ganhe (desenho de 14 e 15/11, bj-recursos.js): liga e desliga o painel da tela Contribua e o botão de
        // indicação da barra e do menu. Sem linha em `recurso_estado` vale ativo. Sem rota: age só na marcação.
        ['g' => self::GRUPO_FUNCOES, 'chave' => 'indique', 't' => 'Indique e ganhe (recompensa por indicação)', 'ic' => 'bi-share', 'd' => 'Painel de cupom e recompensa na tela Contribua e botão de indicação na barra', 'tela' => false, 'base' => false],
        ['g' => self::GRUPO_FUNCOES, 'chave' => 'chat', 't' => 'Chat I.A', 'ic' => 'bi-chat-dots', 'd' => 'Botão flutuante de conversas e assistente', 'tela' => false, 'base' => false],
        ['g' => self::GRUPO_FUNCOES, 'chave' => 'assistente', 't' => 'Assistente de pastas', 'ic' => 'bi-stars', 'd' => 'Agente que lê e organiza pastas', 'tela' => false, 'base' => false],
        // As funções do Ponto (P95), na ordem do bj-recursos.js do desenho 16: a tela cheia e os sons (E8), o
        // comprovante (E15), a geolocalização (E7) e o lembrete de saída (E8). Cada uma tem a camada "Global" aqui e a
        // camada "Escritório" em ponto_config_escritorio, e vale com as duas ligadas (App\Ponto\Service\FuncoesDoPonto).
        // Sem rota: agem na tela e na batida. Nascem ligadas, sem linha em recurso_estado (P96). A descrição é a da aba
        // Configurações do desenho (`FEATS`, L414 a L423).
        ['g' => self::GRUPO_FUNCOES, 'chave' => 'ponto-animacao', 't' => 'Ponto: validação em tela cheia', 'ic' => 'bi-clock-history', 'd' => 'Relógio completando a volta e confirmação ocupando toda a tela.', 'tela' => false, 'base' => false],
        ['g' => self::GRUPO_FUNCOES, 'chave' => 'ponto-sons', 't' => 'Ponto: sons', 'ic' => 'bi-volume-up', 'd' => 'Plim no registro e alerta diferente quando o ponto falha.', 'tela' => false, 'base' => false],
        // Ponto (spec ponto-desenho-0811 §7 e E15): rótulo e descrição do bj-recursos.js. Nasce ligada (sem linha em
        // `recurso_estado`); só emite com o segredo do HMAC no servidor ({@see \App\Ponto\Service\FuncaoDoComprovante}).
        // Esta é a camada "Global": como a geolocalização, tem também a camada "Escritório" em ponto_config_escritorio.
        ['g' => self::GRUPO_FUNCOES, 'chave' => 'ponto-comprovante', 't' => 'Ponto: comprovante em imagem', 'ic' => 'bi-receipt', 'd' => "Imagem em alta definição com código de validação, QR Code, marca d'água e padrões de segurança.", 'tela' => false, 'base' => false],
        ['g' => self::GRUPO_FUNCOES, 'chave' => 'ponto-geo', 't' => 'Ponto: geolocalização', 'ic' => 'bi-geo-alt', 'd' => 'Exige que o registro seja feito dentro do raio de uma sede.', 'tela' => false, 'base' => false],
        // O reconhecimento facial (spec facial-sem-fornecedor-m19-1, M19.1), na ordem do desenho 16 (`FEATS`, L419): ao
        // contrário das outras funções do Ponto, a camada "Global" nasce DESLIGADA (a Version20261201200000 grava
        // `ativo = false` em recurso_estado) até a medição da taxa de falha. Sem rota própria: as rotas `ponto_facial_*`
        // seguem a tela do Ponto e conferem a função no caso de uso, menos `ponto_facial_excluir` (ROTAS_SEMPRE_ABERTAS).
        ['g' => self::GRUPO_FUNCOES, 'chave' => 'ponto-facial', 't' => 'Ponto: reconhecimento facial', 'ic' => 'bi-person-bounding-box', 'd' => 'Confirma a identidade pela câmera, com cadastro e autorização prévios. Confere quem bateu, mas não resiste a vídeo de boa qualidade, máscara, deepfake ou câmera virtual.', 'tela' => false, 'base' => false],
        ['g' => self::GRUPO_FUNCOES, 'chave' => 'ponto-lembrete', 't' => 'Ponto: lembrete de saída', 'ic' => 'bi-bell', 'd' => 'Avisa quando passar do horário previsto e a saída não foi registrada.', 'tela' => false, 'base' => false],
        // A camada "Global" dos alertas de intervalo do Ponto (E11, P21 e P96): nasce ligada, sem linha em recurso_estado.
        // Sem rota: age na batida e no aviso do intervalo do cartão.
        ['g' => self::GRUPO_FUNCOES, 'chave' => 'ponto-alertas', 't' => 'Ponto: alertas de intervalo', 'ic' => 'bi-exclamation-triangle', 'd' => 'Avisa antes da batida sobre intervalo, interjornada e descanso semanal.', 'tela' => false, 'base' => false],
        // O aceite mensal da folha (spec ponto-desenho-0811, E16, P33): nasce ligado, como o comprovante, e só aparece
        // com o selo do HMAC no servidor ({@see \App\Ponto\Service\FuncaoDoAceite}). Camada "Global"; a "Escritório"
        // mora em ponto_config_escritorio. Sem rota própria: a assinatura (`ponto_folha_assinar`) segue a tela do Ponto.
        ['g' => self::GRUPO_FUNCOES, 'chave' => 'ponto-aceite', 't' => 'Ponto: aceite da folha', 'ic' => 'bi-pen', 'd' => 'O colaborador confirma ou registra ressalva na folha fechada.', 'tela' => false, 'base' => false],
        // A assinatura da folha com selfie e localização (spec ponto-folha-code128-e-selfie, M16.1, §3; desenho de 01/12,
        // L438): a camada "Global" nasce ligada (sem linha em recurso_estado), mas a "Escritório", em
        // ponto_config_escritorio, nasce DESLIGADA (L445). Sem rota própria: age no "Assinar folha".
        ['g' => self::GRUPO_FUNCOES, 'chave' => 'ponto-assinatura-selfie', 't' => 'Ponto: assinatura da folha com selfie e localização', 'ic' => 'bi-camera', 'd' => 'Para assinar a folha, o colaborador tira uma selfie e registra a localização. Vale como padrão do escritório; em Colaboradores dá para ligar ou desligar por pessoa.', 'tela' => false, 'base' => false],
        // Conector de I.A. (spec mcp-remoto-oauth.md, decisão 14.a, nível 1): a chave geral que desliga o conector de todos
        // os escritórios de uma vez. Nasce ligada (sem linha em recurso_estado); o que nasce falso é a liberação por
        // escritório (conector_ia_escritorio). Sem rota de propósito: o /oauth/* e o /mcp não podem receber o
        // redirecionamento do guarda de rota; quem confere é o App\Conector\Service\LiberacaoDoConector.
        ['g' => self::GRUPO_FUNCOES, 'chave' => 'conector_ia', 't' => 'Conector de I.A.', 'ic' => 'bi-plug', 'd' => 'Conecta o BlueJus ao Claude e ao ChatGPT da conta de cada pessoa', 'tela' => false, 'base' => false],
        // Blocos da tela Contribuição (pedido do Farlei de 01/12/2026, M1): rótulos e ícones do bj-recursos.js, descrições da
        // aba Financeiro > Tela Contribuição do desenho 05 (`finVals`). Desligado, o bloco some para os usuários e o Master o
        // vê marcado (`recurso_visivel` e `recurso_marca` na página). Sem rota: agem só na marcação. Nascem ligados, sem
        // linha em recurso_estado. O "Indique e ganhe" da mesma lista é a chave `indique`, acima.
        ['g' => self::GRUPO_CONTRIBUICAO, 'chave' => 'ctb-black', 't' => 'Cartão da campanha', 'ic' => 'bi-lightning-charge', 'd' => 'Chamada da campanha em andamento, com o botão para conhecer.', 'tela' => false, 'base' => false],
        ['g' => self::GRUPO_CONTRIBUICAO, 'chave' => 'ctb-convenio', 't' => 'Convênio OAB', 'ic' => 'bi-award', 'd' => 'Parceria que mantém o BlueJus gratuito e o botão para recomendar à subseção.', 'tela' => false, 'base' => false],
        ['g' => self::GRUPO_CONTRIBUICAO, 'chave' => 'ctb-faq', 't' => 'Perguntas frequentes', 'ic' => 'bi-question-circle', 'd' => 'Bloco "Gratuito de verdade".', 'tela' => false, 'base' => false],
        ['g' => self::GRUPO_CONTRIBUICAO, 'chave' => 'ctb-quem', 't' => 'Quem somos', 'ic' => 'bi-building', 'd' => 'Apresentação, missão e dados da empresa.', 'tela' => false, 'base' => false],
        ['g' => self::GRUPO_CONTRIBUICAO, 'chave' => 'ctb-espaco', 't' => 'Seu espaço de armazenamento', 'ic' => 'bi-hdd-stack', 'd' => 'Barra de uso e os pacotes Free, Essencial, Profissional e Avançado.', 'tela' => false, 'base' => false],
        ['g' => self::GRUPO_CONTRIBUICAO, 'chave' => 'ctb-sug', 't' => 'Contribua para o sistema', 'ic' => 'bi-lightbulb', 'd' => 'Envio de sugestões e melhorias.', 'tela' => false, 'base' => false],
        ['g' => self::GRUPO_CONTRIBUICAO, 'chave' => 'ctb-apoie', 't' => 'Apoie o BlueJus', 'ic' => 'bi-heart', 'd' => 'Contribuição voluntária por Pix.', 'tela' => false, 'base' => false],
        ['g' => self::GRUPO_CONTRIBUICAO, 'chave' => 'ctb-suporte', 't' => 'Suporte e ajuda', 'ic' => 'bi-headset', 'd' => 'Canais de atendimento.', 'tela' => false, 'base' => false],
    ];

    /**
     * Prefixos do NOME da rota de cada chave (§4). A primeira chave que casar vence.
     *
     * @var array<string, list<string>>
     */
    public const ROTAS = [
        'dashboard'   => ['dashboard_'],
        'expedientes' => ['pasta_show'],
        'metas'       => ['tarefa_minhas'],
        'trabalho'    => ['trabalho_externo_'],
        'peticionar'  => ['pasta_peticionar'],
        'novidades'   => ['novidades_'],
        'assistente'  => ['inteligencia_agente'],
        // Push compartilhado: a página pública /p/{endereco} e a API da pasta que gera e renova os links (revogar fica sempre aberto, abaixo).
        'pushpub'     => ['push_compartilhado', 'pasta_push_links_'],
        // Vagas públicas (frente trabalho-externo-vagas-publicas): a página pública, o link curto e o "compartilhar".
        // Prefixos mais longos que o `trabalho_externo_` da chave `trabalho`: vence o mais específico (chaveDaRota).
        'vagaspub'    => ['trabalho_externo_vagas_publicas', 'trabalho_externo_vagas_link', 'trabalho_externo_vagas_compartilhar'],
        // Contribua (frentes da f6): a página e as ações dela. O webhook do banco fica sempre aberto (abaixo).
        'contribua'   => ['contribua_'],
        // BlueJus Voto: toda rota do domínio começa com `voto_`.
        'voto'        => ['voto_'],
        // WhatsApp: toda rota do domínio começa com `whatsapp_`.
        'whatsapp'    => ['whatsapp_'],
        // Assinatura de documentos: a página, o JSON e os arquivos da tela.
        'assinatura'  => ['assinatura_eletronica_'],
        // Ponto Eletrônico: a tela, a batida e o resto do domínio (menos as três rotas globais, abaixo).
        'ponto'       => ['ponto_'],
    ];

    /**
     * Rotas EXATAS que ficam abertas mesmo dentro de uma chave desligada: o link público de convite
     * do Trabalho Externo, aberto por quem ainda nem tem conta. Lista exata, e não prefixo: as rotas
     * internas de convite (`trabalho_externo_convite_reenviar`, `_revogar`) são API logada e seguem
     * a chave `trabalho`.
     *
     * @var list<string>
     */
    public const ROTAS_SEMPRE_ABERTAS = [
        'trabalho_externo_convite',
        'trabalho_externo_convite_criar_conta',
        'trabalho_externo_convite_aceitar',
        // Webhook do banco (Contribua): pagamento confirmado não pode ser recusado por uma tela desligada.
        'contribua_webhook_cora',
        // Aviso da Meta (WhatsApp 2.1): a Meta desativa o webhook que falha muito, e o escritório já conectado não pode
        // perder mensagem porque uma chave foi desligada. Quem prova a origem é a assinatura.
        'whatsapp_webhook_verificar',
        'whatsapp_webhook_receber',
        // Revogar o link externo do Push: tirar acesso nunca pode ficar travado por uma tela desligada.
        // Gerar e renovar seguem a chave `pushpub`.
        'pasta_push_links_revogar',
        // Ponto: o estado do dia (atalho do avatar), o alerta de horário e o cartão de pendência rodam em toda tela.
        // Com a tela desligada o atalho mostra o estado, sem o botão de registrar; `ponto_batida` cai com a tela.
        'ponto_estado_do_dia',
        'ponto_alerta_horario',
        'ponto_pendencia_do_dia',
        // LGPD (M19.1): "Excluir meu cadastro" facial funciona com a tela `ponto` desligada; tirar o dado biométrico
        // nunca fica travado. Autorizar e recusar caem com a tela.
        'ponto_facial_excluir',
    ];

    /** @return list<string> as 38 chaves, na ordem da primeira aparição. */
    public static function chaves(): array
    {
        return array_values(array_unique(array_column(self::LINHAS, 'chave')));
    }

    public static function existe(string $chave): bool
    {
        return in_array($chave, self::chaves(), true);
    }

    public static function ehEssencial(string $chave): bool
    {
        foreach (self::LINHAS as $linha) {
            if ($linha['chave'] === $chave && $linha['base']) {
                return true;
            }
        }

        return false;
    }

    /** Título da primeira linha da chave ("Contribua", e não "Contribua (atalho)"); null se desconhecida. */
    public static function titulo(string $chave): ?string
    {
        foreach (self::LINHAS as $linha) {
            if ($linha['chave'] === $chave) {
                return $linha['t'];
            }
        }

        return null;
    }

    /** Chave que a rota representa, ou null para rota fora do mapa (que nunca é bloqueada). */
    public static function chaveDaRota(string $rota): ?string
    {
        if ($rota === '' || in_array($rota, self::ROTAS_SEMPRE_ABERTAS, true)) {
            return null;
        }

        // Vence o prefixo mais longo: `trabalho_externo_vagas_publicas` (vagaspub) antes de `trabalho_externo_` (trabalho).
        $achada = null;
        $tamanho = 0;
        foreach (self::ROTAS as $chave => $prefixos) {
            foreach ($prefixos as $prefixo) {
                if (strlen($prefixo) > $tamanho && str_starts_with($rota, $prefixo)) {
                    $achada = $chave;
                    $tamanho = strlen($prefixo);
                }
            }
        }

        return $achada;
    }
}
