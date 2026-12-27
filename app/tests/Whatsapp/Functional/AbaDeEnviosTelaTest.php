<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Functional;

use App\Entity\Tenant\Tenant;
use App\Shared\Telefone\TelefoneE164;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Whatsapp\Controller\EnviosDoWhatsappController;
use App\Whatsapp\DTO\AbaDeEnviosOutput;
use App\Whatsapp\DTO\AndamentoDaCampanhaOutput;
use App\Whatsapp\Entity\CampanhaDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\DestinoDaCampanha;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDoModelo;
use App\Whatsapp\Enum\SituacaoDoModelo;
use App\Whatsapp\UseCase\ObterAbaDeEnviosUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Tela do PR 3.1 do WhatsApp (desenho 22, linhas 490 a 540; F105 a F115 e F113): a aba Envios pela rota
 * whatsapp_envios_aba e plugada na central. Arranjo por filho direto, textos literais do desenho (com os ajustes da B14
 * e da B15), os estados sem elegíveis, com a fila ativa (enviando e pausada) e o colaborador sem a aba.
 */
#[CoversClass(EnviosDoWhatsappController::class)]
#[CoversClass(ObterAbaDeEnviosUseCase::class)]
#[CoversClass(AbaDeEnviosOutput::class)]
#[CoversClass(AndamentoDaCampanhaOutput::class)]
final class AbaDeEnviosTelaTest extends JusPrimeWebTestCase
{
    use MontagemFuncionalDoWhatsapp;

    /** As 6 regras do F105 (desenho L1223), com a primeira e a quinta ajustadas pela B14 e pela B15. */
    private const REGRAS = [
        '· Só vai quem está na lista: ficam fora quem pediu descadastramento, os contatos bloqueados, quem não tem número e as conversas arquivadas. Mensagem que o cliente não espera derruba a qualidade do número e pode restringir a conta.',
        '· Fora da janela de 24 horas, só modelo aprovado pela Meta, na categoria certa: marketing, utilidade ou autenticação.',
        '· O limite conta destinatários únicos em 24 horas, não mensagens. Começa em 250 e sobe para 2.000, 10.000, 100.000 e ilimitado, conforme verificação e qualidade.',
        '· Desde outubro de 2025 o limite é do portfólio de negócios da Meta e vale para todos os números dele, não para cada número separado.',
        '· Cada mensagem entregue é cobrada pela Meta. Quem tem o descadastramento registrado sai da lista na hora e não entra em nenhum envio em massa.',
        '· Quem responde à campanha abre uma conversa e cai na fila de atendimento como qualquer outro cliente.',
    ];

    private int $telefones = 0;

    protected function setUp(): void
    {
        $this->montar();
    }

