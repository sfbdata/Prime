<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Master\Service\RegraDosMasters;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Whatsapp\Apoio\AtendimentoDeTeste;
use App\Whatsapp\DTO\ConversaNoAtendimentoOutput;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EtiquetaDoWhatsapp;
use App\Whatsapp\Enum\AcaoNaConversa;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\SituacaoDaConversa;
use App\Whatsapp\Exception\AtendimentoDeOutraPessoaException;
use App\Whatsapp\Exception\ConversaJaAssumida;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\DadoInvalidoNoWhatsappException;
use App\Whatsapp\Exception\EtiquetaCriadaAoMesmoTempoException;
use App\Whatsapp\Exception\ItemNaoEncontradoNoWhatsapp;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\EtiquetaDoWhatsappRepository;
use App\Whatsapp\Service\ConversaVisivel;
use App\Whatsapp\Service\EquipeDoWhatsapp;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use App\Whatsapp\UseCase\AgirNaConversaUseCase;
use App\Whatsapp\UseCase\CriarEtiquetaUseCase;
use App\Whatsapp\UseCase\ListarEquipeDoWhatsappUseCase;
use App\Whatsapp\UseCase\ListarEtiquetasUseCase;
use App\Whatsapp\UseCase\MarcarEtiquetaNaConversaUseCase;
use App\Whatsapp\UseCase\MarcarTodasComoLidasUseCase;
use App\Whatsapp\UseCase\TransferirConversaUseCase;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Atendimento da central (PR 2.3, spec whatsapp-api-oficial-1812 §4.3, §5, B4): as ações do botão direito, a
 * transferência, "Marcar todas como lidas" e as etiquetas, com o banco de verdade e a trilha sem texto de mensagem.
 */
#[CoversClass(AgirNaConversaUseCase::class)]
#[CoversClass(TransferirConversaUseCase::class)]
#[CoversClass(MarcarTodasComoLidasUseCase::class)]
#[CoversClass(MarcarEtiquetaNaConversaUseCase::class)]
#[CoversClass(CriarEtiquetaUseCase::class)]
#[CoversClass(ListarEtiquetasUseCase::class)]
#[CoversClass(ListarEquipeDoWhatsappUseCase::class)]
#[CoversClass(ConversaVisivel::class)]
#[CoversClass(EquipeDoWhatsapp::class)]
#[CoversClass(ConversaDoWhatsappRepository::class)]
#[CoversClass(ConversaNoAtendimentoOutput::class)]
#[CoversClass(AcaoNaConversa::class)]
#[CoversClass(EtiquetaCriadaAoMesmoTempoException::class)]
#[CoversClass(AtendimentoDeOutraPessoaException::class)]
#[CoversClass(ConversaJaAssumida::class)]
final class AtendimentoDaConversaTest extends KernelTestCase
{
    use AtendimentoDeTeste;
    use Factories;

