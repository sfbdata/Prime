<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Permission\Permission;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Entity\Tenant\TenantRolePermission;
use App\Master\Entity\RecursoEstado;
use App\Shared\Telefone\TelefoneE164;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EtiquetaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Service\ApresentacaoDaCentral;
use App\Whatsapp\Service\DadosDaCentralParaATela;
use App\Whatsapp\Service\FiltrosDaCentral;
use App\Whatsapp\UseCase\ListarConversasDaCentralUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Zenstruck\Foundry\Test\Factories;

/**
 * A tela do atendimento na central do WhatsApp (PR 2.3, spec whatsapp-api-oficial-1812 §4.3 e B9; desenho 22, L309-312
 * engrenagem, L357-367 cabeçalho e três pontinhos, L615-618 menu da conversa, L686-697 janela `mdTem`): os menus e as
 * janelas existem no HTML com os textos literais do desenho, nos lugares do desenho (filho direto); os controles de
 * editar resposta rápida só para o primário; a lista traz etiquetas e arquivadas.
 */
#[CoversClass(DadosDaCentralParaATela::class)]
#[CoversClass(ListarConversasDaCentralUseCase::class)]
#[CoversClass(ApresentacaoDaCentral::class)]
#[CoversClass(FiltrosDaCentral::class)]
#[CoversClass(ConversaDoWhatsappRepository::class)]
final class CentralDoWhatsappAtendimentoTelaTest extends JusPrimeWebTestCase
{
    use CenarioDoWhatsapp;
    use Factories;

    private const ITENS_DA_ENGRENAGEM = [
        'Som de mensagem nova',
        'Marcar todas como lidas',
        'Não respondidas primeiro',
        'Mostrar finalizadas',
        'Etiquetas da conversa aberta',
        'Mostrar prévia da mensagem',
        'Mostrar arquivadas',
        'Contatos sem nome',
        'Respostas rápidas',
    ];

