<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Termo\Entity\AceiteTermo;
use App\Termo\Enum\OrigemDoAceite;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Whatsapp\Controller\ConexaoDoWhatsappController;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Enum\OrigemDaConexao;
use App\Whatsapp\Service\CofreDoWhatsapp;
use App\Whatsapp\UseCase\ObterAbaDaConexaoUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Fragment\FragmentHandler;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

/**
 * Telas do PR 1.2 do WhatsApp (spec whatsapp-api-oficial-1812; desenho 22, linhas 541 a 569, C01 a C12): a aba
 * "Conexão e conformidade" pela rota whatsapp_conexao_aba, a janela do PIN do cadastro na Meta e o plano B do Master.
 * Arranjo por filho direto, textos literais do desenho, "Não informado" no lugar do travessão (A15), nada do token.
 */
#[CoversClass(ConexaoDoWhatsappController::class)]
#[CoversClass(ObterAbaDaConexaoUseCase::class)]
final class AbaDaConexaoTelaTest extends JusPrimeWebTestCase
{
    use MontagemFuncionalDoWhatsapp;

    /** Os 13 rótulos da tabela `conLin` do desenho, na ordem. */
    private const ROTULOS = [
        'Número conectado', 'Forma de integração', 'Aceite dos termos', 'Versão dos termos', 'Conta', 'Janela de atendimento',
        'Descadastramento', 'Conta verificada', 'Protocolo', 'Perfil em uso', 'Bloqueios', 'Horário de atendimento', 'Sigilo profissional',
    ];

    protected function setUp(): void
    {
        $this->montar();
    }

    #[TestDox('primário com a conexão Conectada: as seções e as linhas do desenho, como filhos diretos da caixa da aba')]
    public function testArranjo(): void
    {
        $tenant = $this->escritorio();
        $this->conexaoComAceite($tenant, $this->entrarComoPrimario($tenant));

        $c = $this->aba();

        self::assertSame(1, $c->filter('section.waC.wa-cx')->count());
        self::assertSame(
            ['Conexão, termos e conformidade', 'Horário de atendimento e mensagens automáticas'],
            $c->filter('section.wa-cx > .waH')->each(static fn (Crawler $n): string => trim($n->text())),
        );
        self::assertSame(1, $c->filter('section.wa-cx > .waH > i.bi-shield-check')->count());
        self::assertSame(1, $c->filter('section.wa-cx > .waH.wa-cx-h2 > i.bi-clock')->count());

        self::assertSame(self::ROTULOS, $c->filter('section.wa-cx > .waLin.wa-cx-linha > .wa-cx-rot')->each(static fn (Crawler $n): string => $n->text()));
        self::assertSame(13, $c->filter('section.wa-cx > .waLin.wa-cx-linha > .wa-cx-val')->count());
        self::assertSame(1, $c->filter('section.wa-cx > .waLin.wa-cx-nota > .wa-cx-nota-txt')->count());

        // Horário (C07 a C09)
        self::assertSame(['Segunda a sexta', 'Segunda a sábado', 'Todos os dias'], $c->filter('section.wa-cx > .waLin.wa-cx-horario > label.wa-cx-dias > select.waSel > option')->each(static fn (Crawler $n): string => trim($n->text())));
        self::assertSame(['Dias de atendimento', 'Início', 'Fim'], $c->filter('section.wa-cx > .wa-cx-horario > label > span.waL')->each(static fn (Crawler $n): string => $n->text()));
        self::assertSame(['09:00', '18:00'], $c->filter('section.wa-cx > .wa-cx-horario > label.wa-cx-hora > input.waIn[type="time"]')->each(static fn (Crawler $n): string => (string) $n->attr('value')));
        self::assertSame(1, $c->filter('section.wa-cx > .wa-cx-horario > .wa-cx-exp')->count());

        // Mensagens automáticas (C10 a C12)
        self::assertSame(2, $c->filter('section.wa-cx > .waLin.wa-cx-auto > label.waCheck > input[type="checkbox"][checked]')->count());
        self::assertSame(2, $c->filter('section.wa-cx > .waLin.wa-cx-auto > textarea.waTa')->count());
        self::assertSame(1, $c->filter('section.wa-cx > .wa-cx-auto[data-cx-auto="ausencia"] > .wa-cx-chaves > .wa-cx-chaves-l')->count());
        self::assertSame(1, $c->filter('section.wa-cx > .wa-cx-auto[data-cx-auto="ausencia"] > .wa-cx-chaves > .wa-cx-previa')->count());

        // Foto (C05), nome (C06) e rodapé (C03)
        self::assertSame(1, $c->filter('section.wa-cx > .waLin.wa-cx-foto > span.waAv.wa-cx-ini')->count());
        self::assertSame(1, $c->filter('section.wa-cx > .waLin.wa-cx-foto > img.waAv[hidden]')->count());
        self::assertSame(1, $c->filter('section.wa-cx > .wa-cx-foto > label.waB2 > input[type="file"]')->count());
        self::assertSame(1, $c->filter('section.wa-cx > .wa-cx-foto > label.waB2 > i.bi-camera')->count());
        self::assertSame(1, $c->filter('section.wa-cx > .waLin.wa-cx-nome > button.waB2.waMas > i.bi-pencil')->count());
        self::assertSame(1, $c->filter('section.wa-cx > .waLin.wa-cx-rodape > button.waB2 > i.bi-x-circle')->count());
        self::assertSame('waLin wa-cx-rodape', $c->filter('section.wa-cx > .waLin')->last()->attr('class'), 'o desconectar é a última linha, como no desenho');

        // Confirmação do desconectar (A15), fechada
        self::assertSame(1, $c->filter('section.wa-cx > .wa-cx-fundo[hidden] > .waC[role="dialog"] > .waH')->count());

        // CSS e JS da aba
        self::assertSame(1, $c->filter('link[rel="stylesheet"][href$="css/whatsapp-conexao.css"]')->count());
        self::assertSame(1, $c->filter('script[src$="js/whatsapp/conexao.js"][defer]')->count());
        self::assertSame(1, $c->filter('script[type="application/json"][data-bj-t]')->count());
    }

