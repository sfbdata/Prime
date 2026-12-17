<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Auth\User;
use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Factory\Voto\PautaDaAssembleiaFactory;
use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Voto\Controller\MesaEmLoteController;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Enum\EstadoDaPauta;
use App\Voto\Enum\OrdemDasCandidaturas;
use App\Voto\Enum\PapelNaEquipe;
use App\Voto\Enum\SigiloDoVoto;
use App\Voto\Service\LoteDePautas;
use App\Voto\UseCase\EncerrarPautasUseCase;
use App\Voto\UseCase\LiberarPautasUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Zenstruck\Foundry\Test\Factories;

/**
 * A mesa em várias pautas (desenho 18 de 16/12): a janela "Liberar pautas", a faixa e a confirmação de "Encerrar as N pautas
 * abertas" no telão, e as duas ações: abre só as marcadas, uma recusada não segura as outras e o aviso diz qual foi.
 */
#[CoversClass(MesaEmLoteController::class)]
#[CoversClass(LiberarPautasUseCase::class)]
#[CoversClass(EncerrarPautasUseCase::class)]
#[CoversClass(LoteDePautas::class)]
final class MesaEmLoteControllerTest extends JusPrimeWebTestCase
{
    use ComPessoasDoEscritorioDoVoto;
    use Factories;

