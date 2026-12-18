<?php

declare(strict_types=1);

namespace App\Tests\Master\Unit;

use App\Master\Service\CatalogoDeRecursos;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Catálogo fixo das telas e recursos (spec perfis-1.2-telas-e-recursos, R1, R3, R8 e §4).
 */
#[CoversClass(CatalogoDeRecursos::class)]
final class CatalogoDeRecursosTest extends TestCase
{
    #[TestDox('42 linhas, 41 chaves (Contribua e o atalho dividem a chave) e 2 essenciais')]
    public function testTamanhoDoCatalogo(): void
    {
        self::assertCount(42, CatalogoDeRecursos::LINHAS);
        self::assertCount(41, CatalogoDeRecursos::chaves());
        self::assertSame(2, count(array_filter(CatalogoDeRecursos::LINHAS, static fn (array $l): bool => $l['base'])));
        self::assertTrue(CatalogoDeRecursos::ehEssencial('lista'));
        self::assertTrue(CatalogoDeRecursos::ehEssencial('meuperfil'));
        self::assertFalse(CatalogoDeRecursos::ehEssencial('dashboard'));
        self::assertFalse(CatalogoDeRecursos::ehEssencial('ponto'), 'a tela do Ponto desliga (E7)');
        self::assertFalse(CatalogoDeRecursos::ehEssencial('ponto-geo'));
        self::assertFalse(CatalogoDeRecursos::ehEssencial('ponto-alertas'));
        foreach (['ponto-animacao', 'ponto-sons', 'ponto-lembrete'] as $funcaoDaE8) {
            self::assertFalse(CatalogoDeRecursos::ehEssencial($funcaoDaE8), $funcaoDaE8 . ' desliga (E8)');
        }
        self::assertFalse(CatalogoDeRecursos::ehEssencial('ponto-aceite'), 'o aceite da folha desliga (E16)');
        self::assertFalse(CatalogoDeRecursos::ehEssencial('ponto-facial'), 'o reconhecimento facial desliga (M19.1)');
        self::assertFalse(CatalogoDeRecursos::ehEssencial('ponto-assinatura-selfie'), 'a assinatura com selfie desliga (M16.1)');
        self::assertFalse(CatalogoDeRecursos::ehEssencial('conector_ia'), 'o Master desliga o conector de todos (14.a)');
        self::assertSame(['contribua', 'contribua'], array_values(array_map(
            static fn (array $l): string => $l['chave'],
            array_filter(CatalogoDeRecursos::LINHAS, static fn (array $l): bool => str_starts_with($l['t'], 'Contribua') && $l['g'] !== CatalogoDeRecursos::GRUPO_CONTRIBUICAO),
        )));
    }