    #[TestDox('os textos literais do desenho e os valores da conexão, do aceite e da versão dos termos')]
    public function testTextos(): void
    {
        $tenant = $this->escritorio();
        $this->conexaoComAceite($tenant, $this->entrarComoPrimario($tenant));

        $c = $this->aba();
        $valor = fn (string $rotulo): string => $this->valor($c, $rotulo);

        self::assertSame('+55 61 90000-0000', $valor('Número conectado'));
        self::assertSame('WhatsApp Business Platform (API oficial da Meta) ou provedor autorizado', $valor('Forma de integração'));
        self::assertMatchesRegularExpression('#^Pessoa do WhatsApp · \d{2}/\d{2}/\d{4} \d{2}:\d{2}$#u', $valor('Aceite dos termos'));
        self::assertSame('Termos BlueJus WhatsApp v1.0 · 17/12/2026', $valor('Versão dos termos'));
        self::assertSame((string) $tenant->getName(), $valor('Conta'));
        self::assertSame('Respostas livres por 24 horas após a última mensagem do contato. Fora dela, apenas modelos aprovados.', $valor('Janela de atendimento'));
        self::assertSame('Não informado', $valor('Descadastramento'), 'a contagem vem de um PR seguinte');
        self::assertStringStartsWith('Pendente. A Conta Comercial Oficial', $valor('Conta verificada'), 'A3');
        self::assertSame('Cada atendimento recebe um número, citado na pasta e nos relatórios.', $valor('Protocolo'));
        self::assertSame('Gestor master: vê todas as conversas, responde mesmo quando outra pessoa é a responsável, exporta, bloqueia e configura. Cada passo fica no registro.', $valor('Perfil em uso'));
        self::assertSame('Não informado. A Meta só permite bloquear quem escreveu nas últimas 24 horas, e o limite da lista é de 64 mil números.', $valor('Bloqueios'));
        self::assertSame('Segunda a sexta, das 09:00 às 18:00. Fora dele, aviso de ausência automático.', $valor('Horário de atendimento'));
        self::assertSame('A conversa é registro de escritório: acesso por perfil, tudo auditado e nada apagado sem rastro.', $valor('Sigilo profissional'));
        self::assertSame('O aceite não substitui a autorização de cada contato para receber mensagens. Disparo em massa indiscriminado não é oferecido: o módulo foi desenhado para atendimento, e o envio proativo depende de modelo aprovado e de registro da origem do consentimento.', $c->filter('.wa-cx-nota-txt')->text());

        self::assertSame('Boas-vindas no primeiro contato, identificando o escritório', $c->filter('[data-cx-auto="boas_vindas"] > label.waCheck > span')->text());
        self::assertSame('Aviso de ausência para mensagens recebidas fora do horário', $c->filter('[data-cx-auto="ausencia"] > label.waCheck > span')->text());
        self::assertStringStartsWith('Olá, {primeiro_nome}! Aqui é o escritório {escritorio}.', $c->filter('[data-cx-auto="boas_vindas"] > textarea')->text());
        self::assertSame('Chaves que o sistema troca pelo dado real: {nome}, {primeiro_nome}, {telefone}, {escritorio}, {advogado}, {responsavel}, {pasta}, {data}, {hora}, {horario}', $c->filter('.wa-cx-chaves-l')->text());
        self::assertSame('Prévia:', $c->filter('.wa-cx-previa > b')->text());
        self::assertSame('As duas respondem dentro da janela de 24 horas, então não dependem de modelo aprovado. Elas não substituem o atendimento: a conversa continua na fila até alguém assumir.', $c->filter('[data-cx-auto="ausencia"] > .waNota')->first()->text());

        self::assertSame('Foto do perfil comercial', $c->filter('.wa-cx-foto > .wa-cx-txt > b')->text());
        self::assertSame('É a imagem que o contato vê ao lado do nome do escritório. A mesma foto sobe para o perfil do WhatsApp Business pela API.', $c->filter('.wa-cx-foto > .wa-cx-txt > .waNota')->text());
        self::assertSame('Enviar foto', $c->filter('[data-cx-foto-txt]')->text());
        self::assertSame('Nome exibido no WhatsApp', $c->filter('.wa-cx-nome > .wa-cx-txt > b')->text());
        self::assertSame('Escritório de Teste', $c->filter('.wa-cx-nome > .wa-cx-nome-v')->text());
        self::assertSame('Só o usuário primário altera o nome público do escritório', $c->filter('.wa-cx-nome > button.waMas')->attr('title'));
        self::assertSame('Alterar', trim($c->filter('.wa-cx-nome > button.waMas')->text()));
        self::assertSame('Desconectar número', trim($c->filter('.wa-cx-rodape > button')->text()));
        self::assertSame('As conversas e os registros ficam preservados. Só deixa de enviar e receber.', $c->filter('.wa-cx-rodape > .waNota')->first()->text());
        self::assertStringContainsString('+55 61 90000-0000', $c->filter('.wa-cx-caixa-sub')->text());
    }