    #[TestDox('primário: as faixas, linhas, KPIs e botões do desenho como filhos diretos da caixa da aba, na ordem do desenho')]
    public function testArranjo(): void
    {
        $tenant = $this->cenario();
        $this->modelo($tenant, 'atualizacao_processual');
        $this->contato($tenant, 'Maria Souza');
        $bloqueado = $this->contato($tenant, 'Pedro Bloqueado');
        $bloqueado->bloquear(null, new \DateTimeImmutable());
        $this->em->flush();

        $c = $this->aba();

        self::assertSame(1, $c->filter('section.waC.wa-ev[data-screen-label="Envio em massa"]')->count());
        self::assertSame(
            ['Envio em massa, pelas regras da Meta', 'Importar lista de contatos'],
            $c->filter('section.wa-ev > .waH')->each(static fn (Crawler $n): string => trim($n->text())),
        );
        self::assertSame(1, $c->filter('section.wa-ev > .waH > i.bi-megaphone')->count());
        self::assertSame(1, $c->filter('section.wa-ev > .waH.wa-ev-h2 > i.bi-upload')->count());

        // A ordem das linhas e faixas, de cima para baixo (desenho L491 a L538).
        self::assertSame(
            ['waH', 'waLin wa-ev-regras', 'waLin wa-ev-escolha', 'waLin wa-ev-campos', 'waLin wa-ev-previa', 'waKpis wa-ev-kpis', 'waLin wa-ev-quando', 'waLin wa-ev-fora', 'waH wa-ev-h2', 'waLin wa-ev-imp', 'waLin wa-ev-fila', 'waLin wa-ev-final'],
            $c->filter('section.wa-ev > *')->each(static fn (Crawler $n): string => (string) $n->attr('class')),
        );

        self::assertSame('Antes de disparar, confira', $c->filter('section.wa-ev > .wa-ev-regras > b.wa-ev-regras-t')->text());
        self::assertCount(6, $c->filter('section.wa-ev > .wa-ev-regras > .wa-ev-regras-l > div'));
        self::assertSame(['Público', 'Modelo aprovado'], $c->filter('section.wa-ev > .wa-ev-escolha > label > span.waL')->each(static fn (Crawler $n): string => $n->text()));
        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-escolha > label.wa-ev-publico > select.waSel[data-ev-publico]'));
        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-escolha > label.wa-ev-modelo > select.waSel[data-ev-modelo]'));
        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-escolha > .wa-ev-cat'));
        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-previa > .waSecT + .wa-ev-previa-txt'));

        self::assertCount(4, $c->filter('section.wa-ev > .wa-ev-kpis > .waKpi'));
        self::assertCount(3, $c->filter('section.wa-ev > .wa-ev-kpis > .waKpi > span.waKpiV + span.waKpiR'));
        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-kpis > .waKpi.wa-ev-acoes > button.waB2[data-ev-teste] > i.bi-eyeglasses'));
        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-kpis > .waKpi.wa-ev-acoes > button.waB2[data-ev-agendar] > i.bi-calendar-check'));
        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-quando[hidden] > label > input.waIn[type="datetime-local"]'));

        self::assertCount(1, $c->filter('section.wa-ev > .waLin.wa-ev-fora > i.bi-slash-circle + span.wa-ev-fora-r + span.wa-ev-fora-n'));

        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-imp > .wa-ev-imp-txt > b'));
        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-imp > label.waCheck.wa-ev-decl > input[type="checkbox"]:not([checked])'));
        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-imp > .wa-ev-imp-acoes > label.waB1.wa-ev-escolher > input[type="file"][accept=".csv,.txt"][disabled][hidden]'));
        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-imp > .wa-ev-imp-acoes > label.waB1 > i.bi-filetype-csv'));
        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-imp > .wa-ev-imp-acoes > button.waB2[data-ev-modelo-planilha] > i.bi-download'));
        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-imp > .wa-ev-imp-acoes > span.waNota[data-ev-imp-txt]'));

        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-fila[hidden] > .wa-ev-fila-topo > button.waB2[data-ev-pausar]'));
        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-fila > .wa-ev-fila-topo > button.waB2.wa-ev-cancelar > i.bi-x-circle'));
        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-fila > .wa-ev-barra > .wa-ev-barra-v'));
        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-final > button.waB1[data-ev-enviar]:not([disabled]):not([hidden]) > i.bi-send'));
        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-final > span.waNota[data-ev-aviso]'));

        self::assertCount(0, $c->filter('.card, .modal, .btn, .form-select, .form-control'), 'nada de componente do sistema');
        self::assertCount(1, $c->filter('link[rel="stylesheet"][href$="css/whatsapp-envios.css"]'));
        self::assertCount(1, $c->filter('script[src$="js/whatsapp/envios.js"][defer]'));
        $raiz = $c->filter('[data-wa-envios]');
        self::assertSame('/whatsapp/envios/campanhas/__ID__', $raiz->attr('data-url-campanha'));
        self::assertSame('/whatsapp/envios/campanhas/__ID__/__ACAO__', $raiz->attr('data-url-controlar'));
        self::assertSame('/whatsapp/envios/exportar/modelo', $raiz->attr('data-url-modelo-planilha'));
        self::assertSame('3', $raiz->attr('data-ritmo'));
        self::assertSame('null', $raiz->attr('data-andamento'));
        $gerente = static::getContainer()->get('security.csrf.token_manager');
        self::assertInstanceOf(CsrfTokenManagerInterface::class, $gerente);
        self::assertTrue($gerente->isTokenValid(new CsrfToken('whatsapp_envios', (string) $raiz->attr('data-token'))), 'o CSRF é o whatsapp_envios');
    }

