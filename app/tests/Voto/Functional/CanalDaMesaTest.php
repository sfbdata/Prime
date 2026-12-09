<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Auth\User;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Factory\Voto\PautaDaAssembleiaFactory;
use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Voto\Controller\CanalDaMesaController;
use App\Voto\Controller\CanalDoEleitorController;
use App\Voto\DTO\MensagemNoCanal;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\MensagemDaMesa;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\PapelNaEquipe;
use App\Voto\Service\AssembleiasDoCanalDaMesa;
use App\Voto\UseCase\EncaminharMensagemDaMesaUseCase;
use App\Voto\UseCase\EnviarMensagemAMesaDaEquipeUseCase;
use App\Voto\UseCase\EnviarMensagemAMesaPeloLinkUseCase;
use App\Voto\UseCase\MontarCanalDaMesaUseCase;
use App\Voto\UseCase\MontarCanalDoEleitorUseCase;
use App\Voto\UseCase\ResponderMensagemDaMesaUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Zenstruck\Foundry\Test\Factories;

/**
 * Canal com a mesa (desenho 18 de 09/12/26): o morador escreve pelo link da unidade, sem conta, e vê só as próprias
 * mensagens com a resposta; na aba Acompanhar, o cartão do desenho, com o selo, Responder e Encaminhar para quem conduz
 * a assembleia e Responder para quem recebeu a mensagem encaminhada; os demais veem só o que escreveram.
 */