    #[TestDox('sem aceite, sem nome e com nome em análise: "Não informado" no lugar do vazio e o aviso de análise (A5, A15)')]
    public function testVazios(): void
    {
        $tenant = $this->escritorio();
        $this->entrarComoPrimario($tenant);
        $conexao = new ConexaoWhatsapp($tenant, OrigemDaConexao::Manual, null, null);
        $conexao->concluir('+5561900000000', '1001', '2002', $this->cofre->cifrar(self::TOKEN_DA_META, (int) $tenant->getId(), '1001'), CofreDoWhatsapp::VERSAO, null);
        $conexao->pedirNome('Advocacia Nova');
        $this->em->persist($conexao);
        $this->em->flush();

        $c = $this->aba();

        self::assertSame('Não informado', $this->valor($c, 'Aceite dos termos'));
        self::assertSame('Não informado', $this->valor($c, 'Versão dos termos'));
        self::assertSame('Não informado', $c->filter('.wa-cx-nome > .wa-cx-nome-v')->text());
        self::assertSame('Em análise na Meta: Advocacia Nova', $c->filter('.wa-cx-nome > .wa-cx-analise')->text());
        self::assertNull($c->filter('.wa-cx-nome > .wa-cx-analise')->attr('hidden'));
    }

    #[TestDox('nenhum travessão e nenhum vestígio do token da Meta no HTML da aba')]
    public function testSemTravessaoNemToken(): void
    {
        $tenant = $this->escritorio();
        $this->conexaoComAceite($tenant, $this->entrarComoPrimario($tenant));

        $c = $this->aba();
        $html = (string) $this->client->getResponse()->getContent();

        self::assertDoesNotMatchRegularExpression('/[—–]|&mdash;|&ndash;/u', $html);
        self::assertStringNotContainsString(self::TOKEN_DA_META, $html);
        $this->assertTokenDe('whatsapp_conexao', (string) $c->filter('[data-wa-conexao]')->attr('data-token'));
    }