    /** Rótulo => [data-cfg, ícone, dica, data-url], na ordem do desenho (cfgItens L1295-1304). */
    private const PLANILHAS_DA_ENGRENAGEM = [
        'Importar contatos' => ['importar', 'bi-upload', 'Planilha CSV com nome, telefone, etiqueta e consentimento', null],
        'Exportar contatos da central' => ['exportar', 'bi-people', 'Planilha com todos os contatos, situação, consentimento e pasta', '/whatsapp/envios/exportar/contatos'],
        'Exportar elegíveis do envio' => ['exportar', 'bi-filetype-csv', 'Quem pode receber no público escolhido na aba Envios', '/whatsapp/envios/exportar/elegiveis'],
        'Exportar excluídos do envio' => ['exportar', 'bi-filetype-csv', 'Quem ficou de fora e o motivo', '/whatsapp/envios/exportar/excluidos'],
    ];

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->escritorio = $this->escritorioLiberado();
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp']);
        $estado?->reativar(null, new \DateTimeImmutable());
        $this->em->flush();
    }

    #[TestDox('Engrenagem do desenho: botão "Opções da central" filho direto da busca e o menu com os itens do 2.3 na ordem; o primário vê também os dele, com cadeado')]
    public function testEngrenagem(): void
    {
        $tela = $this->tela($this->usuario(primario: true));

        $botao = $tela->filter('.waLista > .waBusca > button.waIc[data-cfg-abrir]');
        self::assertCount(1, $botao);
        self::assertSame('Opções da central', $botao->attr('aria-label'));
        self::assertSame('menu', $botao->attr('aria-haspopup'));
        self::assertCount(1, $botao->filter('i.bi-gear'));
        $menu = $tela->filter('.waLista > .waBusca > .waMenu.waMenuCfg[data-cfg-menu]');
        self::assertCount(1, $menu);
        self::assertNotNull($menu->attr('hidden'), 'o menu começa fechado');
        self::assertSame(
            [...\array_slice(self::ITENS_DA_ENGRENAGEM, 0, 8), ...array_keys(self::PLANILHAS_DA_ENGRENAGEM), 'Respostas rápidas', 'Horário e mensagens automáticas', 'Conexão e conformidade', 'Ver como colaborador'],
            $menu->filter('.waMenu > .waMenuIt > .waMenuItT')->each(static fn (Crawler $n): string => $n->text()),
        );
        self::assertSame('Zera o contador de mensagens novas', $menu->filter('[data-cfg="lidas"]')->attr('data-tip'));
        self::assertSame('Ver os atalhos disponíveis', $menu->filter('[data-cfg="rap"]')->attr('data-tip'));
        $doPrimario = $menu->filter('.waMenu > .waMenuIt.waMenuMas');
        self::assertCount(6, $doPrimario);
        self::assertCount(6, $doPrimario->filter('i.bi-shield-lock.waMenuCad'));
        // F41 (desenho L1308): o último item da engrenagem, só do primário, liga o "Ver como colaborador".
        $verComo = $menu->filter('.waMenu > .waMenuIt.waMenuMas[data-cfg="vercolab"]');
        self::assertCount(1, $verComo);
        self::assertSame('Ver como colaborador', $verComo->attr('data-rotulo'));
        self::assertSame('Mostra a central como ela aparece para quem não é o usuário primário', $verComo->attr('data-tip'));
        self::assertCount(1, $verComo->filter('i.bi-eyeglasses'));
    }

    #[TestDox('Engrenagem do primário (F34 a F37): Importar contatos e as três planilhas, com ícone, dica e o endereço de cada uma')]
    public function testPlanilhasNaEngrenagem(): void
    {
        $menu = $this->tela($this->usuario(primario: true))->filter('.waBusca > .waMenuCfg[data-cfg-menu]');

        foreach (self::PLANILHAS_DA_ENGRENAGEM as $rotulo => [$cfg, $icone, $dica, $url]) {
            $item = $menu->filter('.waMenuCfg > .waMenuIt.waMenuMas')->reduce(static fn (Crawler $n): bool => $rotulo === $n->filter('.waMenuItT')->text());
            self::assertCount(1, $item, $rotulo);
            self::assertSame($cfg, $item->attr('data-cfg'), $rotulo);
            self::assertSame($rotulo, $item->attr('data-rotulo'), $rotulo);
            self::assertSame($dica, $item->attr('data-tip'), $rotulo);
            self::assertSame($dica, $item->attr('title'), $rotulo);
            self::assertCount(1, $item->filter('.waMenuIt > i.bi.' . $icone), $rotulo);
            self::assertSame($url, $item->attr('data-url'), $rotulo);
        }
        $js = (string) file_get_contents(\dirname(__DIR__, 3) . '/public/js/whatsapp/central.js');
        self::assertStringContainsString("'Importar lista de contatos.\\n\\nDeclaro que os contatos desta planilha autorizaram '", $js);
        self::assertStringNotContainsString('fica fora de qualquer envio', $js, 'consentimento não tira ninguém do envio (B14)');
        self::assertStringContainsString("dispatchEvent(new CustomEvent('wa-ev:importar'", $js);
        $envios = (string) file_get_contents(\dirname(__DIR__, 3) . '/public/js/whatsapp/envios.js');
        self::assertStringContainsString("raiz.addEventListener('wa-ev:importar'", $envios, 'a aba Envios recebe a planilha da engrenagem');
    }

    #[TestDox('Pré-carregamento (A10, C33): texto de cache no topo (F07) e o splash pronto para a variante rápida')]
    public function testTopoESplashDoPreCarregamento(): void
    {
        $tela = $this->tela($this->usuario(primario: false));

        $cache = $tela->filter('.wa-tela > .waTopo > span.waCache[data-wa-cache]');
        self::assertCount(1, $cache);
        self::assertSame('Caixa carregada na entrada do sistema', $cache->text());
        self::assertSame('Caixa carregada na entrada do sistema', $cache->attr('data-texto'));
        self::assertSame(' · atualizada às {hora}', $cache->attr('data-atualizada'));
        self::assertSame('A caixa é carregada no login e atualizada em segundo plano. Não existe a sincronização com o aparelho que o WhatsApp Web precisa fazer a cada abertura.', $cache->attr('data-tip'));

        $splash = $tela->filter('[data-whatsapp-central] > .waLoad.waLoadLento');
        self::assertCount(1, $splash, 'o lento é o padrão; o rápido é decidido no navegador');
        self::assertSame('Conversas já carregadas na entrada do sistema', $splash->attr('data-texto-rapido'));
        self::assertSame('Carregando as conversas do escritório', $splash->filter('.waLoadT > span[data-load-txt]')->text());
        self::assertCount(1, $tela->filter('#bjWhatsappPrecarga'), 'a central também define o window.BJWA');
    }

    #[TestDox('Colaborador: a engrenagem só com os itens de todos e sem os controles de editar resposta rápida')]
    public function testColaborador(): void
    {
        $tela = $this->tela($this->usuario(primario: false));

        self::assertSame(
            self::ITENS_DA_ENGRENAGEM,
            $tela->filter('.waBusca > .waMenuCfg > .waMenuIt > .waMenuItT')->each(static fn (Crawler $n): string => $n->text()),
        );
        self::assertCount(0, $tela->filter('.waMenuCfg > .waMenuIt.waMenuMas'));
        $rap = $tela->filter('[data-whatsapp-central] > .waMdFundo[data-md="rap"]');
        self::assertCount(1, $rap, 'a janela existe para todos: usar é de todos');
        self::assertCount(0, $rap->filter('[data-rap-nova], [data-rap-form], [data-rap-salvar]'), 'criar e editar só o primário');
        self::assertFalse(json_decode((string) $tela->filter('[data-whatsapp-central]')->attr('data-eu'), true)['primario']);
    }

    #[TestDox('Primário: a janela Respostas rápidas tem "+ Nova resposta rápida" e o formulário com os componentes do desenho')]
    public function testEdicaoDeRespostaSoDoPrimario(): void
    {
        $tela = $this->tela($this->usuario(primario: true));

        $corpo = $tela->filter('[data-md="rap"] > .waMdCaixa > .waMdCorpo');
        self::assertCount(1, $corpo->filter('.waMdCorpo > button.waB2.waMdOpc[data-rap-nova]'));
        self::assertStringContainsString('+ Nova resposta rápida', $corpo->filter('[data-rap-nova]')->text());
        $form = $corpo->filter('.waMdCorpo > form.waRapForm[data-rap-form]');
        self::assertCount(1, $form);
        self::assertNotNull($form->attr('hidden'));
        self::assertCount(2, $form->filter('form > input.waIn'));
        self::assertCount(1, $form->filter('form > textarea.waTa'));
        self::assertSame(['Atalho', 'Título', 'Texto'], $form->filter('form > label.waL')->each(static fn (Crawler $n): string => $n->text()));
        self::assertTrue(json_decode((string) $tela->filter('[data-whatsapp-central]')->attr('data-eu'), true)['primario']);
    }

    #[TestDox('Botão direito da conversa: menu fixo filho direto da central, com os itens do 2.3, Exportar conversa (2.6) e as dicas do desenho; pasta e bloquear ficam para os PRs deles')]
    public function testMenuDaConversa(): void
    {
        $tela = $this->tela($this->usuario(primario: true));

        $raiz = $tela->filter('[data-whatsapp-central] > [data-cv-menu]');
        self::assertCount(1, $raiz);
        self::assertNotNull($raiz->attr('hidden'));
        self::assertCount(1, $raiz->filter('[data-cv-menu] > .waCapt.waCaptCv'));
        $itens = $raiz->filter('[data-cv-menu] > .waMenu.waMenuCv[role="menu"] > button.waMenuIt[role="menuitem"]');
        self::assertSame(
            ['Fixar no topo', 'Marcar como lida', 'Assumir o atendimento', 'Transferir atendimento', 'Finalizar atendimento', 'Arquivar conversa', 'Etiquetas da conversa', 'Exportar conversa'],
            $itens->each(static fn (Crawler $n): string => $n->filter('.waMenuItT')->text()),
        );
        self::assertSame(
            ['Mantém a conversa no alto da lista', 'Controla o contador de mensagens novas', 'Define quem responde esta conversa', 'Passar para outra pessoa da equipe', 'Encerra ou retoma o atendimento', 'Some da lista sem apagar nada', 'A etiqueta vira filtro na lista', 'Documento com selo e código de validação, que fica registrado na auditoria'],
            $itens->each(static fn (Crawler $n): string => (string) $n->attr('data-tip')),
        );
        $texto = $raiz->text();
        self::assertCount(1, $raiz->filter('[data-cv="exportar"] > i.bi.bi-download'));
        foreach (['Vincular a uma pasta', 'Bloquear contato'] as $deOutroPr) {
            self::assertStringNotContainsString($deOutroPr, $texto);
        }
    }

    #[TestDox('Cabeçalho da conversa: transferir, finalizar e três pontinhos como filhos diretos; o menu dos três pontinhos com os itens do 2.3 e Exportar conversa (2.6)')]
    public function testCabecalhoDaConversa(): void
    {
        $tela = $this->tela($this->usuario(primario: false));

        $topo = $tela->filter('.waChat > .waChatH');
        self::assertSame('Transferir atendimento', $topo->filter('.waChatH > button.waIc[data-topo-transferir]')->attr('aria-label'));
        self::assertCount(1, $topo->filter('.waChatH > button.waIc[data-topo-transferir] > i.bi-arrow-left-right'));
        self::assertSame('Finalizar atendimento', $topo->filter('.waChatH > button.waIc[data-topo-finalizar]')->attr('aria-label'));
        self::assertCount(1, $topo->filter('.waChatH > button.waIc[data-topo-finalizar] > i.bi-check2-circle'));
        self::assertSame('Mais opções', $topo->filter('.waChatH > button.waIc[data-keb-abrir]')->attr('aria-label'));
        self::assertSame(
            ['Dados do contato', 'Marcar como não lida', 'Finalizar atendimento', 'Exportar conversa'],
            $tela->filter('.waChat > .waMenu[data-keb-menu] > .waMenuIt')->each(static fn (Crawler $n): string => $n->text()),
        );
        self::assertCount(1, $tela->filter('.waChat > .waMenu[data-keb-menu] > .waMenuIt[data-keb="exportar"] > i.bi.bi-download'));
        self::assertCount(1, $tela->filter('.waChat > .waCapt[data-keb-capt]'));
    }

    #[TestDox('Janelas do desenho (mdTem): Respostas rápidas, Etiquetas da conversa e Transferir atendimento, com título, ícone, subtítulo literal e Fechar; nada de modal do sistema')]
    public function testJanelas(): void
    {
        $tela = $this->tela($this->usuario(primario: true));

        $janelas = [
            'rap' => ['bi-lightning-charge', 'Respostas rápidas', 'Escolha para inserir o texto na conversa aberta. O atalho também aparece no sinal de mais, ao lado da caixa de mensagem.'],
            'etq' => ['bi-tags', 'Etiquetas da conversa', 'Cada etiqueta vira um filtro na lista de conversas, ao lado de Todas e Não lidas. Clique para marcar ou desmarcar.'],
            'trans' => ['bi-arrow-left-right', 'Transferir atendimento', 'A conversa inteira vai junto, com o histórico e as notas internas. A troca fica registrada.'],
        ];
        foreach ($janelas as $chave => [$icone, $titulo, $subtitulo]) {
            $fundo = $tela->filter('[data-whatsapp-central] > .waMdFundo[data-md="' . $chave . '"]');
            self::assertCount(1, $fundo, $chave);
            self::assertNotNull($fundo->attr('hidden'), $chave . ' começa fechada');
            $caixa = $fundo->filter('.waMdFundo > .waC.waMdCaixa');
            self::assertSame($titulo, $caixa->filter('.waMdCaixa > .waH')->text());
            self::assertCount(1, $caixa->filter('.waMdCaixa > .waH > i.bi.' . $icone));
            self::assertSame($subtitulo, $caixa->filter('.waMdCaixa > .waMdCorpo > .waMdSub')->text());
            self::assertCount(1, $caixa->filter('.waMdCorpo > [data-md-opc]'));
            self::assertSame('Fechar', $caixa->filter('.waMdCorpo > .waMdPe > button.waB2[data-md-fechar]')->text());
        }
        self::assertCount(0, $tela->filter('.wa-tela .modal, .wa-tela .btn, .wa-tela .card'), 'componentes do desenho, nunca os do sistema');
    }

    #[TestDox('Dados da tela: as rotas do atendimento com __ID__ e __ACAO__, o mesmo token e o nome do escritório para o {escritorio}')]
    public function testDadosDaTela(): void
    {
        $raiz = $this->tela($this->usuario(primario: false))->filter('[data-whatsapp-central]');

        self::assertSame('/whatsapp/conversas/__ID__/__ACAO__', $raiz->attr('data-url-acao'));
        self::assertSame('/whatsapp/conversas/__ID__/transferir', $raiz->attr('data-url-transferir'));
        self::assertSame('/whatsapp/conversas/__ID__/etiquetas', $raiz->attr('data-url-etiquetar-conversa'));
        self::assertSame('/whatsapp/conversas/lidas', $raiz->attr('data-url-todas-lidas'));
        self::assertSame('/whatsapp/etiquetas', $raiz->attr('data-url-etiquetas'));
        self::assertSame('/whatsapp/respostas-rapidas', $raiz->attr('data-url-respostas'));
        self::assertSame('/whatsapp/respostas-rapidas/__ID__', $raiz->attr('data-url-resposta'));
        self::assertSame('/whatsapp/respostas-rapidas/__ID__/excluir', $raiz->attr('data-url-resposta-excluir'));
        self::assertSame('/whatsapp/equipe', $raiz->attr('data-url-equipe'));
        self::assertSame((string) $this->escritorio->getName(), $raiz->attr('data-escritorio'));
    }

    #[TestDox('Lista: etiquetas e arquivada em cada item; as arquivadas só com ?arquivadas=1; contador por etiqueta; nada de outro escritório')]
    public function testListaComEtiquetasEArquivadas(): void
    {
        $primario = $this->usuario(primario: true);
        $aberta = $this->conversa($this->escritorio, '5561933330001', 'Maria Souza');
        $arquivada = $this->conversa($this->escritorio, '5561933330002', 'João Lima');
        $arquivada->arquivar();
        $prazo = new EtiquetaDoWhatsapp($this->escritorio, 'Prazo', $primario, new \DateTimeImmutable());
        $this->em->persist($prazo);
        $aberta->aplicarEtiqueta($prazo);
        $outroEscritorio = $this->escritorioLiberado();
        $deLa = $this->conversa($outroEscritorio, '5561933330003', 'Ana de Fora');
        $deLa->arquivar();
        $this->em->flush();
        $this->entrar($primario);

        $lista = $this->json('/whatsapp/central/conversas');
        self::assertSame([$aberta->getId()], array_column($lista['conversas'], 'id'));
        self::assertSame([['id' => $prazo->getId(), 'nome' => 'Prazo']], $lista['conversas'][0]['etiquetas']);
        self::assertFalse($lista['conversas'][0]['arquivada']);
        self::assertSame(1, $lista['contadores']['etq:' . $prazo->getId()]);

        $comArquivadas = $this->json('/whatsapp/central/conversas?arquivadas=1');
        self::assertEqualsCanonicalizing([$aberta->getId(), $arquivada->getId()], array_column($comArquivadas['conversas'], 'id'), 'a arquivada do outro escritório não entra');
        foreach ($comArquivadas['conversas'] as $item) {
            self::assertSame($item['id'] === $arquivada->getId(), $item['arquivada']);
        }
    }

    #[TestDox('Regra do chip de etiqueta (etq:<id>) igual no PHP e no JS da central')]
    public function testFiltroDeEtiqueta(): void
    {
        $item = ['finalizada' => false, 'responsavel' => null, 'naoLidas' => 0, 'ehMinha' => false, 'ultimaDe' => 'cli', 'semNome' => false, 'etiquetas' => [['id' => 7, 'nome' => 'Prazo']]];

        self::assertTrue(FiltrosDaCentral::passa('etq:7', $item));
        self::assertFalse(FiltrosDaCentral::passa('etq:8', $item));
        self::assertSame(['etq:7'], FiltrosDaCentral::chavesDeEtiqueta([$item]));
        $js = (string) file_get_contents(\dirname(__DIR__, 3) . '/public/js/whatsapp/central.js');
        self::assertStringContainsString("return (c.etiquetas || []).some(function (e) { return 'etq:' + e.id === f; });", $js);
    }

    #[TestDox('Textos do desenho que só existem no JS: variantes do menu da conversa, etiqueta nova, confirmação de excluir resposta e o atalho /')]
    public function testTextosDoJs(): void
    {
        $js = (string) file_get_contents(\dirname(__DIR__, 3) . '/public/js/whatsapp/central.js');

        foreach (["'Desafixar'", "'Marcar como não lida'", "'Deixar sem responsável'", "'Reabrir atendimento'", "'Desarquivar'", "'+ Criar etiqueta'", "'A nova etiqueta passa a valer como filtro para toda a equipe'", "' conversa(s) com esta etiqueta'", "'Nome da etiqueta:'", "'Transferir para '"] as $texto) {
            self::assertStringContainsString($texto, $js);
        }
        self::assertStringContainsString("'Excluir a resposta rápida ' + r.atalho + '? A equipe deixa de ver este atalho.'", $js);
        self::assertStringContainsString('const m = /^\/(\S*)$/.exec(antes);', $js, 'a lista abre com / no início da caixa');
        self::assertStringContainsString('escritorio: ESCRITORIO', $js, '{escritorio} trocado na hora de inserir');
    }

    private function escritorioLiberado(): Tenant
    {
        [$escritorio] = $this->escritorioConectado('PN-ATEND-' . uniqid(), 'WABA-ATEND-' . uniqid());
        $configuracao = new ConfiguracaoDoWhatsapp($escritorio);
        $configuracao->liberarPeloMaster();
        $this->em->persist($configuracao);
        $this->em->flush();

        return $escritorio;
    }

    private function tela(User $user): Crawler
    {
        $this->entrar($user);
        $tela = $this->client->request('GET', '/whatsapp');
        self::assertResponseIsSuccessful();

        return $tela;
    }

    private function conversa(Tenant $escritorio, string $telefone, string $nome): ConversaDoWhatsapp
    {
        $momento = new \DateTimeImmutable('-1 minute');
        $contato = new ContatoDoWhatsapp($escritorio, TelefoneE164::deDigitos($telefone), null, $momento);
        $contato->atualizarDoWhatsapp($nome, null, null);
        $conversa = new ConversaDoWhatsapp($escritorio, $contato);
        $atendimento = new AtendimentoDoWhatsapp($escritorio, $conversa, (int) $momento->format('Y'), random_int(1, 999999), $momento);
        $conversa->comecarAtendimento($atendimento);
        $conversa->receberDoCliente($momento, 'Bom dia');
        $mensagem = MensagemDoWhatsapp::recebida($conversa, $atendimento, 'wamid.' . uniqid(), TipoDeMensagem::Texto, 'Bom dia', $momento, $momento);
        foreach ([$contato, $conversa, $atendimento, $mensagem] as $entidade) {
            $this->em->persist($entidade);
        }
        $this->em->flush();

        return $conversa;
    }

    private function usuario(bool $primario): User
    {
        $this->escritorio = $this->em->getReference(Tenant::class, $this->escritorio->getId());
        $user = UserFactory::createOne(['fullName' => 'Pessoa ' . uniqid(), 'roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil ' . uniqid())->setIsSystem($primario);
        $this->em->persist($papel);
        $permissao = $this->em->getRepository(Permission::class)->findOneBy(['code' => 'modules.whatsapp.view']);
        if (null === $permissao) {
            $permissao = (new Permission())->setCode('modules.whatsapp.view')->setDescription('Acesso ao módulo WhatsApp')->setGroup('modules');
            $this->em->persist($permissao);
        }
        $concessao = (new TenantRolePermission())->setTenantRole($papel)->setPermission($permissao);
        $this->em->persist($concessao);
        $papel->getTenantRolePermissions()->add($concessao);
        $this->em->persist((new UserTenant($user, $this->escritorio))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }

    private function entrar(User $user): void
    {
        $this->logarComTenant($this->client, $user, $this->escritorio);
    }

    /** @return array<string, mixed> */
    private function json(string $url): array
    {
        $this->client->request('GET', $url, [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $resposta = json_decode((string) $this->client->getResponse()->getContent(), true);

        return \is_array($resposta) ? $resposta : [];
    }
}