#[CoversClass(CanalDoEleitorController::class)]
#[CoversClass(CanalDaMesaController::class)]
#[CoversClass(MontarCanalDoEleitorUseCase::class)]
#[CoversClass(EnviarMensagemAMesaPeloLinkUseCase::class)]
#[CoversClass(MontarCanalDaMesaUseCase::class)]
#[CoversClass(EnviarMensagemAMesaDaEquipeUseCase::class)]
#[CoversClass(ResponderMensagemDaMesaUseCase::class)]
#[CoversClass(EncaminharMensagemDaMesaUseCase::class)]
#[CoversClass(AssembleiasDoCanalDaMesa::class)]
#[CoversClass(MensagemDaMesa::class)]
#[CoversClass(MensagemNoCanal::class)]
#[Group('voto')]
final class CanalDaMesaTest extends JusPrimeWebTestCase
{
    use ComPessoasDoEscritorioDoVoto;
    use Factories;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->prepararEscritorioDoVoto();
    }

    #[TestDox('A cédula leva ao canal; o morador escreve pelo link, a mensagem grava nome e unidade congelados e aparece "Aguardando a mesa"')]
    public function testMoradorEscrevePeloLink(): void
    {
        $a = $this->assembleiaComUnidades('aberta');
        $link = $this->link($a, '101');

        $cedula = $this->client->request('GET', $link);
        self::assertSame('Falar com a mesa', trim($cedula->filter('[data-vc-canal] a[data-vc-canal-abrir]')->text()));
        self::assertSame($link . '/mesa', $cedula->filter('[data-vc-canal] a[data-vc-canal-abrir]')->attr('href'));

        $pagina = $this->client->request('GET', $link . '/mesa');
        self::assertResponseIsSuccessful();
        self::assertSame('noindex, nofollow', $this->client->getResponse()->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('Ana Apta', $pagina->filter('[data-vc-canal-qualificacao]')->text());
        self::assertSame('Nenhuma mensagem até agora.', trim($pagina->filter('[data-voto-canal-vazio]')->text()));
        self::assertSame('Escreva aqui para a mesa', $pagina->filter('input[name=texto]')->attr('placeholder'));

        $this->enviarPeloLink($link, 'Posso votar pelo celular?', (string) $this->pautaDe($a));

        self::assertResponseRedirects($link . '/mesa', 303);
        $mensagens = $this->mensagens($a);
        self::assertCount(1, $mensagens);
        self::assertSame('Ana Apta', $mensagens[0]->getNomeDoAutor());
        self::assertSame('A · 101', $mensagens[0]->getRotuloDaUnidade());
        self::assertNull($mensagens[0]->getAutor());
        $pagina = $this->client->followRedirect();
        self::assertStringContainsString('Mensagem enviada à mesa.', $pagina->filter('[data-vc-toast]')->text());
        self::assertSame('Posso votar pelo celular?', trim($pagina->filter('[data-voto-canal-mensagem] .voto-canal-texto')->text()));
        self::assertSame('Aguardando a mesa', trim($pagina->filter('[data-voto-canal-estado]')->text()));
    }

    #[TestDox('O morador não vê a mensagem de outra unidade; token inexistente dá 404; votação de outra assembleia, texto vazio e CSRF inválido não gravam')]
    public function testPosseERecusas(): void
    {
        $a = $this->assembleiaComUnidades('aberta');
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $a, 'identificacao' => '103', 'responsavel' => 'Caio']);
        $this->em->refresh($a);
        $outra = $this->assembleiaComUnidades('aberta');
        $this->enviarPeloLink($this->link($a, '103'), 'Dúvida do Caio', (string) $this->pautaDe($a));

        $pagina = $this->client->request('GET', $this->link($a, '101') . '/mesa');
        self::assertCount(0, $pagina->filter('[data-voto-canal-mensagem]'), 'só as mensagens da própria unidade');
        self::assertStringNotContainsString('Dúvida do Caio', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/votar/' . str_repeat('0', 40) . '/mesa');
        self::assertResponseStatusCodeSame(404);

        $link = $this->link($a, '101');
        $this->enviarPeloLink($link, 'Outra assembleia', (string) $this->pautaDe($outra));
        self::assertStringContainsString('Escolha a votação.', (string) $this->client->followRedirect()->filter('[data-vc-toast]')->text());
        $this->enviarPeloLink($link, '   ', (string) $this->pautaDe($a));
        self::assertStringContainsString('Escreva a mensagem.', (string) $this->client->followRedirect()->filter('[data-vc-toast]')->text());
        $this->client->request('POST', $link . '/mesa', ['_token' => 'invalido', 'texto' => 'Algo', 'pauta' => (string) $this->pautaDe($a)]);
        self::assertCount(1, $this->mensagens($a), 'só a do Caio');
    }

    #[TestDox('Votação de outro bloco e votação retirada não entram na lista do morador e são recusadas no envio')]
    public function testPautaDeOutroBlocoERetirada(): void
    {
        $a = $this->assembleiaComUnidades('aberta');
        $doBlocoB = PautaDaAssembleiaFactory::new(['assembleia' => $a, 'titulo' => 'Só do bloco B', 'grupos' => ['B']])->comOpcoesPadrao()->create()->_real();
        $retirada = PautaDaAssembleiaFactory::new(['assembleia' => $a, 'titulo' => 'Retirada'])->comOpcoesPadrao()->create()->_real();
        $retirada->retirarDePauta('Sem quórum', 'Mesa');
        $this->em->flush();
        $this->em->refresh($a);
        $link = $this->link($a, '101');

        $pagina = $this->client->request('GET', $link . '/mesa');
        $opcoes = $pagina->filter('select[name=pauta] option')->each(static fn (Crawler $c): string => (string) $c->attr('value'));
        self::assertNotContains((string) $doBlocoB->getId(), $opcoes);
        self::assertNotContains((string) $retirada->getId(), $opcoes);
        foreach ([$doBlocoB, $retirada] as $pauta) {
            $this->enviarPeloLink($link, 'Dúvida', (string) $pauta->getId());
            self::assertStringContainsString('Escolha a votação.', (string) $this->client->followRedirect()->filter('[data-vc-toast]')->text());
        }
        self::assertCount(0, $this->mensagens($a));
    }

    #[TestDox('Limite de 20 mensagens por unidade; assembleia arquivada não recebe mais')]
    public function testLimiteEArquivada(): void
    {
        $a = $this->assembleiaComUnidades('aberta');
        $unidade = $this->em->find(UnidadeDaAssembleia::class, $this->unidadeDe($a, '101')->getId());
        $pauta = $a->getPautas()->first();
        self::assertNotFalse($pauta);
        for ($i = 0; $i < MensagemDaMesa::MAXIMO_POR_UNIDADE; ++$i) {
            $this->em->persist(new MensagemDaMesa($a, $pauta, $unidade, null, 'Ana', '101', 'Mensagem ' . $i, new \DateTimeImmutable()));
        }
        $this->em->flush();
        $link = $this->link($a, '101');

        $pagina = $this->client->request('GET', $link . '/mesa');
        self::assertCount(1, $pagina->filter('[data-vc-canal-limite]'));
        self::assertCount(0, $pagina->filter('form[data-vc-canal-form]'));
        $csrf = (string) $this->client->request('GET', $link)->filter('input[name=_token]')->attr('value');
        $this->client->request('POST', $link . '/mesa', ['_token' => $csrf, 'texto' => 'Mais uma', 'pauta' => (string) $pauta->getId()]);
        self::assertCount(MensagemDaMesa::MAXIMO_POR_UNIDADE, $this->mensagens($a));

        $b = $this->assembleiaComUnidades('encerrada');
        $linkB = $this->link($b, '101');
        $csrf = (string) $this->client->request('GET', $linkB . '/mesa')->filter('input[name=_token]')->attr('value');
        $b = $this->em->find(Assembleia::class, $b->getId());
        $b->arquivar('Encerrada', 'Gestor');
        $this->em->flush();
        $this->client->request('POST', $linkB . '/mesa', ['_token' => $csrf, 'texto' => 'Tarde demais', 'pauta' => (string) $this->pautaDe($b)]);
        self::assertCount(0, $this->mensagens($b));
        $pagina = $this->client->followRedirect();
        self::assertStringContainsString('Esta assembleia não recebe mais mensagens.', (string) $pagina->filter('[data-vc-toast]')->text());
        self::assertCount(1, $pagina->filter('[data-vc-canal-fechado]'), 'arquivada: aviso no lugar do formulário');
        self::assertCount(0, $pagina->filter('form[data-vc-canal-form]'));
    }

    #[TestDox('Acompanhar: "Falar com a mesa" na linha e no menu, o cartão com o selo e a mensagem; a mesa responde e o morador vê a resposta')]
    public function testMesaRespondeEMoradorVe(): void
    {
        $a = $this->assembleiaComUnidades('aberta');
        $link = $this->link($a, '101');
        $pautaId = $this->pautaDe($a);
        $this->enviarPeloLink($link, 'Qual o quórum?', (string) $pautaId);
        $this->entrar($this->primario());

        $aba = $this->client->request('GET', '/voto?aba=aco');
        $linha = $aba->filter('.voto-aco-linha[data-pauta="' . $pautaId . '"]');
        self::assertSame('Falar com a mesa', trim($linha->filter(':scope > button.vB[data-voto-falar-mesa="' . $pautaId . '"]')->text()));
        self::assertSame(['Assistir ao vivo', 'Falar com a mesa'], \array_slice($linha->filter('.vKm [role="menuitem"]')->each(static fn (Crawler $c): string => trim($c->text())), 0, 2), 'ordem do menu do desenho');
        $cartao = $aba->filter('.voto-painel[data-aba="aco"] > #canal-da-mesa.vC');
        self::assertCount(1, $cartao);
        self::assertStringStartsWith('Canal com a mesa', trim($cartao->filter('.vH')->text()));
        self::assertSame('1 aguardando resposta', trim($cartao->filter('[data-voto-canal-selo]')->text()));
        $mensagem = $cartao->filter('[data-voto-canal-mensagem]');
        self::assertSame('Ana Apta', trim($mensagem->filter('.voto-canal-autor')->text()));
        self::assertStringContainsString('101', $mensagem->filter('.voto-canal-meta')->text());
        self::assertSame('Aguardando a mesa', trim($mensagem->filter('[data-voto-canal-estado]')->text()));
        self::assertCount(1, $mensagem->filter('input[name=resposta]'));
        self::assertCount(1, $mensagem->filter('select[name=para]'));

        $id = (int) $mensagem->attr('data-voto-canal-mensagem');
        $csrf = (string) $cartao->filter('input[name=_token]')->attr('value');
        $this->client->request('POST', '/voto/canal/' . $id . '/responder', ['_token' => $csrf, 'resposta' => 'Metade mais uma das unidades.']);
        self::assertResponseRedirects('/voto?aba=aco#canal-da-mesa', 303);
        $aba = $this->client->followRedirect();
        self::assertStringContainsString('Resposta registrada.', $aba->filter('[data-voto-toasts]')->text());
        self::assertSame('Tudo respondido', trim($aba->filter('[data-voto-canal-selo]')->text()));
        self::assertSame('Respondida', trim($aba->filter('[data-voto-canal-mensagem] [data-voto-canal-estado]')->text()));
        self::assertCount(0, $aba->filter('[data-voto-canal-mensagem] input[name=resposta]'), 'respondida não responde de novo');

        $this->client->request('POST', '/voto/canal/' . $id . '/responder', ['_token' => $csrf, 'resposta' => 'Outra']);
        self::assertStringContainsString('Esta mensagem já foi respondida.', $this->client->followRedirect()->filter('[data-voto-toasts]')->text());

        $pagina = $this->client->request('GET', $link . '/mesa');
        self::assertStringContainsString('Metade mais uma das unidades.', $pagina->filter('[data-voto-canal-resposta]')->text());
        self::assertSame('Respondida', trim($pagina->filter('[data-voto-canal-estado]')->text()));
    }

    #[TestDox('Encaminhar: só para alguém da equipe com conta; a mensagem fica "Com {nome}" e quem a recebeu responde; o conselho sem encaminhamento não vê e recebe 403')]
    public function testEncaminharParaAEquipe(): void
    {
        $a = $this->assembleiaComUnidades('aberta');
        $comissao = $this->colega();
        $fiscal = $this->colega();
        $conselho = $this->colega();
        $this->membro($a, PapelNaEquipe::Comissao, $comissao, 'Clara Comissão');
        $this->membro($a, PapelNaEquipe::Fiscal, $fiscal, 'Fabio Fiscal');
        $this->membro($a, PapelNaEquipe::Conselho, $conselho, 'Cora Conselho');
        $this->enviarPeloLink($this->link($a, '101'), 'Quem confere a contagem?', (string) $this->pautaDe($a));
        $id = (int) $this->mensagens($a)[0]->getId();

        $this->entrar($conselho);
        $aba = $this->client->request('GET', '/voto?aba=aco');
        self::assertCount(0, $aba->filter('[data-voto-canal-mensagem]'), 'o conselho não conduz: não vê a mensagem dos outros');
        $csrf = (string) $aba->filter('#canal-da-mesa input[name=_token]')->attr('value');
        $this->client->request('POST', '/voto/canal/' . $id . '/responder', ['_token' => $csrf, 'resposta' => 'Eu']);
        self::assertResponseStatusCodeSame(403);

        $this->entrar($comissao);
        $aba = $this->client->request('GET', '/voto?aba=aco');
        $opcoes = $aba->filter('[data-voto-canal-mensagem="' . $id . '"] select[name=para] option')->each(static fn (Crawler $c): string => trim($c->text()));
        self::assertSame('Escolha quem atende', $opcoes[0]);
        self::assertContains('Fabio Fiscal · Fiscal', $opcoes);
        $csrf = (string) $aba->filter('#canal-da-mesa input[name=_token]')->attr('value');
        $this->client->request('POST', '/voto/canal/' . $id . '/encaminhar', ['_token' => $csrf, 'para' => (string) $this->primario()->getId()]);
        self::assertStringContainsString('Escolha quem atende.', $this->client->followRedirect()->filter('[data-voto-toasts]')->text(), 'fora da equipe não');
        $this->client->request('POST', '/voto/canal/' . $id . '/encaminhar', ['_token' => $csrf, 'para' => (string) $fiscal->getId()]);
        $aba = $this->client->followRedirect();
        self::assertStringContainsString('Encaminhado para Fabio Fiscal.', $aba->filter('[data-voto-toasts]')->text());
        self::assertSame('Com Fabio Fiscal', trim($aba->filter('[data-voto-canal-mensagem="' . $id . '"] [data-voto-canal-estado]')->text()));

        $this->entrar($fiscal);
        $aba = $this->client->request('GET', '/voto?aba=aco');
        $mensagem = $aba->filter('[data-voto-canal-mensagem="' . $id . '"]');
        self::assertCount(1, $mensagem->filter('input[name=resposta]'), 'quem recebeu responde');
        self::assertCount(0, $mensagem->filter('select[name=para]'), 'mas não encaminha');
        $csrf = (string) $aba->filter('#canal-da-mesa input[name=_token]')->attr('value');
        $this->client->request('POST', '/voto/canal/' . $id . '/encaminhar', ['_token' => $csrf, 'para' => (string) $comissao->getId()]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/voto/canal/' . $id . '/responder', ['_token' => $csrf, 'resposta' => 'A comissão confere.']);
        self::assertResponseRedirects('/voto?aba=aco#canal-da-mesa', 303);
        self::assertSame('A comissão confere.', $this->mensagens($a)[0]->getResposta());
    }

    #[TestDox('Alguém da equipe escreve pelo cartão; votação de outro escritório é recusada e mensagem de outro escritório dá 404')]
    public function testEquipeEscreveEPosse(): void
    {
        $a = $this->assembleiaComUnidades('aberta');
        $estrangeiro = TenantFactory::createOne(['name' => 'Outro Voto ' . uniqid()])->_real();
        $deFora = AssembleiaFactory::new(['tenant' => $estrangeiro])->publicada()->create()->_real();
        $pautaDeFora = PautaDaAssembleiaFactory::new(['assembleia' => $deFora])->comOpcoesPadrao()->aberta()->create()->_real();
        $unidadeDeFora = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $deFora])->_real();
        $mensagemDeFora = new MensagemDaMesa($deFora, $pautaDeFora, $unidadeDeFora, null, 'Fora', 'X', 'De fora', new \DateTimeImmutable());
        $this->em->persist($mensagemDeFora);
        $this->em->flush();
        $eu = $this->primario();
        $this->entrar($eu);

        $aba = $this->client->request('GET', '/voto?aba=aco');
        $votacoes = $aba->filter('#canal-da-mesa select[name=pauta] option')->each(static fn (Crawler $c): string => (string) $c->attr('value'));
        self::assertContains((string) $this->pautaDe($a), $votacoes);
        self::assertNotContains((string) $pautaDeFora->getId(), $votacoes);
        $csrf = (string) $aba->filter('#canal-da-mesa input[name=_token]')->attr('value');

        $this->client->request('POST', '/voto/canal/enviar', ['_token' => $csrf, 'pauta' => (string) $pautaDeFora->getId(), 'texto' => 'Oi']);
        self::assertStringContainsString('Escolha a votação.', $this->client->followRedirect()->filter('[data-voto-toasts]')->text());
        $this->client->request('POST', '/voto/canal/enviar', ['_token' => $csrf, 'pauta' => (string) $this->pautaDe($a), 'texto' => 'A urna abre às 19h?']);
        $aba = $this->client->followRedirect();
        self::assertStringContainsString('Mensagem enviada à mesa.', $aba->filter('[data-voto-toasts]')->text());
        $minha = $this->mensagens($a)[0];
        self::assertSame($eu->getId(), $minha->getAutor()?->getId());
        self::assertNull($minha->getUnidade());

        $this->client->request('POST', '/voto/canal/' . $mensagemDeFora->getId() . '/responder', ['_token' => $csrf, 'resposta' => 'Oi']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/voto/canal/' . $mensagemDeFora->getId() . '/encaminhar', ['_token' => $csrf, 'para' => '1']);
        self::assertResponseStatusCodeSame(404);
        self::assertNull($this->em->find(MensagemDaMesa::class, $mensagemDeFora->getId())?->getResposta());

        $c = $this->assembleiaComUnidades('encerrada');
        $pautaDeC = $c->getPautas()->first();
        self::assertNotFalse($pautaDeC);
        $daArquivada = new MensagemDaMesa($c, $pautaDeC, $this->unidadeDe($c, '101'), null, 'Ana', '101', 'Antiga', new \DateTimeImmutable());
        $this->em->persist($daArquivada);
        $c->arquivar('Encerrada', 'Gestor');
        $this->em->flush();
        $arquivadaId = (int) $daArquivada->getId();
        $this->client->request('POST', '/voto/canal/' . $arquivadaId . '/responder', ['_token' => $csrf, 'resposta' => 'Tarde']);
        self::assertResponseStatusCodeSame(404, 'assembleia arquivada sai do canal');
    }

    private function enviarPeloLink(string $link, string $texto, string $pauta): void
    {
        $csrf = (string) $this->client->request('GET', $link . '/mesa')->filter('input[name=_token]')->attr('value');
        if ('' === $csrf) {
            $csrf = (string) $this->client->request('GET', $link)->filter('input[name=_token]')->attr('value');
        }
        $this->client->request('POST', $link . '/mesa', ['_token' => $csrf, 'texto' => $texto, 'pauta' => $pauta]);
    }

    private function pautaDe(Assembleia $a): int
    {
        $pauta = $this->em->find(Assembleia::class, $a->getId())?->getPautas()->first();
        self::assertNotFalse($pauta);
        self::assertNotNull($pauta);

        return (int) $pauta->getId();
    }

    /** @return list<MensagemDaMesa> */
    private function mensagens(Assembleia $a): array
    {
        $this->em->clear();

        return $this->em->getRepository(MensagemDaMesa::class)->findBy(['assembleia' => $a->getId()], ['id' => 'ASC']);
    }

    private function link(Assembleia $a, string $identificacao): string
    {
        $unidade = $this->em->find(UnidadeDaAssembleia::class, $this->unidadeDe($a, $identificacao)->getId());
        self::assertNotNull($unidade);

        return '/votar/' . UnidadeDaAssembleiaFactory::tokenDe($unidade);
    }

    private function entrar(User $user): void
    {
        $this->logarComTenant($this->client, $user, $this->escritorio);
    }
}