    #[TestDox('colaborador com o módulo: 403, sem o HTML da aba')]
    public function testColaborador(): void
    {
        $tenant = $this->escritorio();
        $this->conexaoConectada($tenant);
        $this->entrarComoColaborador($tenant);

        $this->client->request('GET', '/whatsapp/conexao/aba');

        self::assertResponseStatusCodeSame(403);
        self::assertStringNotContainsString('wa-cx', (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('recusada dentro do render() da página: a aba sai vazia com 200, sem derrubar a página (o FragmentHandler lança em status fora de 2xx)')]
    public function testRecusaDentroDaPagina(): void
    {
        $tenant = $this->escritorio();
        $this->conexaoConectada($tenant);
        $this->entrarComoColaborador($tenant);
        $this->client->request('GET', '/whatsapp/conexao/aba');
        self::assertResponseStatusCodeSame(403);

        $pilha = static::getContainer()->get('request_stack');
        self::assertInstanceOf(RequestStack::class, $pilha);
        $fragmentos = static::getContainer()->get('fragment.handler');
        self::assertInstanceOf(FragmentHandler::class, $fragmentos);
        $pagina = Request::create('/whatsapp');
        $pagina->setSession(new Session(new MockArraySessionStorage()));
        $pilha->push($pagina);
        try {
            $html = $fragmentos->render('/whatsapp/conexao/aba');
        } finally {
            $pilha->pop();
        }

        self::assertSame('', $html);
    }

    #[TestDox('o partial incluído pela página do PR 1.1 só pede a rota da aba')]
    public function testPartialDaPagina(): void
    {
        $twig = (string) file_get_contents(\dirname(__DIR__, 3) . '/templates/whatsapp/_aba_conexao.html.twig');

        self::assertStringContainsString("{{ render(path('whatsapp_conexao_aba')) }}", $twig);
    }

    #[TestDox('cadastro na Meta: a janela do PIN (6 dígitos, sem name, fora do POST do aceite) e o script com defer')]
    public function testCadastroMeta(): void
    {
        $html = $this->twig()->render('whatsapp/_cadastro_meta.html.twig');
        $c = new Crawler('<div id="r">' . $html . '</div>');

        self::assertSame(1, $c->filter('#r > .wa-cm > .wa-cm-fundo[hidden] > .waC.wa-cm-caixa[role="dialog"] > .waH')->count());
        self::assertSame('PIN do número', $c->filter('.wa-cm-caixa > .waH')->text());
        $pin = $c->filter('.wa-cm-caixa-corpo > input[data-cm-pin]');
        self::assertSame(1, $pin->count());
        self::assertSame('6', $pin->attr('maxlength'));
        self::assertNull($pin->attr('name'), 'o PIN não pode entrar no formulário do aceite');
        self::assertSame('off', $pin->attr('autocomplete'));
        self::assertSame(['button', 'button'], $c->filter('.wa-cm-caixa-acoes > button')->each(static fn (Crawler $n): string => (string) $n->attr('type')));
        self::assertSame(1, $c->filter('#r > script[src$="js/whatsapp/cadastro-meta.js"][defer]')->count());
        self::assertSame(1, $c->filter('.wa-cm[data-url-cadastro="/whatsapp/conexao/cadastro"][data-url-concluir="/whatsapp/conexao/concluir"]')->count());
        self::assertSame(0, $c->filter('form')->count(), 'fica dentro do formulário do aceite: sem formulário aninhado');
        self::assertDoesNotMatchRegularExpression('/[—–]/u', $html);
    }

    #[TestDox('plano B do Master: sem campo nem texto de mensagem (B5) e sem script inline sem nonce (CSP do painel)')]
    public function testPlanoBDoMaster(): void
    {
        $html = $this->twig()->render('master/_whatsapp_plano_b.html.twig');
        $c = new Crawler('<div id="r">' . $html . '</div>');

        self::assertSame(1, $c->filter('#r > section.mp-card.mp-whatsapp-pb > .mp-cab-roxo')->count());
        self::assertSame(0, $c->filter('textarea')->count(), 'nenhum campo de texto livre');
        self::assertDoesNotMatchRegularExpression('/mensag|anexo/iu', $c->filter('section')->text(), 'B5: nada de mensagem nem anexo');
        self::assertSame('password', $c->filter('input[data-pb-token]')->attr('type'));
        self::assertSame('off', $c->filter('input[data-pb-token]')->attr('autocomplete'));
        self::assertSame(1, $c->filter('#r > section > .mp-whatsapp-pb-acoes > button[data-pb-ver]')->count());
        self::assertSame(1, $c->filter('#r > section > .mp-whatsapp-pb-acoes > button.mp-btn-roxo[data-pb-conectar]')->count());
        self::assertSame(1, $c->filter('#r > section > .mp-whatsapp-pb-acoes > button[data-pb-desconectar]')->count());
        $this->assertTokenDe('master_whatsapp', (string) $c->filter('[data-mp-whatsapp-pb]')->attr('data-token'));
        self::assertSame(2, $c->filter('script')->count());
        foreach ($c->filter('script') as $script) {
            self::assertInstanceOf(\DOMElement::class, $script);
            $externo = '' !== $script->getAttribute('src');
            $dados = 'application/json' === $script->getAttribute('type');
            self::assertTrue($externo || $dados || '' !== $script->getAttribute('nonce'), 'script inline sem nonce no painel do Master');
        }
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $html, 'evento inline é barrado pela CSP do painel');
        self::assertDoesNotMatchRegularExpression('/[—–]/u', $html);
    }

    private function assertTokenDe(string $id, string $token): void
    {
        $gerente = static::getContainer()->get('security.csrf.token_manager');
        self::assertInstanceOf(CsrfTokenManagerInterface::class, $gerente);
        self::assertTrue($gerente->isTokenValid(new CsrfToken($id, $token)), 'o CSRF é o ' . $id);
    }

    private function twig(): Environment
    {
        $twig = static::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        return $twig;
    }

    private function aba(): Crawler
    {
        $crawler = $this->client->request('GET', '/whatsapp/conexao/aba');
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function valor(Crawler $c, string $rotulo): string
    {
        $linha = $c->filter('section.wa-cx > .wa-cx-linha')->reduce(static fn (Crawler $n): bool => $n->filter('.wa-cx-rot')->text() === $rotulo);
        self::assertSame(1, $linha->count(), $rotulo);

        return $linha->filter('.wa-cx-val')->text();
    }

    private function conexaoComAceite(Tenant $tenant, User $quem): ConexaoWhatsapp
    {
        $aceite = new AceiteTermo($quem, 'whatsapp-v1.0-17-12-2026-e' . $tenant->getId(), '127.0.0.1', null, $tenant, OrigemDoAceite::Whatsapp);
        $this->em->persist($aceite);
        $conexao = new ConexaoWhatsapp($tenant, OrigemDaConexao::CadastroMeta, $aceite, $quem);
        $conexao->concluir('+5561900000000', '1001', '2002', $this->cofre->cifrar(self::TOKEN_DA_META, (int) $tenant->getId(), '1001'), CofreDoWhatsapp::VERSAO, 'Escritório de Teste');
        $this->em->persist($conexao);
        $this->em->flush();

        return $conexao;
    }
}