    #[TestDox('os textos literais do desenho: regras, público, modelo, categoria, prévia, KPIs, fora da lista, importar e aviso')]
    public function testTextos(): void
    {
        $tenant = $this->cenario();
        $this->modelo($tenant, 'atualizacao_processual', 'Olá, tudo certo com o seu processo.', CategoriaDoModelo::Utilidade);
        $this->modelo($tenant, 'pendente_na_meta', 'Texto.', CategoriaDoModelo::Utilidade, SituacaoDoModelo::Pendente);
        $this->contato($tenant, 'Maria Souza');
        $this->contato($tenant, 'João Lima');
        $this->arquivar($this->contato($tenant, 'Ana Arquivada'));
        $this->contato($tenant, 'Pedro Bloqueado')->bloquear(null, new \DateTimeImmutable());
        $this->em->flush();

        $c = $this->aba();

        self::assertSame(self::REGRAS, $c->filter('.wa-ev-regras-l > div')->each(static fn (Crawler $n): string => $n->text()));
        self::assertSame(['Todos os contatos'], $c->filter('[data-ev-publico] > option')->each(static fn (Crawler $n): string => $n->text()));
        self::assertSame(['atualizacao_processual'], $c->filter('[data-ev-modelo] > option')->each(static fn (Crawler $n): string => trim($n->text())), 'só o aprovado na Meta');
        self::assertSame('Categoria utilidade.', $c->filter('[data-ev-categoria]')->text());
        self::assertSame('Prévia da mensagem', $c->filter('.wa-ev-previa > .waSecT')->text());
        self::assertSame('Olá, tudo certo com o seu processo.', $c->filter('[data-ev-previa]')->text());

        self::assertSame(['2', '2', 'Não informado'], $c->filter('.wa-ev-kpis > .waKpi > .waKpiV')->each(static fn (Crawler $n): string => $n->text()));
        self::assertSame(['Destinatários elegíveis', 'Fora da lista', 'Limite em 24h (faixa atual)'], $c->filter('.wa-ev-kpis > .waKpi > .waKpiR')->each(static fn (Crawler $n): string => $n->text()));
        self::assertSame(['Enviar teste', 'Agendar envio'], $c->filter('.wa-ev-acoes > button')->each(static fn (Crawler $n): string => trim($n->text())));
        self::assertSame('Manda só para o número do escritório, para conferir o texto antes', $c->filter('[data-ev-teste]')->attr('data-tip'));
        self::assertSame('O servidor dispara no dia e hora marcados, dentro do horário de atendimento', $c->filter('[data-ev-agendar]')->attr('data-tip'));
        self::assertSame(
            ['Contato bloqueado|1 contato(s)', 'Conversa arquivada|1 contato(s)'],
            $c->filter('.wa-ev-fora')->each(static fn (Crawler $n): string => $n->filter('.wa-ev-fora-r')->text() . '|' . $n->filter('.wa-ev-fora-n')->text()),
        );
        self::assertSame('Planilha em CSV com as colunas Nome; Telefone; Etiqueta; Consentimento; Origem do consentimento. Telefone com DDD. Consentimento aceita sim ou não, e o sim fica registrado no contato.', $c->filter('.wa-ev-imp-txt')->text());
        self::assertSame('Declaro que os contatos desta lista autorizaram receber mensagens do escritório, e que a origem dessa autorização está indicada na planilha.', $c->filter('.wa-ev-decl > span')->text());
        self::assertSame('Escolher a planilha', trim($c->filter('.wa-ev-escolher')->text()));
        self::assertSame('Baixar modelo da planilha', trim($c->filter('[data-ev-modelo-planilha]')->text()));
        self::assertSame('Marque a declaração para liberar a importação.', $c->filter('[data-ev-imp-txt]')->text());
        self::assertSame('Enviar em fila', trim($c->filter('[data-ev-enviar]')->text()));
        self::assertSame('Serão 2 destinatários únicos, enviados em fila com intervalo. Tudo fica registrado com autor, modelo e horário.', $c->filter('[data-ev-aviso]')->text(), 'sem o limite lido da Meta, sem a frase do limite');

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('consentimento registrado', $html, 'B14: o consentimento não trava o envio');
        self::assertStringNotContainsString('com consentimento', $html, 'B14');
        self::assertStringNotContainsString('fora de qualquer envio', $html, 'B14');
        self::assertDoesNotMatchRegularExpression('/[—–]|&mdash;|&ndash;/u', $html);
    }