    #[TestDox('grupos e ordem do bj-recursos.js, mais a Assinatura, o Ponto, o comprovante, os alertas, a E8, o aceite do Ponto, a assinatura com selfie (M16.1), a facial do Ponto e o conector de I.A., mais o WhatsApp: 14 Telas, 7 Menu do usuário, 13 Funções e 8 da Tela Contribuição')]
    public function testGruposEOrdem(): void
    {
        $porGrupo = array_count_values(array_column(CatalogoDeRecursos::LINHAS, 'g'));
        self::assertSame(['Telas' => 14, 'Menu do usuário' => 7, 'Funções' => 13, 'Tela Contribuição' => 8], $porGrupo);
        self::assertSame('dashboard', CatalogoDeRecursos::LINHAS[0]['chave']);
        self::assertSame('assinatura', CatalogoDeRecursos::LINHAS[12]['chave']);
        self::assertSame('Assinatura de documentos', CatalogoDeRecursos::titulo('assinatura'));
        self::assertSame('assistente', CatalogoDeRecursos::LINHAS[23]['chave']);
        self::assertSame(['Funções', 'indique', 'Indique e ganhe (recompensa por indicação)', 'bi-share', 'Painel de cupom e recompensa na tela Contribua e botão de indicação na barra', false, false], [CatalogoDeRecursos::LINHAS[21]['g'], CatalogoDeRecursos::LINHAS[21]['chave'], CatalogoDeRecursos::LINHAS[21]['t'], CatalogoDeRecursos::LINHAS[21]['ic'], CatalogoDeRecursos::LINHAS[21]['d'], CatalogoDeRecursos::LINHAS[21]['tela'], CatalogoDeRecursos::LINHAS[21]['base']], 'Indique e ganhe vem antes do Chat I.A, como no bj-recursos.js');
        self::assertSame('ponto', CatalogoDeRecursos::LINHAS[8]['chave'], 'Ponto entra nas Telas, antes do Voto');
        self::assertSame('Ponto Eletrônico', CatalogoDeRecursos::titulo('ponto'));
        self::assertTrue(CatalogoDeRecursos::LINHAS[8]['tela']);
        // As funções do Ponto na ordem do bj-recursos.js do desenho 16: a tela cheia e os sons (E8), o comprovante (E15)
        // antes da geolocalização (E7), o reconhecimento facial (M19.1) logo depois dela, o lembrete antes dos alertas de
        // intervalo, e o aceite da folha (E16) e a assinatura com selfie (M16.1) por último, como no FEATS (E8, E11, E16 e L419).
        self::assertSame(
            [
                ['Funções', 'ponto-animacao', 'Ponto: validação em tela cheia', 'bi-clock-history', 'Relógio completando a volta e confirmação ocupando toda a tela.', false, false],
                ['Funções', 'ponto-sons', 'Ponto: sons', 'bi-volume-up', 'Plim no registro e alerta diferente quando o ponto falha.', false, false],
                ['Funções', 'ponto-comprovante', 'Ponto: comprovante em imagem', 'bi-receipt', "Imagem em alta definição com código de validação, QR Code, marca d'água e padrões de segurança.", false, false],
                ['Funções', 'ponto-geo', 'Ponto: geolocalização', 'bi-geo-alt', 'Exige que o registro seja feito dentro do raio de uma sede.', false, false],
                ['Funções', 'ponto-facial', 'Ponto: reconhecimento facial', 'bi-person-bounding-box', 'Confirma a identidade pela câmera, com cadastro e autorização prévios. Confere quem bateu, mas não resiste a vídeo de boa qualidade, máscara, deepfake ou câmera virtual.', false, false],
                ['Funções', 'ponto-lembrete', 'Ponto: lembrete de saída', 'bi-bell', 'Avisa quando passar do horário previsto e a saída não foi registrada.', false, false],
                ['Funções', 'ponto-alertas', 'Ponto: alertas de intervalo', 'bi-exclamation-triangle', 'Avisa antes da batida sobre intervalo, interjornada e descanso semanal.', false, false],
                ['Funções', 'ponto-aceite', 'Ponto: aceite da folha', 'bi-pen', 'O colaborador confirma ou registra ressalva na folha fechada.', false, false],
                ['Funções', 'ponto-assinatura-selfie', 'Ponto: assinatura da folha com selfie e localização', 'bi-camera', 'Para assinar a folha, o colaborador tira uma selfie e registra a localização. Vale como padrão do escritório; em Colaboradores dá para ligar ou desligar por pessoa.', false, false],
            ],
            array_map(
                static fn (array $l): array => [$l['g'], $l['chave'], $l['t'], $l['ic'], $l['d'], $l['tela'], $l['base']],
                array_slice(CatalogoDeRecursos::LINHAS, 24, 9),
            ),
        );
        self::assertSame(
            ['Funções', 'conector_ia', 'Conector de I.A.', false, false],
            [CatalogoDeRecursos::LINHAS[33]['g'], CatalogoDeRecursos::LINHAS[33]['chave'], CatalogoDeRecursos::LINHAS[33]['t'], CatalogoDeRecursos::LINHAS[33]['tela'], CatalogoDeRecursos::LINHAS[33]['base']],
            'o conector de I.A. entra por último nas Funções, depois do Ponto (spec mcp-remoto-oauth, 14.a)',
        );
        self::assertSame('Contribua', CatalogoDeRecursos::titulo('contribua'), 'título da primeira linha da chave');
        self::assertSame('Voto', CatalogoDeRecursos::titulo('voto'), 'Voto entra nas Telas, depois do Contribua (bj-recursos.js do desenho 18)');
        self::assertNull(CatalogoDeRecursos::titulo('inexistente'));
        self::assertFalse(CatalogoDeRecursos::existe('inexistente'));
    }