    private EntityManagerInterface $em;
    private Tenant $tenant;
    private ConversaDoWhatsapp $conversa;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = $this->emDoAtendimento();
        $this->tenant = TenantFactory::createOne()->_real();
        $this->conversa = $this->conversaAberta($this->tenant);
    }

    #[TestDox('Assumir: a pessoa vira a responsável e a trilha registra na categoria geral, sem texto')]
    public function testAssumir(): void
    {
        $colaborador = $this->pessoa($this->tenant, 'colaborador');

        $saida = $this->agir()->executar($colaborador, $this->tenant, (int) $this->conversa->getId(), AcaoNaConversa::Assumir);

        self::assertSame($colaborador->getId(), $saida->responsavelId);
        self::assertSame($colaborador, $this->conversa->getAtendimentoAtual()?->getResponsavel());
        [$evento] = $this->eventosDaTrilha($this->tenant, 'conversa_assumida');
        self::assertSame(CategoriaDaTrilha::Geral, $evento->getCategoria());
        self::assertSame(['responsavel_antes_id' => null], $evento->getDados());
        self::assertSame($this->conversa->getId(), $evento->getConversaRef());
        self::assertSame('Colaborador', $evento->getPapel());

        $this->agir()->executar($colaborador, $this->tenant, (int) $this->conversa->getId(), AcaoNaConversa::Liberar);
        self::assertNull($this->conversa->getResponsavel());
        self::assertSame(['responsavel_antes_id' => $colaborador->getId()], $this->eventosDaTrilha($this->tenant, 'conversa_liberada')[0]->getDados());
    }

    #[TestDox('Assumir ao mesmo tempo: quem chega depois recebe "já assumida" e a conversa fica com quem assumiu primeiro')]
    public function testAssumirAoMesmoTempo(): void
    {
        $primeira = $this->pessoa($this->tenant, 'colaborador', 'Ana Primeira');
        $segunda = $this->pessoa($this->tenant, 'primario');
        // A primeira assumiu direto no banco: a conversa que a segunda tem na mão ainda está sem responsável. A segunda é
        // a primária, que vê tudo, para a recusa vir do UPDATE condicional e não da visibilidade.
        $this->em->getConnection()->executeStatement(
            'UPDATE whatsapp_conversa SET responsavel_id = :usuario WHERE id = :id',
            ['usuario' => $primeira->getId(), 'id' => $this->conversa->getId()],
        );

        try {
            $this->agir()->executar($segunda, $this->tenant, (int) $this->conversa->getId(), AcaoNaConversa::Assumir);
            self::fail('A segunda pessoa não pode tomar a conversa que acabou de ser assumida.');
        } catch (ConversaJaAssumida) {
        }

        $responsavel = $this->em->getConnection()->fetchOne('SELECT responsavel_id FROM whatsapp_conversa WHERE id = :id', ['id' => $this->conversa->getId()]);
        self::assertSame($primeira->getId(), (int) $responsavel);
        self::assertSame([], $this->eventosDaTrilha($this->tenant, 'conversa_assumida'));
    }

    #[TestDox('Fixar, arquivar e as volta vão para a trilha geral; lida e não lida mudam a conversa sem trilha')]
    public function testMarcasEAtrilha(): void
    {
        $primario = $this->pessoa($this->tenant, 'primario');
        $id = (int) $this->conversa->getId();

        foreach ([AcaoNaConversa::Fixar, AcaoNaConversa::Arquivar, AcaoNaConversa::NaoLida] as $acao) {
            $saida = $this->agir()->executar($primario, $this->tenant, $id, $acao);
        }
        self::assertTrue($saida->fixada);
        self::assertTrue($saida->arquivada);
        self::assertFalse($saida->lida);
        $saida = $this->agir()->executar($primario, $this->tenant, $id, AcaoNaConversa::Lida);
        self::assertTrue($saida->lida);

        self::assertSame(CategoriaDaTrilha::Geral, $this->eventosDaTrilha($this->tenant, 'conversa_fixada')[0]->getCategoria());
        self::assertSame('Primário', $this->eventosDaTrilha($this->tenant, 'conversa_arquivada')[0]->getPapel());
        self::assertSame([], $this->eventosDaTrilha($this->tenant, 'conversa_lida'));
        self::assertSame([], $this->eventosDaTrilha($this->tenant, 'conversa_nao_lida'));
    }

    #[TestDox('Finalizar e reabrir: o mesmo atendimento, com o mesmo protocolo; finalizar de novo é recusado')]
    public function testFinalizarEReabrir(): void
    {
        $primario = $this->pessoa($this->tenant, 'primario');
        $id = (int) $this->conversa->getId();
        $protocolo = $this->conversa->getAtendimentoAtual()?->getProtocolo();

        $saida = $this->agir()->executar($primario, $this->tenant, $id, AcaoNaConversa::Finalizar);
        self::assertSame(SituacaoDaConversa::Finalizada->value, $saida->situacao);
        self::assertSame($primario, $this->conversa->getAtendimentoAtual()?->getFinalizadoPor());
        $finalizado = $this->eventosDaTrilha($this->tenant, 'atendimento_finalizado')[0];
        self::assertSame(['atendimento_id' => $this->conversa->getAtendimentoAtual()?->getId(), 'protocolo' => $protocolo], $finalizado->getDados());

        try {
            $this->agir()->executar($primario, $this->tenant, $id, AcaoNaConversa::Finalizar);
            self::fail('Não finaliza duas vezes.');
        } catch (DadoInvalidoNoWhatsappException $e) {
            self::assertSame('whatsapp.recusa.atendimento_finalizado', $e->getMessage());
        }

        $saida = $this->agir()->executar($primario, $this->tenant, $id, AcaoNaConversa::Reabrir);
        self::assertSame(SituacaoDaConversa::Aberta->value, $saida->situacao);
        self::assertSame($protocolo, $saida->protocolo);
        self::assertNull($this->conversa->getAtendimentoAtual()?->getFinalizadoEm());
        self::assertCount(1, $this->eventosDaTrilha($this->tenant, 'atendimento_reaberto'));
    }

    #[TestDox('B4: o colaborador não age na conversa de outro sem pasta; ninguém age em conversa de outro escritório')]
    public function testVisibilidade(): void
    {
        $this->conversa->assumir($this->pessoa($this->tenant, 'colaborador'), new \DateTimeImmutable());
        $this->em->flush();
        $intruso = $this->pessoa($this->tenant, 'colaborador');
        $id = (int) $this->conversa->getId();
        $outro = TenantFactory::createOne()->_real();
        $primarioDeLa = $this->pessoa($outro, 'primario');

        $tentativas = [
            fn () => $this->agir()->executar($intruso, $this->tenant, $id, AcaoNaConversa::Arquivar),
            fn () => $this->transferir()->executar($intruso, $this->tenant, $id, (int) $intruso->getId()),
            fn () => $this->agir()->executar($primarioDeLa, $outro, $id, AcaoNaConversa::Fixar),
        ];
        foreach ($tentativas as $tentativa) {
            try {
                $tentativa();
                self::fail('A conversa deveria ser "não encontrada".');
            } catch (ConversaNaoEncontrada) {
            }
        }
        self::assertFalse($this->conversa->isArquivada());
        self::assertFalse($this->conversa->isFixada());
        self::assertSame([], $this->eventosDaTrilha($this->tenant, 'conversa_transferida'));
    }

    #[TestDox('Transferir: só para quem tem vínculo ativo e o módulo; a troca vai para a trilha geral')]
    public function testTransferir(): void
    {
        $primario = $this->pessoa($this->tenant, 'primario');
        $colaborador = $this->pessoa($this->tenant, 'colaborador');
        $id = (int) $this->conversa->getId();

        $saida = $this->transferir()->executar($primario, $this->tenant, $id, (int) $colaborador->getId());

        self::assertSame($colaborador->getId(), $saida->responsavelId);
        $evento = $this->eventosDaTrilha($this->tenant, 'conversa_transferida')[0];
        self::assertSame(CategoriaDaTrilha::Geral, $evento->getCategoria());
        self::assertEquals(['de_id' => null, 'para_id' => $colaborador->getId()], $evento->getDados());

        $semModulo = $this->pessoa($this->tenant, 'sem_modulo');
        $deOutroEscritorio = $this->pessoa(TenantFactory::createOne()->_real(), 'primario');
        $masterSemVinculo = UserFactory::createOne(['roles' => [RegraDosMasters::PAPEL_MASTER]])->_real();
        foreach ([$semModulo, $deOutroEscritorio, $masterSemVinculo] as $quem) {
            try {
                $this->transferir()->executar($primario, $this->tenant, $id, (int) $quem->getId());
                self::fail('Só recebe quem é da equipe do WhatsApp.');
            } catch (DadoInvalidoNoWhatsappException $e) {
                self::assertSame('whatsapp.recusa.transferir_quem', $e->getMessage());
            }
        }
        self::assertSame($colaborador, $this->conversa->getResponsavel());
    }

    #[TestDox('Equipe do "Transferir": o primário e quem tem o módulo, nunca quem não tem nem gente de outro escritório')]
    public function testEquipe(): void
    {
        $primario = $this->pessoa($this->tenant, 'primario', 'Pessoa Primária');
        $colaborador = $this->pessoa($this->tenant, 'colaborador', 'Pessoa Colaboradora');
        $this->pessoa($this->tenant, 'sem_modulo', 'Pessoa Sem Módulo');
        $this->pessoa(TenantFactory::createOne()->_real(), 'primario', 'Pessoa de Fora');

        $equipe = static::getContainer()->get(ListarEquipeDoWhatsappUseCase::class)->executar($this->tenant);

        self::assertEqualsCanonicalizing(
            [[$primario->getId(), 'Pessoa Primária'], [$colaborador->getId(), 'Pessoa Colaboradora']],
            array_map(static fn ($m): array => [$m->id, $m->nome], $equipe),
        );
    }

    #[TestDox('Marcar todas como lidas: só as que o colaborador vê; a conversa de outro continua não lida')]
    public function testMarcarTodasRespeitaAVisibilidade(): void
    {
        $colaborador = $this->pessoa($this->tenant, 'colaborador');
        $deOutro = $this->conversaAberta($this->tenant, '5561977776666');
        $deOutro->assumir($this->pessoa($this->tenant, 'colaborador'), new \DateTimeImmutable());
        $dele = $this->conversaAberta($this->tenant, '5561966665555');
        $dele->assumir($colaborador, new \DateTimeImmutable());
        $deOutroEscritorio = $this->conversaAberta(TenantFactory::createOne()->_real(), '5561955554444');
        $this->em->flush();

        $marcadas = static::getContainer()->get(MarcarTodasComoLidasUseCase::class)->executar($colaborador, $this->tenant);

        self::assertSame(2, $marcadas);
        $this->em->clear();
        $lida = fn (ConversaDoWhatsapp $c): bool => (bool) $this->em->find(ConversaDoWhatsapp::class, $c->getId())?->isLida();
        self::assertTrue($lida($this->conversa), 'sem responsável: ele vê');
        self::assertTrue($lida($dele));
        self::assertFalse($lida($deOutro));
        self::assertFalse($lida($deOutroEscritorio));
    }

    #[TestDox('Criar etiqueta: nome repetido sem diferença de maiúscula devolve a mesma; outro escritório tem a sua')]
    public function testCriarEtiqueta(): void
    {
        $colaborador = $this->pessoa($this->tenant, 'colaborador');
        $criar = static::getContainer()->get(CriarEtiquetaUseCase::class);

        $urgente = $criar->executar($colaborador, $this->tenant, '  Urgente  ');
        $deNovo = $criar->executar($colaborador, $this->tenant, 'URGENTE');
        $outro = TenantFactory::createOne()->_real();
        $deLa = $criar->executar($this->pessoa($outro, 'primario'), $outro, 'urgente');

        self::assertSame('Urgente', $urgente->nome);
        self::assertSame($urgente->id, $deNovo->id);
        self::assertNotSame($urgente->id, $deLa->id);
        self::assertCount(1, $this->eventosDaTrilha($this->tenant, 'etiqueta_criada'));
        self::assertSame(['Urgente'], array_map(static fn ($e): string => $e->nome, static::getContainer()->get(ListarEtiquetasUseCase::class)->executar($this->tenant)));

        try {
            $criar->executar($colaborador, $this->tenant, '   ');
            self::fail('Nome vazio é recusado.');
        } catch (DadoInvalidoNoWhatsappException $e) {
            self::assertSame('whatsapp.recusa.etiqueta_nome', $e->getMessage());
        }
    }

    #[TestDox('Índice único da etiqueta no banco: o mesmo nome em outra caixa, no mesmo escritório, é recusado')]
    public function testIndiceUnicoSemDiferencaDeMaiuscula(): void
    {
        $conexao = $this->em->getConnection();
        $tenantId = $this->tenant->getId();
        $conexao->executeStatement("INSERT INTO whatsapp_etiqueta (tenant_id, nome, criada_em) VALUES (?, 'Prazo', NOW())", [$tenantId]);

        $conexao->beginTransaction();
        try {
            $conexao->executeStatement("INSERT INTO whatsapp_etiqueta (tenant_id, nome, criada_em) VALUES (?, 'PRAZO', NOW())", [$tenantId]);
            self::fail('O índice único funcional deveria recusar.');
        } catch (UniqueConstraintViolationException) {
            $conexao->rollBack();
        }
        self::assertSame(1, (int) $conexao->fetchOne('SELECT COUNT(*) FROM whatsapp_etiqueta WHERE tenant_id = ?', [$tenantId]));
    }

    #[TestDox('Criar a mesma etiqueta ao mesmo tempo: quem perde no índice único recebe a recusa traduzível, não erro 500')]
    public function testCriarEtiquetaAoMesmoTempo(): void
    {
        $colaborador = $this->pessoa($this->tenant, 'colaborador');
        $conexao = $this->em->getConnection();
        $tenantId = $this->tenant->getId();
        // A outra tela gravou "Prazo" depois que esta consultou o nome: a consulta não viu e o índice recusa a gravação.
        $conexao->executeStatement("INSERT INTO whatsapp_etiqueta (tenant_id, nome, criada_em) VALUES (?, 'Prazo', NOW())", [$tenantId]);
        $consultaAtrasada = new class (static::getContainer()->get(ManagerRegistry::class)) extends EtiquetaDoWhatsappRepository {
            public function peloNome(Tenant $tenant, string $nome): ?EtiquetaDoWhatsapp
            {
                return null;
            }
        };
        $container = static::getContainer();
        $criar = new CriarEtiquetaUseCase($this->em, $consultaAtrasada, $container->get(TrilhaDoWhatsapp::class), $container->get(PapelNaTrilha::class), $container->get(ClockInterface::class));

        try {
            $criar->executar($colaborador, $this->tenant, 'PRAZO');
            self::fail('A segunda criação do mesmo nome é recusada.');
        } catch (EtiquetaCriadaAoMesmoTempoException $e) {
            self::assertSame('whatsapp.recusa.etiqueta_em_andamento', $e->getMessage());
            self::assertInstanceOf(UniqueConstraintViolationException::class, $e->getPrevious());
        }
        self::assertSame(1, (int) $conexao->fetchOne('SELECT COUNT(*) FROM whatsapp_etiqueta WHERE tenant_id = ?', [$tenantId]));
        self::assertSame(0, (int) $conexao->fetchOne("SELECT COUNT(*) FROM whatsapp_trilha WHERE tenant_id = ? AND acao = 'etiqueta_criada'", [$tenantId]), 'a trilha não registra o que não foi gravado');
    }

    #[TestDox('Etiquetar a conversa: marca, desmarca e grava na trilha geral; etiqueta de outro escritório não é encontrada')]
    public function testEtiquetarConversa(): void
    {
        $colaborador = $this->pessoa($this->tenant, 'colaborador');
        $etiqueta = static::getContainer()->get(CriarEtiquetaUseCase::class)->executar($colaborador, $this->tenant, 'Prazo');
        $marcar = static::getContainer()->get(MarcarEtiquetaNaConversaUseCase::class);
        $id = (int) $this->conversa->getId();

        $saida = $marcar->executar($colaborador, $this->tenant, $id, $etiqueta->id, true);
        self::assertSame([['id' => $etiqueta->id, 'nome' => 'Prazo']], $saida->paraJson()['etiquetas']);
        $saida = $marcar->executar($colaborador, $this->tenant, $id, $etiqueta->id, false);
        self::assertSame([], $saida->etiquetas);
        self::assertSame(CategoriaDaTrilha::Geral, $this->eventosDaTrilha($this->tenant, 'etiqueta_aplicada')[0]->getCategoria());
        self::assertSame(['etiqueta_id' => $etiqueta->id], $this->eventosDaTrilha($this->tenant, 'etiqueta_removida')[0]->getDados());

        $outro = TenantFactory::createOne()->_real();
        $deLa = static::getContainer()->get(CriarEtiquetaUseCase::class)->executar($this->pessoa($outro, 'primario'), $outro, 'Alheia');
        $this->expectException(ItemNaoEncontradoNoWhatsapp::class);
        $marcar->executar($colaborador, $this->tenant, $id, $deLa->id, true);
    }

    #[TestDox('Marcar a etiqueta já marcada não grava de novo; duas marcações ao mesmo tempo devolvem o estado pedido, sem erro 500')]
    public function testMarcarEtiquetaDuasVezes(): void
    {
        $colaborador = $this->pessoa($this->tenant, 'colaborador');
        $etiqueta = static::getContainer()->get(CriarEtiquetaUseCase::class)->executar($colaborador, $this->tenant, 'Prazo');
        $marcar = static::getContainer()->get(MarcarEtiquetaNaConversaUseCase::class);
        $id = (int) $this->conversa->getId();

        $marcar->executar($colaborador, $this->tenant, $id, $etiqueta->id, true);
        $marcar->executar($colaborador, $this->tenant, $id, $etiqueta->id, true);
        $marcar->executar($colaborador, $this->tenant, $id, $etiqueta->id, false);
        $marcar->executar($colaborador, $this->tenant, $id, $etiqueta->id, false);
        self::assertCount(1, $this->eventosDaTrilha($this->tenant, 'etiqueta_aplicada'), 'marcar de novo não vira evento');
        self::assertCount(1, $this->eventosDaTrilha($this->tenant, 'etiqueta_removida'), 'desmarcar de novo não vira evento');

        // A outra tela marcou depois que esta carregou a conversa: a chave da ponte recusa a segunda gravação.
        $conexao = $this->em->getConnection();
        $conexao->executeStatement('INSERT INTO whatsapp_conversa_etiqueta (conversa_id, etiqueta_id) VALUES (?, ?)', [$id, $etiqueta->id]);

        $saida = $marcar->executar($colaborador, $this->tenant, $id, $etiqueta->id, true);

        self::assertSame([['id' => $etiqueta->id, 'nome' => 'Prazo']], $saida->paraJson()['etiquetas']);
        self::assertSame(1, (int) $conexao->fetchOne('SELECT COUNT(*) FROM whatsapp_conversa_etiqueta WHERE conversa_id = ?', [$id]));
        self::assertSame(1, (int) $conexao->fetchOne("SELECT COUNT(*) FROM whatsapp_trilha WHERE tenant_id = ? AND acao = 'etiqueta_aplicada'", [$this->tenant->getId()]), 'a trilha não registra o que não foi gravado');
    }

    #[TestDox('V4 nas ações: o colaborador que vê pela pasta a conversa aberta de outra pessoa não assume, não libera, não transfere, não finaliza nem arquiva; lida, fixar e etiquetas seguem livres; o primário age')]
    public function testAcoesNaConversaDeOutraPessoa(): void
    {
        $dona = $this->pessoa($this->tenant, 'colaborador', 'Ana Dona');
        $this->conversa->assumir($dona, new \DateTimeImmutable());
        $colega = $this->colaboradorQueVePelaPasta();
        $id = (int) $this->conversa->getId();

        $recusadas = [
            'assumir' => fn () => $this->agir()->executar($colega, $this->tenant, $id, AcaoNaConversa::Assumir),
            'liberar' => fn () => $this->agir()->executar($colega, $this->tenant, $id, AcaoNaConversa::Liberar),
            'transferir' => fn () => $this->transferir()->executar($colega, $this->tenant, $id, (int) $colega->getId()),
            'finalizar' => fn () => $this->agir()->executar($colega, $this->tenant, $id, AcaoNaConversa::Finalizar),
            'arquivar' => fn () => $this->agir()->executar($colega, $this->tenant, $id, AcaoNaConversa::Arquivar),
        ];
        foreach ($recusadas as $nome => $tentativa) {
            try {
                $tentativa();
                self::fail($nome . ': só o primário mexe no atendimento de outra pessoa.');
            } catch (AtendimentoDeOutraPessoaException $e) {
                self::assertSame('whatsapp.recusa.atendimento_de_outro', $e->getMessage(), $nome);
            }
        }
        self::assertSame($dona, $this->conversa->getResponsavel());
        self::assertSame(SituacaoDaConversa::Aberta, $this->conversa->getSituacao());
        self::assertFalse($this->conversa->isArquivada());

        foreach ([AcaoNaConversa::NaoLida, AcaoNaConversa::Lida, AcaoNaConversa::Fixar, AcaoNaConversa::Desafixar] as $livre) {
            $this->agir()->executar($colega, $this->tenant, $id, $livre);
        }
        $etiqueta = static::getContainer()->get(CriarEtiquetaUseCase::class)->executar($colega, $this->tenant, 'Prazo');
        $saida = static::getContainer()->get(MarcarEtiquetaNaConversaUseCase::class)->executar($colega, $this->tenant, $id, $etiqueta->id, true);
        self::assertSame([['id' => $etiqueta->id, 'nome' => 'Prazo']], $saida->paraJson()['etiquetas']);

        $primario = $this->pessoa($this->tenant, 'primario');
        $this->transferir()->executar($primario, $this->tenant, $id, (int) $colega->getId());
        self::assertSame($colega, $this->conversa->getResponsavel(), 'o primário mexe no atendimento de qualquer pessoa');
    }

    private function colaboradorQueVePelaPasta(): User
    {
        $colega = $this->pessoa($this->tenant, 'colaborador', 'Bia Colega');
        $this->verPelaPasta($colega, $this->tenant, $this->conversa);
        self::assertTrue(static::getContainer()->get(VisibilidadeDasConversas::class)->podeVer($colega, $this->tenant, $this->conversa), 'o colega vê a conversa pela pasta');

        return $colega;
    }

    private function agir(): AgirNaConversaUseCase
    {
        return static::getContainer()->get(AgirNaConversaUseCase::class);
    }

    private function transferir(): TransferirConversaUseCase
    {
        return static::getContainer()->get(TransferirConversaUseCase::class);
    }
}