    #[TestDox('limite lido da Meta: o KPI e o aviso mostram o limite (250 e 2.000)')]
    public function testLimite(): void
    {
        $tenant = $this->cenario(2000);
        $this->modelo($tenant, 'atualizacao_processual');
        $this->contato($tenant, 'Maria Souza');

        $c = $this->aba();

        self::assertSame('2.000', $c->filter('[data-ev-kpi="limite"] > .waKpiV')->text());
        self::assertSame('Serão 1 destinatários únicos, dentro do limite de 2.000 em 24 horas, enviados em fila com intervalo. Tudo fica registrado com autor, modelo e horário.', $c->filter('[data-ev-aviso]')->text());
        self::assertSame('2000', $c->filter('[data-wa-envios]')->attr('data-limite'));
    }

    #[TestDox('sem elegíveis: KPI zero, "Enviar em fila" desabilitado e o aviso do servidor no lugar do "Sem consentimento registrado"')]
    public function testSemElegiveis(): void
    {
        $tenant = $this->cenario();
        $this->modelo($tenant, 'atualizacao_processual');

        $c = $this->aba();

        self::assertSame('0', $c->filter('[data-ev-kpi="elegiveis"] > .waKpiV')->text());
        self::assertCount(1, $c->filter('.wa-ev-final > button[data-ev-enviar][disabled]'));
        self::assertSame('Nenhum contato elegível neste público. Ajuste o público ou importe contatos.', $c->filter('[data-ev-aviso]')->text());
        self::assertCount(0, $c->filter('.wa-ev-fora'));
    }

    #[TestDox('sem modelo aprovado: o select diz que não há modelo e o envio fica desabilitado')]
    public function testSemModelo(): void
    {
        $tenant = $this->cenario();
        $this->contato($tenant, 'Maria Souza');

        $c = $this->aba();

        self::assertSame(['Nenhum modelo aprovado pela Meta'], $c->filter('[data-ev-modelo] > option')->each(static fn (Crawler $n): string => trim($n->text())));
        self::assertSame('', $c->filter('[data-ev-categoria]')->text());
        self::assertCount(1, $c->filter('button[data-ev-enviar][disabled]'));
    }

    #[TestDox('agendadas: cada uma na barra da fila do desenho (F112/F115), da mais próxima para a mais distante, com o texto e só o Cancelar; nenhum botão some')]
    public function testComAgendadas(): void
    {
        $tenant = $this->cenario();
        $modelo = $this->modelo($tenant, 'atualizacao_processual');
        $contatos = [$this->contato($tenant, 'Maria Souza'), $this->contato($tenant, 'João Lima')];
        $depois = $this->agendada($tenant, $modelo, $contatos, '2099-12-20 14:00:00');
        $antes = $this->agendada($tenant, $modelo, $contatos, '2099-12-19 09:30:00');

        $c = $this->aba();

        $linhas = $c->filter('section.wa-ev > .waLin.wa-ev-fila.wa-ev-agendada[data-ev-agendada]');
        self::assertSame([(string) $antes->getId(), (string) $depois->getId()], $linhas->each(static fn (Crawler $n): string => (string) $n->attr('data-ev-agendada')));
        self::assertSame(
            [
                'Campanha agendada para 19/12/2099 09:30, com 2 destinatário(s). O servidor dispara no horário, respeitando o expediente e o limite de 24 horas.',
                'Campanha agendada para 20/12/2099 14:00, com 2 destinatário(s). O servidor dispara no horário, respeitando o expediente e o limite de 24 horas.',
            ],
            $c->filter('.wa-ev-agendada > .wa-ev-fila-topo > b.wa-ev-fila-txt')->each(static fn (Crawler $n): string => $n->text()),
        );
        self::assertCount(2, $c->filter('.wa-ev-agendada > .wa-ev-fila-topo > button.waB2.wa-ev-cancelar[data-ev-cancelar-agendada]'));
        self::assertCount(0, $c->filter('.wa-ev-agendada [data-ev-pausar], .wa-ev-agendada .wa-ev-barra'));
        self::assertCount(1, $c->filter('section.wa-ev > [data-ev-fila][hidden]'), 'a fila do envio imediato continua escondida');
        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-agendada + .wa-ev-agendada + .wa-ev-final'), 'logo antes de Enviar em fila');
        foreach (['[data-ev-teste]', '[data-ev-agendar]', '[data-ev-enviar]'] as $botao) {
            self::assertCount(0, $c->filter($botao . '[hidden]'), $botao . ' continua com agendada');
        }
        self::assertCount(0, $c->filter('[data-ev-enviar][disabled]'));
        $agendadas = json_decode((string) $c->filter('[data-wa-envios]')->attr('data-agendadas'), true);
        self::assertSame([$antes->getId(), $depois->getId()], array_column($agendadas, 'id'));
    }

