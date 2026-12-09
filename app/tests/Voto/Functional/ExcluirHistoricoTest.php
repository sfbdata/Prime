<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\FonteDeConteudo;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Factory\Voto\PautaDaAssembleiaFactory;
use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Voto\Armazenamento\ChavesDoVoto;
use App\Voto\Controller\CicloDaPautaController;
use App\Voto\DTO\ComprovanteDeParticipacao;
use App\Voto\DTO\RegistrarVotoInput;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\CenarioDaAssembleia;
use App\Voto\Enum\PapelNaEquipe;
use App\Voto\EventListener\BarreiraDoHistoricoExcluidoListener;
use App\Voto\Exception\CedulaNaoEncontradaException;
use App\Voto\Message\EnviarComprovanteDoVoto;
use App\Voto\MessageHandler\EnviarComprovanteDoVotoHandler;
use App\Voto\Repository\ParticipacaoNaPautaRepository;
use App\Voto\Service\ComprovanteDoVoto;
use App\Voto\Service\CorreioDoComprovante;
use App\Voto\UseCase\ConferirComprovanteUseCase;
use App\Voto\UseCase\ExcluirHistoricoDaAssembleiaUseCase;
use App\Voto\UseCase\RegistrarVotoUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Zenstruck\Foundry\Test\Factories;

/**
 * "Excluir histórico da assembleia" (POST /voto/assembleias/{id}/excluir-historico; spec voto-excluir-historico-0912,
 * §8): o dado da eleição some e a casca fica, com a trilha `voto_exclh` (selo e autor, sem dado pessoal); permissão,
 * CSRF, posse, menu e janela do desenho, a casca na tela, no portal e no Master, as fotos, o comprovante pendente na
 * fila e o voto em trânsito.
 */
#[CoversClass(CicloDaPautaController::class)]
#[CoversClass(ExcluirHistoricoDaAssembleiaUseCase::class)]
#[CoversClass(BarreiraDoHistoricoExcluidoListener::class)]
#[Group('voto')]
final class ExcluirHistoricoTest extends JusPrimeWebTestCase
{
    use ComHistoricoExcluidoDoVoto;
    use ComPessoasDoEscritorioDoVoto;
    use Factories;

    private const AVISO = 'O histórico desta assembleia foi excluído.';

    private KernelBrowser $client;
    private User $gestor;