    #[DataProvider('rotas')]
    #[TestDox('mapa de rotas da §4: $rota => $chave')]
    public function testChaveDaRota(string $rota, ?string $chave): void
    {
        self::assertSame($chave, CatalogoDeRecursos::chaveDaRota($rota));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function rotas(): iterable
    {
        yield 'dashboard' => ['dashboard_index', 'dashboard'];
        yield 'assinatura' => ['assinatura_eletronica_index', 'assinatura'];
        yield 'assinatura (JSON)' => ['assinatura_eletronica_documentos', 'assinatura'];
        yield 'pasta' => ['pasta_show', 'expedientes'];
        yield 'metas' => ['tarefa_minhas', 'metas'];
        yield 'trabalho externo' => ['trabalho_externo_index', 'trabalho'];
        yield 'convite público do trabalho externo fica aberto' => ['trabalho_externo_convite', null];
        yield 'aceite do convite fica aberto' => ['trabalho_externo_convite_aceitar', null];
        yield 'criação de conta pelo convite fica aberta' => ['trabalho_externo_convite_criar_conta', null];
        yield 'reenviar convite (API logada) segue a chave' => ['trabalho_externo_convite_reenviar', 'trabalho'];
        yield 'revogar convite (API logada) segue a chave' => ['trabalho_externo_convite_revogar', 'trabalho'];
        yield 'peticionar' => ['pasta_peticionar_upload', 'peticionar'];
        yield 'novidades' => ['novidades_index', 'novidades'];
        yield 'agentes da pasta' => ['inteligencia_agentes_painel', 'assistente'];
        yield 'página pública do push compartilhado' => ['push_compartilhado', 'pushpub'];
        yield 'código do push compartilhado' => ['push_compartilhado_codigo', 'pushpub'];
        yield 'gerar link externo do push na pasta' => ['pasta_push_links_gerar', 'pushpub'];
        yield 'renovar link externo do push segue a chave' => ['pasta_push_links_renovar', 'pushpub'];
        yield 'revogar link externo do push fica sempre aberto' => ['pasta_push_links_revogar', null];
        yield 'listar links do push segue a chave' => ['pasta_push_links_listar', 'pushpub'];
        yield 'recusar renovação do link segue a chave' => ['pasta_push_links_recusar', 'pushpub'];
        yield 'pedido de renovação na página pública segue a chave' => ['push_compartilhado_renovacao', 'pushpub'];
        yield 'página pública de vagas é vagaspub, não trabalho' => ['trabalho_externo_vagas_publicas', 'vagaspub'];
        yield 'link curto de vagas é vagaspub' => ['trabalho_externo_vagas_link', 'vagaspub'];
        yield 'compartilhar vagas é vagaspub' => ['trabalho_externo_vagas_compartilhar', 'vagaspub'];
        yield 'demais rotas de vagas seguem trabalho' => ['trabalho_externo_vagas', 'trabalho'];
        yield 'página do Contribua' => ['contribua_index', 'contribua'];
        yield 'tela do Voto' => ['voto_index', 'voto'];
        yield 'tela do WhatsApp' => ['whatsapp_index', 'whatsapp'];
        yield 'tela do Ponto' => ['ponto_index', 'ponto'];
        yield 'batida do Ponto cai com a tela' => ['ponto_batida', 'ponto'];
        yield 'chave Escritório do Ponto cai com a tela' => ['ponto_configuracao_funcao', 'ponto'];
        yield 'limite e prazo do banco do Ponto caem com a tela' => ['ponto_configuracao_banco_de_horas', 'ponto'];
        yield 'estado do dia do Ponto (atalho do avatar) fica aberto' => ['ponto_estado_do_dia', null];
        yield 'alerta de horário do Ponto fica aberto' => ['ponto_alerta_horario', null];
        yield 'pendência do dia do Ponto fica aberta' => ['ponto_pendencia_do_dia', null];
        yield 'pedido de espaço do Contribua' => ['contribua_espaco_pedido', 'contribua'];
        yield 'webhook do banco fica sempre aberto' => ['contribua_webhook_cora', null];
        yield 'lista de pastas (essencial) não é mapeada' => ['expediente_index', null];
        yield 'política de privacidade continua aberta' => ['legal_politica_privacidade', null];
        yield 'painel do Master' => ['master_painel', null];
        yield 'o /oauth/authorize do conector não é mapeado (a liberação é conferida no código)' => ['conector_oauth_autorizar', null];
        yield 'o /oauth/token do conector não é mapeado' => ['conector_oauth_token', null];
        yield 'sem rota' => ['', null];
    }

    #[TestDox('Os 8 blocos da tela Contribuição (pedido de 01/12, M1) fecham o catálogo, na ordem do desenho, sem rota e sem essencial')]
    public function testBlocosDaTelaContribuicao(): void
    {
        $linhas = array_slice(CatalogoDeRecursos::LINHAS, 34);

        self::assertSame(['ctb-black', 'ctb-convenio', 'ctb-faq', 'ctb-quem', 'ctb-espaco', 'ctb-sug', 'ctb-apoie', 'ctb-suporte'], array_column($linhas, 'chave'));
        self::assertSame([CatalogoDeRecursos::GRUPO_CONTRIBUICAO], array_values(array_unique(array_column($linhas, 'g'))));
        self::assertSame([false], array_values(array_unique(array_column($linhas, 'base'))));
        foreach ($linhas as $l) {
            self::assertArrayNotHasKey($l['chave'], CatalogoDeRecursos::ROTAS);
        }
    }
}