    #[TestDox('agendadas são do escritório: as de outro escritório não aparecem')]
    public function testAgendadasDeOutroEscritorio(): void
    {
        $outro = $this->escritorio();
        $this->conexaoConectada($outro, 'PN' . uniqid(), 'WABA' . uniqid());
        $this->agendada($outro, $this->modelo($outro, 'de_fora'), [$this->contato($outro, 'Pedro')], '2099-12-19 09:30:00');
        $tenant = $this->cenario();
        $this->modelo($tenant, 'atualizacao_processual');

        $c = $this->aba();

        self::assertCount(0, $c->filter('[data-ev-agendada]'));
        self::assertSame('[]', $c->filter('[data-wa-envios]')->attr('data-agendadas'));
    }

    #[TestDox('modelo sem variável: a linha dos campos existe vazia e escondida')]
    public function testModeloSemVariaveis(): void
    {
        $tenant = $this->cenario();
        $this->modelo($tenant, 'atualizacao_processual');

        $c = $this->aba();

        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-campos[hidden][data-ev-campos] > .wa-ev-campos-l[data-ev-campos-l]'));
        self::assertCount(0, $c->filter('[data-ev-var]'));
        self::assertSame('0', $c->filter('[data-ev-modelo] > option')->attr('data-variaveis'));
    }

    #[TestDox('modelo com variáveis: um campo por {{n}} abaixo de "Modelo aprovado", como no 2.5b, com o exemplo e a nota do {nome}')]
    public function testModeloComVariaveis(): void
    {
        $tenant = $this->cenario();
        $modelo = $this->modelo($tenant, 'lembrete', 'Olá, {{1}}. Sua audiência é {{2}}.');
        $modelo->editar(CategoriaDoModelo::Utilidade, 'Olá, {{1}}. Sua audiência é {{2}}.', ['Maria', ''], new \DateTimeImmutable());
        $modelo->mudarSituacao(SituacaoDoModelo::Aprovado, null, new \DateTimeImmutable());
        $this->contato($tenant, 'Maria Souza');
        $this->em->flush();

        $c = $this->aba();

        $linha = $c->filter('section.wa-ev > .wa-ev-escolha + .waLin.wa-ev-campos[data-ev-campos]');
        self::assertCount(1, $linha);
        self::assertNull($linha->attr('hidden'));
        $campos = $c->filter('section.wa-ev > .wa-ev-campos > .wa-ev-campos-l > .wa-ev-campo');
        self::assertSame(['Campo 1 ({{1}})', 'Campo 2 ({{2}})'], $campos->filter('label.waL')->each(static fn (Crawler $n): string => $n->text()));
        self::assertSame(['wa-ev-var-1', 'wa-ev-var-2'], $campos->filter('label.waL')->each(static fn (Crawler $n): string => (string) $n->attr('for')));
        self::assertSame(
            [['wa-ev-var-1', 'text', '1024', 'Por exemplo: Maria'], ['wa-ev-var-2', 'text', '1024', null]],
            $campos->filter('input.waIn[data-ev-var]')->each(static fn (Crawler $n): array => [$n->attr('id'), $n->attr('type'), $n->attr('maxlength'), $n->attr('placeholder')]),
        );
        self::assertSame('Escreva {nome} num campo e ele vira o nome de cada contato.', $c->filter('section.wa-ev > .wa-ev-campos > .waNota')->text());
        self::assertSame('Olá, {{1}}. Sua audiência é {{2}}.', $c->filter('[data-ev-previa]')->text());

        $opcao = $c->filter('[data-ev-modelo] > option');
        self::assertSame(['Olá, {{1}}. Sua audiência é {{2}}.', '2', '["Maria",""]'], [$opcao->attr('data-texto'), $opcao->attr('data-variaveis'), $opcao->attr('data-exemplos')]);
        self::assertSame('Maria Souza', $c->filter('[data-wa-envios]')->attr('data-contato'));
    }