    /** @var list<string> destinatários do correio falso do comprovante */
    private array $enviados = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->prepararEscritorioDoVoto();
        $teste = $this;
        static::getContainer()->set(CorreioDoComprovante::class, new class ($teste) implements CorreioDoComprovante {
            public function __construct(private readonly ExcluirHistoricoTest $teste)
            {
            }

            public function enviar(string $destinatario, ComprovanteDeParticipacao $comprovante): void
            {
                $this->teste->anotarEnvio($destinatario);
            }
        });
        $this->gestor = $this->primario();
        $this->logarComTenant($this->client, $this->gestor, $this->escritorio);
    }

    /** @internal o correio falso do setUp anota aqui */
    public function anotarEnvio(string $destinatario): void
    {
        $this->enviados[] = $destinatario;
    }

    #[TestDox('Caminho feliz: as tabelas filhas esvaziam (com voto nominal e mensagens do canal), a casca fica marcada, uma trilha voto_exclh com selo e autor; as outras assembleias ficam intactas')]
    public function testCaminhoFeliz(): void
    {
        $a = $this->encerradaComHistorico($this->escritorio, 'AGO Feliz');
        $vizinha = $this->encerradaComHistorico($this->escritorio, 'AGO Vizinha');
        $alheia = $this->encerradaComHistorico(TenantFactory::createOne()->_real(), 'AGO Alheia');
        foreach ([$a, $vizinha, $alheia] as $assembleia) {
            $this->comVotoNominalEMensagens($assembleia, $this->gestor);
        }
        $cheia = ['assembleia' => 1, 'pautas' => 2, 'opcoes' => 6, 'participacoes' => 2, 'votos_nominais' => 1, 'unidades' => 2, 'ocorrencias_da_unidade' => 1, 'ocorrencias_da_votacao' => 1, 'mensagens_da_mesa' => 2];
        self::assertSame($cheia, $this->contagens((int) $a->getId()), 'o DELETE de cada tabela roda com linhas');
        self::assertSame($cheia, $this->contagens((int) $vizinha->getId()));
        self::assertSame($cheia, $this->contagens((int) $alheia->getId()));

        $this->postar((int) $a->getId(), ' excluir ');

        self::assertResponseRedirects('/voto?aba=ges#assembleia-' . $a->getId());
        self::assertSame('Histórico de AGO Feliz excluído. A trilha de auditoria guardou o registro.', $this->avisoDoPainel());
        self::assertSame(['assembleia' => 1, 'pautas' => 2, 'opcoes' => 0, 'participacoes' => 0, 'votos_nominais' => 0, 'unidades' => 0, 'ocorrencias_da_unidade' => 0, 'ocorrencias_da_votacao' => 0, 'mensagens_da_mesa' => 0], $this->contagens((int) $a->getId()));
        $casca = $this->em->getConnection()->fetchAssociative('SELECT historico_excluido_em, historico_excluido_por_nome FROM voto.assembleia WHERE id = ?', [$a->getId()]);
        self::assertNotNull($casca['historico_excluido_em'] ?? null);
        self::assertSame($this->gestor->getFullName(), $casca['historico_excluido_por_nome']);
        self::assertSame($cheia, $this->contagens((int) $vizinha->getId()), 'a outra do mesmo escritório fica intacta (voto nominal e mensagens também)');
        self::assertSame($cheia, $this->contagens((int) $alheia->getId()), 'a de outro escritório fica intacta (voto nominal e mensagens também)');

        $trilha = $this->em->getConnection()->fetchAllAssociative(
            "SELECT actor_user_id, actor_email, tenant_id FROM audit_log WHERE action = 'voto_exclh' AND entity_class = ? AND entity_id = ?",
            [Assembleia::class, (string) $a->getId()],
        );
        self::assertCount(1, $trilha);
        self::assertSame($this->gestor->getId(), (int) $trilha[0]['actor_user_id']);
        self::assertSame($this->gestor->getEmail(), $trilha[0]['actor_email']);
        self::assertSame($this->escritorio->getId(), (int) $trilha[0]['tenant_id']);
        $changes = $this->trilhaDaExclusao((int) $a->getId());
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $changes['selo']);
        self::assertSame([1, 1], array_column($changes['pautas'], 'participacoes'));
        self::assertSame(2, $changes['apagados']['unidades']);
        self::assertSame(1, $changes['apagados']['votos_nominais']);
        self::assertSame(2, $changes['apagados']['mensagens_da_mesa']);
        $texto = json_encode($changes, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        foreach (['Posso mudar o voto?', 'A urna fecha às 20h.'] as $mensagem) {
            self::assertStringNotContainsString($mensagem, $texto, 'as mensagens não vão para a trilha nem para o selo');
        }
    }

    #[TestDox('A trilha não leva dado pessoal: identificação, nome, e-mail, CPF, telefone nem o código BJV')]
    public function testTrilhaSemDadoPessoal(): void
    {
        $a = $this->encerradaComHistorico($this->escritorio, 'AGO Sigilo');
        $codigos = $this->codigosBjv($a);
        self::assertCount(1, $codigos);

        $this->postar((int) $a->getId(), 'EXCLUIR');

        $texto = json_encode($this->trilhaDaExclusao((int) $a->getId()), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"selo"', $texto);
        foreach ([...self::DADOS_PESSOAIS, ...$codigos] as $pessoal) {
            self::assertStringNotContainsString($pessoal, $texto);
        }
    }

    /** @return iterable<string, array{PapelNaEquipe}> */
    public static function papeisQueSoVisualizam(): iterable
    {
        yield 'auditoria' => [PapelNaEquipe::Auditoria];
        yield 'fiscal' => [PapelNaEquipe::Fiscal];
        yield 'conselho' => [PapelNaEquipe::Conselho];
    }

    #[DataProvider('papeisQueSoVisualizam')]
    #[TestDox('$papel só visualiza: 403, nada é apagado e o item não aparece no menu')]
    public function testVisualizarRecebe403(PapelNaEquipe $papel): void
    {
        $a = $this->encerradaComHistorico($this->escritorio, 'AGO Equipe');
        $this->membro($a, PapelNaEquipe::Comissao, $this->colega(), 'Comissão');
        $pessoa = $this->colega();
        $this->membro($a, $papel, $pessoa, 'Quem só vê');
        $this->logarComTenant($this->client, $pessoa, $this->escritorio);

        $tela = $this->client->request('GET', '/voto?aba=ges');
        self::assertCount(0, $tela->filter('[data-voto-janela="#janela-excluir-historico-' . $a->getId() . '"]'));
        $this->postar((int) $a->getId(), 'EXCLUIR');

        self::assertResponseStatusCodeSame(403);
        self::assertSame(2, $this->contagens((int) $a->getId())['unidades']);
        self::assertSame([], $this->trilhaDaExclusao((int) $a->getId()));
    }

    #[TestDox('CSRF inválido, confirmação errada e pauta aberta: avisam e nada é apagado; o EntityManager continua aberto')]
    public function testRecusas(): void
    {
        $a = $this->encerradaComHistorico($this->escritorio, 'AGO Recusas');
        $id = (int) $a->getId();

        $this->client->request('POST', '/voto/assembleias/' . $id . '/excluir-historico', ['_token' => 'invalido', 'confirmacao' => 'EXCLUIR']);
        self::assertSame('A sessão expirou. Recarregue a página e tente de novo.', $this->avisoDoPainel());
        foreach (['', 'excluir tudo', 'AGO Recusas'] as $digitado) {
            $this->postar($id, $digitado);
            self::assertSame('Escreva EXCLUIR para confirmar.', $this->avisoDoPainel());
        }

        $aberta = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'AGO Aberta'])->publicada()->create()->_real();
        PautaDaAssembleiaFactory::new(['assembleia' => $aberta])->comOpcoesPadrao()->aberta()->create();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $aberta]);
        $this->postar((int) $aberta->getId(), 'EXCLUIR');
        self::assertSame('O histórico só pode ser excluído com todas as votações encerradas.', $this->avisoDoPainel());

        $simulacao = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'AGO Treino'])->publicada()->simulacao()->create()->_real();
        PautaDaAssembleiaFactory::new(['assembleia' => $simulacao])->comOpcoesPadrao()->encerrada()->create();
        $this->postar((int) $simulacao->getId(), 'EXCLUIR');
        self::assertSame('O histórico só pode ser excluído com todas as votações encerradas.', $this->avisoDoPainel());

        self::assertTrue($this->em->isOpen(), 'a recusa de negócio não fecha o EntityManager');
        self::assertSame(2, $this->contagens($id)['unidades']);
        self::assertSame(1, $this->contagens((int) $aberta->getId())['unidades']);
        self::assertSame([], $this->trilhaDaExclusao($id));
        $this->client->request('GET', '/voto?aba=ges');
        self::assertResponseIsSuccessful();
    }

    #[TestDox('Assembleia de outro escritório dá 404 e fica intacta; GET não é aceito')]
    public function testOutroEscritorio(): void
    {
        $alheia = $this->encerradaComHistorico(TenantFactory::createOne()->_real(), 'AGO Alheia');

        $this->postar((int) $alheia->getId(), 'EXCLUIR');
        self::assertResponseStatusCodeSame(404);
        self::assertSame(2, $this->contagens((int) $alheia->getId())['unidades']);

        $this->client->request('GET', '/voto/assembleias/' . $alheia->getId() . '/excluir-historico');
        self::assertResponseStatusCodeSame(405);
    }

    #[TestDox('Menu: o item com Editar e a ordem do dia encerrada, com a janela do desenho; sem item com pauta aberta nem na simulação')]
    public function testMenuEJanela(): void
    {
        $encerrada = $this->encerradaComHistorico($this->escritorio, 'AGO Menu');
        $aberta = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'AGO Menu Aberta'])->publicada()->create()->_real();
        PautaDaAssembleiaFactory::new(['assembleia' => $aberta])->comOpcoesPadrao()->aberta()->create();
        $treino = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'AGO Menu Treino'])->publicada()->simulacao()->create()->_real();
        PautaDaAssembleiaFactory::new(['assembleia' => $treino])->comOpcoesPadrao()->encerrada()->create();

        $tela = $this->client->request('GET', '/voto?aba=ges');

        self::assertResponseIsSuccessful();
        $item = $tela->filter('[data-voto-janela="#janela-excluir-historico-' . $encerrada->getId() . '"]');
        self::assertCount(1, $item);
        self::assertSame('Excluir histórico da assembleia', trim($item->text()));
        self::assertCount(1, $item->filter('i.bi-trash3'));
        self::assertCount(0, $tela->filter('[data-voto-janela="#janela-excluir-historico-' . $aberta->getId() . '"]'));
        self::assertCount(0, $tela->filter('[data-voto-janela="#janela-excluir-historico-' . $treino->getId() . '"]'));

        $janela = $tela->filter('#janela-excluir-historico-' . $encerrada->getId());
        self::assertCount(1, $janela);
        self::assertSame('Excluir histórico da assembleia', trim($janela->filter('.vH span')->first()->text()));
        self::assertSame('AGO Menu', trim($janela->filter('.vModCorpo > b')->text()));
        self::assertSame('Isto apaga, sem possibilidade de recuperar:', trim($janela->filter('.vModCorpo > div')->first()->text()));
        self::assertSame(
            ['as cédulas e a urna cifrada', 'os comprovantes dos eleitores', 'a lista de aptos e as ocorrências', 'o resultado apurado e a relação de votantes'],
            $janela->filter('.vModEfeitos li')->each(static fn ($li): string => trim($li->text())),
        );
        self::assertSame(
            'Permanece na trilha de auditoria o registro da exclusão, com autor, data e o selo de integridade, que é o que prova o que existiu. Gere a ata e o relatório antes, se ainda não gerou.',
            trim($janela->filter('.vModCaixaTrilha')->text()),
        );
        self::assertStringContainsString('Escreva EXCLUIR para confirmar', $janela->filter('label.vL')->text());
        self::assertSame('EXCLUIR', $janela->filter('input[name="confirmacao"]')->attr('placeholder'));
        $botao = $janela->filter('button[type="submit"]');
        self::assertSame('Excluir definitivamente', trim($botao->text()));
        self::assertNotNull($botao->attr('disabled'), 'desabilitado até escrever EXCLUIR');
        self::assertSame('Escreva EXCLUIR para confirmar.', $janela->filter('form')->attr('data-voto-excluir-historico-aviso'));
        self::assertSame('/voto/assembleias/' . $encerrada->getId() . '/excluir-historico', $janela->filter('form')->attr('action'));
    }

    #[TestDox('Casca: cartão com "Histórico excluído", sem resultado nem participação; leitura com o aviso; portal e BJV como não encontrados; Apagar ainda funciona')]
    public function testCasca(): void
    {
        $a = $this->encerradaComHistorico($this->escritorio, 'AGO Casca');
        $id = (int) $a->getId();
        $codigoPublico = (string) $a->getCodigoPublico();
        $codigos = $this->codigosBjv($a);
        $this->postar($id, 'EXCLUIR');
        $this->em->clear();

        $tela = $this->client->request('GET', '/voto?aba=ges');
        $cartao = $tela->filter('#assembleia-' . $id);
        self::assertStringStartsWith('Histórico excluído em ', trim($cartao->filter('[data-voto-historico-excluido]')->text()));
        self::assertStringContainsString('por ' . $this->gestor->getFullName(), $cartao->filter('[data-voto-historico-excluido]')->text());
        self::assertCount(0, $cartao->filter('.voto-participacao'), 'sem aptos nem votantes');
        self::assertCount(0, $cartao->filter('.voto-decisao, [data-voto-janela^="#janela-relatorio"]'), 'sem resultado nem relatório');
        self::assertCount(0, $cartao->filter('[data-voto-janela="#janela-excluir-historico-' . $id . '"]'));
        self::assertCount(0, $cartao->filter('a[href="/voto/assembleias/' . $id . '/unidades"]'), 'Unidades sai do menu');
        self::assertCount(1, $cartao->filter('[data-voto-janela="#janela-apagar-' . $id . '"]'), 'Apagar continua');
        foreach (['/voto?aba=tra', '/voto?aba=aco', '/voto?aba=ele'] as $aba) {
            $outra = $this->client->request('GET', $aba);
            self::assertStringNotContainsString('AGO Casca', $outra->filter('body')->text(), $aba . ': a casca fica de fora');
        }

        $this->client->request('GET', '/voto/assembleias/' . $id . '/unidades');
        self::assertSame(self::AVISO, $this->avisoDoPainel());
        $this->client->request('GET', '/voto/v/' . $codigoPublico);
        self::assertResponseStatusCodeSame(404);
        $casca = $this->em->getRepository(Assembleia::class)->find($id);
        self::assertInstanceOf(Assembleia::class, $casca);
        self::assertNull(static::getContainer()->get(ConferirComprovanteUseCase::class)->executar($casca, $codigos[0]));

        $this->client->request('POST', '/voto/assembleias/' . $id . '/apagar', ['_token' => $this->tokenValido('voto_assembleia_' . $id), 'confirmacao' => 'APAGAR']);
        self::assertSame('Votação apagada para sempre.', $this->avisoDoPainel());
        self::assertSame(0, $this->contagens($id)['assembleia']);
    }

    #[TestDox('Canal com a mesa: a casca sai do cartão; enviar para ela é recusado; responder e encaminhar a mensagem que saiu e o canal do morador dão 404')]
    public function testCanalDaMesaSomeComACasca(): void
    {
        $a = $this->encerradaComHistorico($this->escritorio, 'AGO Canal');
        $this->comVotoNominalEMensagens($a, $this->gestor);
        $id = (int) $a->getId();
        $pautaId = (string) $this->primeiraPauta($a)->getId();
        $ana = $a->getUnidades()->filter(static fn (UnidadeDaAssembleia $u): bool => 'Bloco Azul 1207' === $u->getIdentificacao())->first();
        self::assertInstanceOf(UnidadeDaAssembleia::class, $ana);
        $link = '/votar/' . UnidadeDaAssembleiaFactory::tokenDe($ana);
        $daEquipe = (int) $this->em->getConnection()->fetchOne('SELECT id FROM voto.mensagem_da_mesa WHERE assembleia_id = ? AND autor_id IS NOT NULL', [$id]);
        $csrfDoMorador = (string) $this->client->request('GET', $link . '/mesa')->filter('input[name=_token]')->attr('value');
        if ('' === $csrfDoMorador) {
            $csrfDoMorador = (string) $this->client->request('GET', $link)->filter('input[name=_token]')->attr('value');
        }
        $aba = $this->client->request('GET', '/voto?aba=aco');
        self::assertContains($pautaId, $this->votacoesDoCanal($aba), 'antes da exclusão, a assembleia está no canal');
        $csrfDaEquipe = (string) $aba->filter('#canal-da-mesa input[name=_token]')->attr('value');

        $this->postar($id, 'EXCLUIR');
        $this->avisoDoPainel();
        $this->em->clear();

        $aba = $this->client->request('GET', '/voto?aba=aco');
        self::assertNotContains($pautaId, $this->votacoesDoCanal($aba), 'a casca sai do canal');
        self::assertStringNotContainsString('A urna fecha às 20h.', $aba->filter('body')->text());
        $this->client->request('POST', '/voto/canal/enviar', ['_token' => $csrfDaEquipe, 'pauta' => $pautaId, 'texto' => 'Ainda dá?']);
        self::assertStringContainsString('Escolha a votação.', $this->client->followRedirect()->filter('[data-voto-toasts]')->text());
        foreach (['responder' => ['resposta' => 'Tarde'], 'encaminhar' => ['para' => (string) $this->gestor->getId()]] as $acao => $dados) {
            $this->client->request('POST', '/voto/canal/' . $daEquipe . '/' . $acao, ['_token' => $csrfDaEquipe] + $dados);
            self::assertResponseStatusCodeSame(404, $acao . ': a mensagem saiu com o histórico');
        }
        $this->client->request('GET', $link . '/mesa');
        self::assertResponseStatusCodeSame(404, 'o canal do morador: a unidade saiu');
        $this->client->request('POST', $link . '/mesa', ['_token' => $csrfDoMorador, 'texto' => 'Ainda dá?', 'pauta' => $pautaId]);
        self::assertResponseStatusCodeSame(404, 'enviar pelo link do morador: a unidade saiu');
        self::assertSame(0, $this->contagens($id)['mensagens_da_mesa'], 'nada foi gravado na casca');
    }

    #[TestDox('Arquivar em lote: a casca é arquivada como no arquivar individual, junto com uma publicada sem exclusão')]
    public function testLoteArquivaACasca(): void
    {
        $casca = $this->encerradaComHistorico($this->escritorio, 'AGO Lote Casca');
        $normal = $this->encerradaComHistorico($this->escritorio, 'AGO Lote Normal');
        $this->postar((int) $casca->getId(), 'EXCLUIR');
        $this->avisoDoPainel();

        $this->client->request('POST', '/voto/assembleias/lote/arquivar', [
            '_token' => $this->tokenValido('voto_assembleia_lote'),
            'ids' => [$casca->getId(), $normal->getId()],
            'motivo' => 'Assembleias de 2025 concluídas',
        ]);

        self::assertResponseRedirects('/voto?aba=ges');
        self::assertSame('2 votação(ões) arquivada(s).', $this->avisoDoPainel());
        foreach ([$casca, $normal] as $a) {
            self::assertSame('Assembleias de 2025 concluídas', $this->em->getConnection()->fetchOne('SELECT arquivada_motivo FROM voto.assembleia WHERE id = ?', [$a->getId()]), (string) $a->getTitulo());
        }
        self::assertNotFalse($this->em->getConnection()->fetchOne('SELECT historico_excluido_em FROM voto.assembleia WHERE id = ? AND historico_excluido_em IS NOT NULL', [$casca->getId()]), 'continua casca');
    }

    #[TestDox('Fotos das candidaturas: saem do armazenamento com a exclusão')]
    public function testFotosRemovidas(): void
    {
        $a = $this->encerradaComHistorico($this->escritorio, 'AGO Fotos');
        $opcao = $this->primeiraPauta($a)->getOpcoesDeVoto()[0];
        $opcao->definirFoto('0123456789abcdef0123456789abcdef.jpg');
        $this->em->flush();
        $armazenamento = static::getContainer()->get(ArmazenamentoDeArquivos::class);
        $chave = ChavesDoVoto::fotoDaCandidatura($opcao);
        $armazenamento->gravar($chave, FonteDeConteudo::deTexto('JPEG'));

        $this->postar((int) $a->getId(), 'EXCLUIR');

        self::assertFalse($armazenamento->existe($chave));
        self::assertSame(1, $this->trilhaDaExclusao((int) $a->getId())['apagados']['fotos']);
    }

    #[TestDox('Voto em trânsito: o que entrou antes vai para o selo; o que chega depois é recusado; o comprovante pendente na fila não envia nem estoura')]
    public function testVotoEmTransitoEComprovantePendente(): void
    {
        $a = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'AGO Trânsito'])->publicada()->create()->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $a])->comOpcoesPadrao()->aberta()->create()->_real();
        $antes = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $a, 'email' => 'antes@example.invalid'])->_real();
        $depois = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $a, 'email' => 'depois@example.invalid'])->_real();
        $tokenDeDepois = UnidadeDaAssembleiaFactory::tokenDe($depois);
        $this->votar(UnidadeDaAssembleiaFactory::tokenDe($antes), $pauta);
        $mensagens = $this->mensagensDeComprovante();
        self::assertCount(1, $mensagens);
        $this->em->refresh($pauta);
        $pauta->encerrar('Mesa', 'Fim da votação');
        $this->em->flush();

        $this->postar((int) $a->getId(), 'EXCLUIR');

        self::assertSame(1, $this->trilhaDaExclusao((int) $a->getId())['pautas'][0]['participacoes'], 'o voto que entrou antes está no selo');
        try {
            $this->votar($tokenDeDepois, $pauta);
            self::fail('O voto depois da exclusão devia ser recusado.');
        } catch (CedulaNaoEncontradaException) {
            $this->addToAssertionCount(1);
        }
        $this->client->request('GET', '/votar/' . UnidadeDaAssembleiaFactory::tokenDe($antes) . '/pauta/' . $pauta->getId() . '/comprovante.pdf');
        self::assertFalse($this->client->getResponse()->isSuccessful(), 'o comprovante da cédula não sai mais');
        static::getContainer()->get(EnviarComprovanteDoVotoHandler::class)($mensagens[0]);
        self::assertSame([], $this->enviados, 'a participação sumiu: não envia');
    }

    #[TestDox('Master: a casca aparece com a marca e fica fora de aptos, votantes, participação e quórum, na tela e no CSV')]
    public function testMaster(): void
    {
        $sufixo = uniqid();
        $casca = $this->encerradaComHistorico($this->escritorio, 'Casca ' . $sufixo, CenarioDaAssembleia::Ensino);
        $viva = $this->encerradaComHistorico($this->escritorio, 'Viva ' . $sufixo, CenarioDaAssembleia::Ensino);
        $this->excluirPeloUseCase($casca, $this->gestor);
        $this->em->clear();
        $master = UserFactory::createOne(['roles' => ['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO']])->_real();
        $tenantDoMaster = TenantFactory::createOne()->_real();
        $this->em->persist(new UserTenant($master, $tenantDoMaster));
        $this->em->flush();
        $this->logarComTenant($this->client, $master, $tenantDoMaster);

        $this->client->request('GET', '/master/voto/estatisticas?categoria=ensino');
        self::assertResponseIsSuccessful();
        $dados = json_decode((string) $this->client->getResponse()->getContent(), true, 8, \JSON_THROW_ON_ERROR);
        $linhas = array_values(array_filter($dados['linhas'], static fn (array $l): bool => str_ends_with($l['assembleia'], $sufixo)));
        self::assertCount(2, $linhas);
        [$daCasca] = array_values(array_filter($linhas, static fn (array $l): bool => str_starts_with($l['assembleia'], 'Casca')));
        [$daViva] = array_values(array_filter($linhas, static fn (array $l): bool => str_starts_with($l['assembleia'], 'Viva')));
        self::assertTrue($daCasca['historicoExcluido']);
        self::assertNull($daCasca['aptos']);
        self::assertNull($daCasca['votantes']);
        self::assertNull($daCasca['participacao']);
        self::assertNull($daCasca['quorum']);
        self::assertFalse($daViva['historicoExcluido']);
        self::assertSame(1, $daViva['votantes']);
        self::assertSame(2, $dados['kpis']['realizadas'], 'a casca conta como votação realizada');
        self::assertSame($daViva['aptos'], $dados['kpis']['aptos'], 'só a viva entra nos aptos');
        self::assertSame($daViva['participacao'], $dados['kpis']['participacao']);

        $this->client->request('GET', '/master/voto/estatisticas.csv?categoria=ensino');
        $csv = (string) $this->client->getResponse()->getContent();
        $linhaDaCasca = array_values(array_filter(explode("\n", $csv), static fn (string $l): bool => str_contains($l, 'Casca ' . $sufixo)));
        self::assertCount(1, $linhaDaCasca);
        $campos = str_getcsv($linhaDaCasca[0], ';');
        self::assertSame('Encerrada, histórico excluído', $campos[5]);
        self::assertSame(['', '', '', ''], \array_slice($campos, 7, 4), 'aptos, votantes, participação e quórum vazios');
    }

    private function postar(int $id, string $confirmacao): void
    {
        $this->client->request('POST', '/voto/assembleias/' . $id . '/excluir-historico', ['_token' => $this->tokenValido('voto_assembleia_' . $id), 'confirmacao' => $confirmacao]);
    }

    private function votar(string $token, PautaDaAssembleia $pauta): void
    {
        $opcao = $pauta->getOpcoesDeVoto()[0];
        static::getContainer()->get(RegistrarVotoUseCase::class)->executar(RegistrarVotoInput::deUma($token, (int) $pauta->getId(), (int) $opcao->getId()));
    }

    /** @return list<EnviarComprovanteDoVoto> */
    private function mensagensDeComprovante(): array
    {
        $fila = static::getContainer()->get('messenger.transport.comercial');
        self::assertInstanceOf(InMemoryTransport::class, $fila);

        return array_values(array_filter(
            array_map(static fn ($envelope): object => $envelope->getMessage(), $fila->getSent()),
            static fn (object $m): bool => $m instanceof EnviarComprovanteDoVoto,
        ));
    }

    /** @return list<string> os códigos BJV das participações da assembleia (antes de excluir) */
    private function codigosBjv(Assembleia $a): array
    {
        $comprovante = static::getContainer()->get(ComprovanteDoVoto::class);

        return array_map(
            static fn (array $p): string => $comprovante->codigo($p['unidadeId'], $p['pautaId'], $p['registradaEm']),
            static::getContainer()->get(ParticipacaoNaPautaRepository::class)->paraConferencia($a),
        );
    }

    /** @return list<string> os ids das votações que o cartão "Canal com a mesa" oferece */
    private function votacoesDoCanal(Crawler $aba): array
    {
        return $aba->filter('#canal-da-mesa select[name=pauta] option')->each(static fn (Crawler $c): string => (string) $c->attr('value'));
    }

    private function avisoDoPainel(): string
    {
        if (!$this->client->getResponse()->isRedirect()) {
            return '';
        }
        $tela = $this->client->followRedirect();

        return trim($tela->filter('.voto-toast')->count() > 0 ? $tela->filter('.voto-toast')->first()->text() : '');
    }

    /** Grava na sessão um token CSRF conhecido (ver ApagarVotacaoTest::tokenValido). */
    private function tokenValido(string $id): string
    {
        $this->client->request('GET', '/voto?aba=ele');
        $sessao = $this->client->getRequest()->getSession();
        $sessao->set('_csrf/' . $id, 'token-de-teste-' . $id);
        $sessao->save();

        return 'token-de-teste-' . $id;
    }
}