    private const TOKEN = 'token-de-teste';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->prepararEscritorioDoVoto();
    }

    #[TestDox('Telão com 3 aguardando: botão, janela "Liberar pautas" com as 3 marcadas na ordem do dia e os campos da abertura')]
    public function testJanelaComVariasAguardando(): void
    {
        $a = $this->assembleia(['Orçamento' => null, 'Obras' => null, 'Síndico' => null]);
        $this->entrar($this->colega());
        $tela = $this->telao($a);

        self::assertSame(['Liberar pautas (3 aguardando)'], array_values(array_unique($tela->filter('.vAoM > .vAoMesa > button.vAoLote[data-voto-janela="#janela-liberar-pautas"]')->each(self::texto(...)))));
        $janela = $tela->filter('.vAo > .voto-telao-janela > #janela-liberar-pautas.vModAbrir[hidden] > .vModC');
        self::assertCount(1, $janela, 'uma janela só, fora dos painéis (os escondidos a esconderiam)');
        self::assertSame('Liberar pautas', self::texto($janela->filter('.vH > span')->first()));
        self::assertSame('3 pautas aguardando liberação nesta assembleia', self::texto($janela->filter('form.vModCorpo > b')));
        $quais = $janela->filter('form.vModCorpo > .vModQuais');
        self::assertSame('QUAIS PAUTAS LIBERAR AGORA', self::texto($quais->filter('.vModQuaisTopo > b')));
        self::assertSame(['Todas', 'Nenhuma'], $quais->filter('.vModQuaisTopo > button')->each(self::texto(...)));
        self::assertSame(['1ª Orçamento', '2ª Obras', '3ª Síndico'], $quais->filter('label')->each(self::texto(...)));
        self::assertCount(3, $quais->filter('label > input[name="pautas[]"][checked]'));
        self::assertSame('3 de 3 marcada(s). Desmarque a pauta que ficar para depois: ela continua aguardando e a mesa libera quando quiser.', self::texto($quais->filter('.vModQuaisDica')));
        self::assertCount(1, $janela->filter('select[name="convocacao"]'));
        self::assertCount(1, $janela->filter('select[name="duracao"]'));
        self::assertCount(1, $janela->filter('[data-voto-minutos][hidden] input[name="minutos"]'));
        self::assertSame('Liberar as 3 pautas marcadas', self::texto($janela->filter('button[type="submit"]')));
        self::assertCount(3, $tela->filter('.vAoMesa .vModAbrir'), 'abrir só uma continua existindo em cada pauta');
        self::assertCount(0, $tela->filter('.vAoJuntas, [data-telao-encerrar-todas], [data-telao-pedir-todas]'), 'nenhuma aberta');
    }

    #[TestDox('Uma só aguardando: o botão leva o nome dela, fora do painel dela, e a janela é "Abrir votação"')]
    public function testJanelaComUmaAguardando(): void
    {
        $a = $this->assembleia(['Orçamento' => 'aberta', 'Obras' => null]);
        $this->entrar($this->colega());
        $tela = $this->telao($a);

        $botoes = $tela->filter('button[data-voto-janela="#janela-liberar-pautas"]');
        self::assertSame(['Liberar votação de "Obras"'], $botoes->each(self::texto(...)));
        self::assertCount(1, $tela->filter('.vAoM[data-telao-pauta="' . $this->id($a, 'Orçamento') . '"] button[data-voto-janela="#janela-liberar-pautas"]'));
        $janela = $tela->filter('#janela-liberar-pautas');
        self::assertSame('Abrir votação', self::texto($janela->filter('.vH > span')->first()));
        self::assertCount(0, $janela->filter('.vModQuais'));
        self::assertSame((string) $this->id($a, 'Obras'), $janela->filter('input[type="hidden"][name="pautas[]"]')->attr('value'));
        self::assertCount(0, $tela->filter('.vAoJuntas, [data-telao-encerrar-todas]'), 'uma aberta só: sem faixa');
    }

    #[TestDox('A pauta com horário programado não entra na janela: ela abre sozinha')]
    public function testProgramadaForaDaJanela(): void
    {
        $a = $this->assembleia(['Orçamento' => null, 'Obras' => null, 'Programada' => 'programada']);
        $this->entrar($this->colega());

        self::assertSame(['1ª Orçamento', '2ª Obras'], $this->telao($a)->filter('#janela-liberar-pautas .vModQuais label')->each(self::texto(...)));
    }

    #[TestDox('Liberar: abre só as marcadas, com a mesma hora, convocação e prazo; a desmarcada continua aguardando')]
    public function testLiberaSoAsMarcadas(): void
    {
        $a = $this->assembleia(['Orçamento' => null, 'Obras' => null, 'Síndico' => null]);
        $this->entrar($this->colega());
        $foco = $this->id($a, 'Síndico');
        $this->postar($a, 'liberar', ['Síndico', 'Orçamento'], ['convocacao' => '2', 'duracao' => 'min', 'minutos' => '20', 'em_foco' => (string) $foco]);

        self::assertResponseRedirects('/voto/assembleias/' . $a->getId() . '/telao?pauta=' . $foco);
        $tela = $this->client->followRedirect();
        self::assertSame(['2 pautas liberadas ao mesmo tempo nos celulares.'], $tela->filter('.voto-toast')->each(self::texto(...)));
        $orcamento = $this->pauta($a, 'Orçamento');
        $sindico = $this->pauta($a, 'Síndico');
        self::assertSame([EstadoDaPauta::Aberta, EstadoDaPauta::Aguardando, EstadoDaPauta::Aberta], [$orcamento->getEstado(), $this->pauta($a, 'Obras')->getEstado(), $sindico->getEstado()]);
        self::assertSame([2, 2], [$orcamento->getConvocacao(), $sindico->getConvocacao()]);
        self::assertNotNull($orcamento->getAbertaPorNome());
        self::assertEquals($orcamento->getAbertaEm(), $sindico->getAbertaEm());
        self::assertEquals($orcamento->getPrazoAte(), $sindico->getPrazoAte());
        self::assertSame(1200, (int) $orcamento->getPrazoAte()?->getTimestamp() - (int) $orcamento->getAbertaEm()?->getTimestamp());

        self::assertSame('2 pautas abertas ao mesmo tempo. Cada eleitor vota uma de cada vez, na ordem que quiser.', self::texto($tela->filter('.vAoM:not([hidden]) > .vAoJuntas')));
        self::assertSame('Encerrar as 2 pautas abertas', self::texto($tela->filter('.vAoM:not([hidden]) > .vAoMesa > button.vD[data-telao-pedir-todas]')));
        $ask = $tela->filter('.vAo > form.vAoAsk[role="alertdialog"][hidden]');
        self::assertSame('Encerrar todas as pautas abertas?', self::texto($ask->filter('.vAoAskTexto > b')));
        self::assertSame('As 2 pautas param de aceitar votos ao mesmo tempo. Quem ainda não votou perde o direito nestas pautas. A ação fica registrada na auditoria com responsável, data e horário.', self::texto($ask->filter('.vAoAskTexto > div')));
        self::assertSame(['Cancelar', 'Encerrar todas'], $ask->filter('button')->each(self::texto(...)));
    }

    #[TestDox('Uma já aberta no meio do lote: as outras abrem e o aviso vermelho diz qual falhou e por quê')]
    public function testUmaRecusadaNaoSeguraAsOutras(): void
    {
        $a = $this->assembleia(['Orçamento' => null, 'Obras' => 'aberta', 'Síndico' => null]);
        $this->entrar($this->colega());
        $abertaAntes = $this->pauta($a, 'Obras')->getAbertaEm();
        $this->postar($a, 'liberar', ['Orçamento', 'Obras', 'Síndico'], ['convocacao' => '1', 'duracao' => 'sem']);

        $avisos = $this->client->followRedirect()->filter('.voto-toast');
        self::assertSame(['2 pautas liberadas ao mesmo tempo nos celulares.', 'Não foi possível liberar: "Obras" (Esta pauta já foi aberta.)'], $avisos->each(self::texto(...)));
        self::assertStringContainsString('voto-toast-erro', (string) $avisos->eq(1)->attr('class'));
        foreach (['Orçamento', 'Obras', 'Síndico'] as $titulo) {
            self::assertSame(EstadoDaPauta::Aberta, $this->pauta($a, $titulo)->getEstado());
        }
        self::assertEquals($abertaAntes, $this->pauta($a, 'Obras')->getAbertaEm(), 'a já aberta não muda');
    }

    #[TestDox('Encerrar todas: encerra as abertas (a suspensa também), com responsável e motivo da mesa, e não toca na que aguarda')]
    public function testEncerraTodas(): void
    {
        $a = $this->assembleia(['Orçamento' => 'aberta', 'Obras' => 'suspensa', 'Síndico' => null]);
        $this->entrar($this->colega());
        $this->postar($a, 'encerrar-abertas', ['Orçamento', 'Obras'], ['motivo' => 'Determinação da mesa']);

        self::assertSame(['Pautas encerradas.'], $this->client->followRedirect()->filter('.voto-toast')->each(self::texto(...)));
        foreach (['Orçamento', 'Obras'] as $titulo) {
            $pauta = $this->pauta($a, $titulo);
            self::assertSame(EstadoDaPauta::Encerrada, $pauta->getEstado());
            self::assertSame('Determinação da mesa', $pauta->getMotivoEncerramento());
            self::assertNotNull($pauta->getEncerradaPorNome());
        }
        self::assertEquals($this->pauta($a, 'Orçamento')->getEncerradaEm(), $this->pauta($a, 'Obras')->getEncerradaEm());
        self::assertSame(EstadoDaPauta::Aguardando, $this->pauta($a, 'Síndico')->getEstado());
    }

    #[TestDox('Nenhuma marcada, minutos inválidos ou sem token: aviso vermelho e nada abre')]
    public function testPedidoInvalidoNaoAbreNada(): void
    {
        $a = $this->assembleia(['Orçamento' => null, 'Obras' => null]);
        $this->entrar($this->colega());

        $this->postar($a, 'liberar', [], ['duracao' => 'sem']);
        self::assertSame(['Marque ao menos uma pauta para liberar.'], $this->client->followRedirect()->filter('.voto-toast-erro')->each(self::texto(...)));
        $this->postar($a, 'liberar', ['Orçamento', 'Obras'], ['duracao' => 'min', 'minutos' => '0']);
        self::assertSame(['Informe os minutos, de 1 a 1440.'], $this->client->followRedirect()->filter('.voto-toast-erro')->each(self::texto(...)), 'uma vez só, e não uma por pauta');
        $this->postar($a, 'liberar', ['Orçamento', 'Obras'], ['duracao' => 'sem', '_token' => 'errado']);
        self::assertSame(['A sessão expirou. Recarregue a página e tente de novo.'], $this->client->followRedirect()->filter('.voto-toast-erro')->each(self::texto(...)));
        foreach (['Orçamento', 'Obras'] as $titulo) {
            self::assertSame(EstadoDaPauta::Aguardando, $this->pauta($a, $titulo)->getEstado());
        }
    }

    #[TestDox('Pauta de outra assembleia no meio do pedido e assembleia de outro escritório: 404 e nada abre')]
    public function testPautaAlheiaDa404(): void
    {
        $a = $this->assembleia(['Orçamento' => null]);
        $outra = $this->assembleia(['Obras' => null]);
        $this->entrar($this->colega());

        $this->postar($a, 'liberar', ['Orçamento'], ['duracao' => 'sem'], [$this->id($outra, 'Obras')]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(EstadoDaPauta::Aguardando, $this->pauta($a, 'Orçamento')->getEstado());
        self::assertSame(EstadoDaPauta::Aguardando, $this->pauta($outra, 'Obras')->getEstado());

        $alheia = AssembleiaFactory::new()->publicada()->create()->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $alheia, 'titulo' => 'Alheia'])->comOpcoesPadrao()->create()->_real();
        $this->postar($alheia, 'liberar', [], ['duracao' => 'sem'], [(int) $pauta->getId()]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(EstadoDaPauta::Aguardando->value, $this->em->getConnection()->fetchOne('SELECT estado FROM voto.assembleia_pauta WHERE id = ?', [$pauta->getId()]), 'direto no banco: o filtro do escritório esconde a alheia');
    }

    #[TestDox('Quem só vê (auditoria): telão sem os botões e 403 nas duas ações')]
    public function testQuemSoVeNaoOpera(): void
    {
        $a = $this->assembleia(['Orçamento' => null, 'Obras' => null, 'Síndico' => 'aberta', 'Taxa' => 'aberta']);
        $auditora = $this->colega();
        $this->membro($a, PapelNaEquipe::Auditoria, $auditora);
        $this->entrar($auditora);

        $tela = $this->telao($a);
        self::assertCount(0, $tela->filter('#janela-liberar-pautas, .vAoLote, [data-telao-encerrar-todas]'));
        self::assertCount(4, $tela->filter('.vAoJuntas'), 'a faixa é só informação');
        $this->postar($a, 'liberar', ['Orçamento'], ['duracao' => 'sem']);
        self::assertResponseStatusCodeSame(403);
        $this->postar($a, 'encerrar-abertas', ['Síndico', 'Taxa']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(EstadoDaPauta::Aberta, $this->pauta($a, 'Taxa')->getEstado());
    }

    /** @param array<string, string|null> $pautas título => null (aguardando), aberta, suspensa ou programada */
    private function assembleia(array $pautas): Assembleia
    {
        $a = AssembleiaFactory::new(['tenant' => $this->escritorio])->create()->_real();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $a, 'identificacao' => '101']);
        $ordem = 0;
        foreach ($pautas as $titulo => $estado) {
            $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $a, 'ordem' => ++$ordem, 'titulo' => $titulo])->comOpcoesPadrao()->create()->_real();
            if ('programada' === $estado) {
                $pauta->definirParticipacao(new \DateTimeImmutable('+1 day'), new \DateTimeImmutable('+2 days'), [], OrdemDasCandidaturas::Fixa, SigiloDoVoto::Secreto);
            }
        }
        $this->em->flush();
        $this->em->refresh($a);
        $a->publicar();
        foreach ($a->getPautas() as $pauta) {
            $estado = $pautas[$pauta->getTitulo()];
            if (\in_array($estado, ['aberta', 'suspensa'], true)) {
                $pauta->abrir('Mesa', 1, null);
            }
            if ('suspensa' === $estado) {
                $pauta->suspender('Falta de energia', 'Mesa');
            }
        }
        $this->em->flush();

        return $a;
    }

    /** Sempre relida do banco. */
    private function pauta(Assembleia $a, string $titulo): PautaDaAssembleia
    {
        $this->em->clear();

        return $this->em->getRepository(PautaDaAssembleia::class)->findOneBy(['assembleia' => $a->getId(), 'titulo' => $titulo])
            ?? self::fail('pauta ' . $titulo . ' não encontrada');
    }

    private function id(Assembleia $a, string $titulo): int
    {
        return (int) $this->pauta($a, $titulo)->getId();
    }

    private function telao(Assembleia $a): Crawler
    {
        $tela = $this->client->request('GET', '/voto/assembleias/' . $a->getId() . '/telao');
        self::assertResponseIsSuccessful();

        return $tela;
    }

    /**
     * @param list<string>          $titulos
     * @param array<string, string> $campos
     * @param list<int>             $outrosIds
     */
    private function postar(Assembleia $a, string $acao, array $titulos, array $campos = [], array $outrosIds = []): void
    {
        $this->client->request('GET', '/voto?aba=ele');
        $sessao = $this->client->getRequest()->getSession();
        $sessao->set('_csrf/voto_assembleia_' . $a->getId(), self::TOKEN);
        $sessao->save();
        $ids = array_map(strval(...), [...array_map(fn (string $t): int => $this->id($a, $t), $titulos), ...$outrosIds]);
        $this->client->request('POST', '/voto/assembleias/' . $a->getId() . '/pautas/' . $acao, $campos + ['_token' => self::TOKEN, 'pautas' => $ids]);
    }

    private function entrar(User $user): void
    {
        $this->logarComTenant($this->client, $user, $this->escritorio);
    }

    private static function texto(Crawler $c): string
    {
        return (string) preg_replace('/\s+/u', ' ', trim($c->text()));
    }
}