    #[TestDox('fila ativa enviando: a barra do desenho com "Enviando i de N · próxima em 3s", Pausar e Cancelar; teste, agendar e enviar saem')]
    public function testComFilaEnviando(): void
    {
        $tenant = $this->cenario();
        $modelo = $this->modelo($tenant, 'atualizacao_processual');
        $campanha = $this->campanha($tenant, $modelo, [$this->contato($tenant, 'Maria Souza'), $this->contato($tenant, 'João Lima')]);

        $c = $this->aba();

        self::assertCount(1, $c->filter('section.wa-ev > .wa-ev-fila:not([hidden])'));
        self::assertSame('Enviando 1 de 2 · próxima em 3s', $c->filter('.wa-ev-fila-topo > b.wa-ev-fila-txt')->text());
        self::assertSame(['Pausar', 'Cancelar'], $c->filter('.wa-ev-fila-topo > button')->each(static fn (Crawler $n): string => trim($n->text())));
        self::assertCount(1, $c->filter('[data-ev-pausar] > i.bi-pause-fill'));
        self::assertSame('width:0%;', $c->filter('[data-ev-barra]')->attr('style'));
        self::assertCount(2, $c->filter('.wa-ev-acoes > button[data-ev-sem-fila][hidden]'));
        self::assertCount(1, $c->filter('.wa-ev-final > button[data-ev-enviar][hidden]'));
        $andamento = json_decode((string) $c->filter('[data-wa-envios]')->attr('data-andamento'), true);
        self::assertSame(['id' => $campanha->getId(), 'situacao' => 'enviando', 'modelo' => 'atualizacao_processual', 'feitos' => 0, 'total' => 2, 'enviadas' => 0, 'agendadaPara' => null], $andamento);
    }

    #[TestDox('fila pausada: "Pausado em i de N" e o botão Retomar com o ícone de tocar')]
    public function testComFilaPausada(): void
    {
        $tenant = $this->cenario();
        $modelo = $this->modelo($tenant, 'atualizacao_processual');
        $campanha = $this->campanha($tenant, $modelo, [$this->contato($tenant, 'Maria Souza')]);
        $campanha->pausar();
        $this->em->flush();

        $c = $this->aba();

        self::assertSame('Pausado em 0 de 1', $c->filter('[data-ev-fila-txt]')->text());
        self::assertSame('Retomar', trim($c->filter('[data-ev-pausar]')->text()));
        self::assertCount(1, $c->filter('[data-ev-pausar] > i.bi-play-fill'));
    }

    #[TestDox('na central: o primário vê Atendimento, Envios e Conexão, com a aba Envios no painel dela; o colaborador só Atendimento e recebe 403 na rota da aba')]
    public function testAbaNaCentral(): void
    {
        $tenant = $this->cenario();

        $pagina = $this->client->request('GET', '/whatsapp');
        self::assertResponseIsSuccessful();
        self::assertSame(['Atendimento', 'Envios', 'Conexão'], $pagina->filter('.waAbas > button.waAba')->each(static fn (Crawler $n): string => trim($n->text())));
        self::assertCount(1, $pagina->filter('.waAbas > button.waAba[data-aba="env"] > i.bi-megaphone'));
        self::assertCount(1, $pagina->filter('[data-whatsapp-central] > [data-aba-painel="env"][hidden] > section.wa-ev'));

        $this->entrarComoColaborador($tenant);
        $pagina = $this->client->request('GET', '/whatsapp');
        self::assertResponseIsSuccessful();
        self::assertSame(['Atendimento'], $pagina->filter('.waAbas > button.waAba')->each(static fn (Crawler $n): string => trim($n->text())));
        self::assertCount(0, $pagina->filter('[data-aba-painel="env"], .wa-ev'));

        $this->client->request('GET', '/whatsapp/envios/aba');
        self::assertResponseStatusCodeSame(403);
        self::assertStringNotContainsString('wa-ev', (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('o partial incluído pela central só pede a rota da aba')]
    public function testPartialDaCentral(): void
    {
        $twig = (string) file_get_contents(\dirname(__DIR__, 3) . '/templates/whatsapp/_aba_envios.html.twig');

        self::assertStringContainsString("{{ render(path('whatsapp_envios_aba')) }}", $twig);
    }

    /** Escritório liberado, conectado (com o limite da Meta, se vier) e o primário logado. */
    private function cenario(?int $limite = null): Tenant
    {
        $tenant = $this->escritorio();
        $conexao = $this->conexaoConectada($tenant);
        if (null !== $limite) {
            $conexao->registrarLimite($limite);
            $this->em->flush();
        }
        $this->entrarComoPrimario($tenant);

        return $tenant;
    }

    private function modelo(Tenant $tenant, string $nome, string $corpo = 'Olá, temos novidades.', CategoriaDoModelo $categoria = CategoriaDoModelo::Utilidade, SituacaoDoModelo $situacao = SituacaoDoModelo::Aprovado): ModeloDoWhatsapp
    {
        $modelo = ModeloDoWhatsapp::daMeta($tenant, '777' . random_int(100000, 999999), $nome, 'pt_BR', $categoria, $situacao, $corpo, [], new \DateTimeImmutable());
        $this->em->persist($modelo);
        $this->em->flush();

        return $modelo;
    }

    private function contato(Tenant $tenant, string $nome): ContatoDoWhatsapp
    {
        $contato = new ContatoDoWhatsapp($tenant, TelefoneE164::deDigitos('55619' . str_pad((string) (88880000 + ++$this->telefones), 8, '0', \STR_PAD_LEFT)), null, new \DateTimeImmutable());
        $contato->definirNome($nome);
        $this->em->persist($contato);
        $this->em->flush();

        return $contato;
    }

    private function arquivar(ContatoDoWhatsapp $contato): void
    {
        $conversa = new ConversaDoWhatsapp($contato->getTenant() ?? throw new \LogicException(), $contato);
        $this->em->persist($conversa);
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE whatsapp_conversa SET arquivada = true WHERE id = ?', [$conversa->getId()]);
    }

    /** @param list<ContatoDoWhatsapp> $contatos */
    private function campanha(Tenant $tenant, ModeloDoWhatsapp $modelo, array $contatos): CampanhaDoWhatsapp
    {
        $agora = new \DateTimeImmutable();
        $campanha = CampanhaDoWhatsapp::nova($tenant, $modelo, [], ['tipo' => CampanhaDoWhatsapp::PUBLICO_TODOS], null, $agora);
        $this->em->persist($campanha);
        foreach ($contatos as $i => $contato) {
            $this->em->persist(DestinoDaCampanha::naFila($campanha, $contato, $i, $agora));
        }
        $campanha->definirTotal(\count($contatos));
        $this->em->flush();

        return $campanha;
    }

    /** @param list<ContatoDoWhatsapp> $contatos */
    private function agendada(Tenant $tenant, ModeloDoWhatsapp $modelo, array $contatos, string $quando): CampanhaDoWhatsapp
    {
        $agora = new \DateTimeImmutable();
        $campanha = CampanhaDoWhatsapp::nova($tenant, $modelo, [], ['tipo' => CampanhaDoWhatsapp::PUBLICO_TODOS], null, $agora, new \DateTimeImmutable($quando));
        $this->em->persist($campanha);
        foreach ($contatos as $i => $contato) {
            $this->em->persist(DestinoDaCampanha::naFila($campanha, $contato, $i, $agora));
        }
        $campanha->definirTotal(\count($contatos));
        $this->em->flush();

        return $campanha;
    }

    private function aba(): Crawler
    {
        $crawler = $this->client->request('GET', '/whatsapp/envios/aba');
        self::assertResponseIsSuccessful();

        return $crawler;
    }
}
