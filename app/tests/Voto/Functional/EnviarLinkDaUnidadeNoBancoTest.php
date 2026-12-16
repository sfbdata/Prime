<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Tenant\Tenant;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Factory\Voto\PautaDaAssembleiaFactory;
use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\EventListener\DesistenciaDoEnvioDeLinkListener;
use App\Voto\Message\EnviarLinkDaUnidade;
use App\Voto\MessageHandler\EnviarLinkDaUnidadeHandler;
use App\Voto\Service\HistoricoDoEnvioDeLinks;
use App\Voto\UseCase\EditarUnidadeUseCase;
use App\Voto\UseCase\EnviarLinkDaUnidadeUseCase;
use App\Voto\UseCase\EnviarLinksPorEmailUseCase;
use App\Voto\UseCase\GerarNovoLinkDaUnidadeUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Mime\RawMessage;
use Zenstruck\Foundry\Test\Factories;

/**
 * O worker do envio dos links (uma mensagem por unidade), contra o banco: confere de novo na hora, manda uma vez só,
 * envia a semente ATUAL, não marca a unidade que já tem link novo (nenhuma transação aberta no envio), falha do servidor volta para a fila, endereço
 * recusado não volta, unidade que saiu não quebra o worker, e o histórico só leva ids e palavras fixas.
 */
#[CoversClass(EnviarLinkDaUnidadeUseCase::class)]
#[CoversClass(EnviarLinkDaUnidadeHandler::class)]
#[CoversClass(DesistenciaDoEnvioDeLinkListener::class)]
#[CoversClass(HistoricoDoEnvioDeLinks::class)]
#[CoversClass(GerarNovoLinkDaUnidadeUseCase::class)]
#[Group('voto')]
final class EnviarLinkDaUnidadeNoBancoTest extends KernelTestCase
{
    use Factories;
    use MailerAssertionsTrait;

    private EntityManagerInterface $em;
    private Tenant $tenant;
    private Assembleia $assembleia;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->tenant = TenantFactory::createOne()->_real();
        $this->assembleia = AssembleiaFactory::new(['tenant' => $this->tenant])->publicada()->create()->_real();
        PautaDaAssembleiaFactory::new(['assembleia' => $this->assembleia])->comOpcoesPadrao()->create();
    }

    #[TestDox('Manda o link, marca a unidade só depois do e-mail aceito e grava o histórico sem dado pessoal')]
    public function testEnviaEMarca(): void
    {
        $ator = UserFactory::createOne(['fullName' => 'Síndica Teste'])->_real();
        $unidade = $this->unidade('301', 'ana.voto@exemplo.com');

        $this->entregar($this->mensagem($unidade, (int) $ator->getId()));

        self::assertEmailCount(1);
        $email = self::getMailerMessage(0);
        self::assertNotNull($email);
        self::assertEmailHtmlBodyContains($email, '/votar/' . UnidadeDaAssembleiaFactory::tokenDe($unidade));
        self::assertNotNull($this->linkEnviadoEm($unidade));
        $historico = $this->historico((int) $unidade->getId());
        self::assertCount(1, $historico);
        self::assertEquals(['modo' => 'todos', 'resultado' => 'enviado', 'unidade_id' => (int) $unidade->getId(), 'assembleia_id' => (int) $this->assembleia->getId(), 'evento' => HistoricoDoEnvioDeLinks::EVENTO], $historico[0]['changes'], 'só ids e palavras fixas');
        self::assertSame((int) $ator->getId(), $historico[0]['actor_user_id']);
        $bruto = json_encode($this->todoOHistorico(), \JSON_THROW_ON_ERROR);
        foreach (['ana.voto@exemplo.com', '/votar/', UnidadeDaAssembleiaFactory::tokenDe($unidade), $unidade->getSemente(), $unidade->getResponsavel()] as $proibido) {
            self::assertStringNotContainsString($proibido, $bruto, 'o histórico nunca leva nome, e-mail nem link');
        }
    }

    #[TestDox('A mesma mensagem entregue duas vezes manda um e-mail só')]
    public function testEntregaRepetidaNaoDuplica(): void
    {
        $unidade = $this->unidade('301', 'ana.voto@exemplo.com');
        $mensagem = $this->mensagem($unidade);

        $this->entregar($mensagem);
        $this->entregar($mensagem);

        self::assertEmailCount(1);
        self::assertSame(['enviado', 'ignorada'], array_map(static fn (array $l): string => $l['changes']['resultado'], $this->historico((int) $unidade->getId())), 'a repetição não manda e deixa linha final (o andamento não prende)');
    }

    #[TestDox('"Gerar novo link" antes do envio: sai o link NOVO e a unidade fica marcada com ele')]
    public function testLinkNovoNoMeioVaiONovo(): void
    {
        $unidade = $this->unidade('301', 'ana.voto@exemplo.com');
        $antigo = UnidadeDaAssembleiaFactory::tokenDe($unidade);
        $mensagem = $this->mensagem($unidade);

        static::getContainer()->get(GerarNovoLinkDaUnidadeUseCase::class)->executar($this->tenant, (int) $this->assembleia->getId(), (int) $unidade->getId());
        $this->em->clear();
        $this->entregar($mensagem);

        $email = self::getMailerMessage(0);
        self::assertNotNull($email);
        self::assertEmailHtmlBodyNotContains($email, $antigo);
        $this->em->clear();
        $nova = $this->em->find(UnidadeDaAssembleia::class, $unidade->getId());
        self::assertEmailHtmlBodyContains($email, '/votar/' . UnidadeDaAssembleiaFactory::tokenDe($nova));
        self::assertNotNull($nova->getLinkEnviadoEm());
    }

    #[TestDox('E-mail trocado antes da abertura com um envio ao e-mail antigo marcando no meio: a unidade fica pendente')]
    public function testEmailTrocadoNoMeioDoEnvioFicaPendente(): void
    {
        $unidade = $this->unidade('301', 'ana.voto@exemplo.com');
        // A cópia em memória é de antes da marca: sem zerar no banco, o Doctrine veria "nulo e nulo" e não gravaria nada.
        $copia = $this->em->find(UnidadeDaAssembleia::class, $unidade->getId());
        self::assertNull($copia?->getLinkEnviadoEm());
        $this->em->getConnection()->executeStatement('UPDATE voto.assembleia_unidade SET link_enviado_em = now() WHERE id = ?', [$unidade->getId()]);

        static::getContainer()->get(EditarUnidadeUseCase::class)->executar($this->tenant, (int) $this->assembleia->getId(), (int) $unidade->getId(), [
            'identificacao' => '301', 'bloco' => '', 'situacao' => '', 'fracao' => '', 'responsavel' => 'Ana', 'email' => 'certo.voto@exemplo.com', 'telefone' => '', 'cpf' => '',
        ]);

        self::assertNull($this->linkEnviadoEm($unidade));
    }

    #[TestDox('"Gerar novo link" depois do envio: a unidade volta a pendente (a marca do link antigo não fica de pé) e entra no histórico')]
    public function testLinkNovoDepoisDoEnvioZeraAMarca(): void
    {
        $unidade = $this->unidade('301', 'ana.voto@exemplo.com');
        $this->entregar($this->mensagem($unidade));
        self::assertNotNull($this->linkEnviadoEm($unidade));

        // A cópia da unidade que o gestor tinha na memória, de antes do envio: a troca relê a linha com trava, não usa a cópia.
        $velha = $this->em->find(UnidadeDaAssembleia::class, $unidade->getId());
        self::assertNotNull($velha);
        $this->em->getConnection()->executeStatement('UPDATE voto.assembleia_unidade SET link_enviado_em = NULL WHERE id = ?', [$unidade->getId()]);
        $this->em->refresh($velha);
        $this->em->getConnection()->executeStatement('UPDATE voto.assembleia_unidade SET link_enviado_em = now() WHERE id = ?', [$unidade->getId()]);

        static::getContainer()->get(GerarNovoLinkDaUnidadeUseCase::class)->executar($this->tenant, (int) $this->assembleia->getId(), (int) $unidade->getId());

        self::assertNull($this->linkEnviadoEm($unidade), 'link novo = ainda não recebeu');
        $ultimo = array_slice($this->historico((int) $unidade->getId()), -1)[0];
        self::assertSame('novo_link', $ultimo['changes']['resultado']);
        self::assertSame('novo_link', $ultimo['changes']['modo']);
    }

    #[TestDox('Falha do servidor de e-mail: a unidade segue pendente, o histórico diz "falhou" e a exceção sobe para a fila tentar de novo, sem o endereço')]
    public function testFalhaDoTransporteVoltaParaAFila(): void
    {
        static::getContainer()->set('mailer.mailer', new class () implements MailerInterface {
            public function send(RawMessage $message, ?\Symfony\Component\Mailer\Envelope $envelope = null): void
            {
                throw new TransportException('550 recusou ana.voto@exemplo.com');
            }
        });
        $unidade = $this->unidade('301', 'ana.voto@exemplo.com');

        try {
            $this->entregar($this->mensagem($unidade));
            self::fail('a falha do transporte tem de subir para a fila');
        } catch (\Throwable $falha) {
            $texto = $falha::class . $falha->getMessage() . ($falha->getPrevious()?->getMessage() ?? '');
            self::assertStringNotContainsString('ana.voto@exemplo.com', $texto, 'a exceção da fila não leva o e-mail');
        }

        self::assertNull($this->linkEnviadoEm($unidade));
        self::assertSame('falhou', $this->historico((int) $unidade->getId())[0]['changes']['resultado']);
    }

    #[TestDox('Endereço fora da RFC: grava "recusado", não relança (não tenta de novo) e a unidade segue pendente')]
    public function testEnderecoRecusadoNaoVoltaParaAFila(): void
    {
        $unidade = $this->unidade('301', 'segunda@@exemplo.com');

        $this->entregar($this->mensagem($unidade));

        self::assertEmailCount(0);
        self::assertNull($this->linkEnviadoEm($unidade));
        self::assertSame('recusado', $this->historico((int) $unidade->getId())[0]['changes']['resultado']);
    }

    #[TestDox('Quando a fila desiste, grava "desistiu"; enquanto vai tentar de novo, não grava')]
    public function testDesistenciaDaFila(): void
    {
        $unidade = $this->unidade('301', 'ana.voto@exemplo.com');
        $envelope = new Envelope($this->mensagem($unidade));
        $despachante = static::getContainer()->get('event_dispatcher');

        $despachante->dispatch(new WorkerMessageFailedEvent($envelope, 'comercial', new \RuntimeException('x')));
        self::assertCount(0, $this->historico((int) $unidade->getId()));

        // Terceira repetição já feita (max_retries = 3 do transporte): a fila não tenta mais.
        $despachante->dispatch(new WorkerMessageFailedEvent($envelope->with(new RedeliveryStamp(3)), 'comercial', new \RuntimeException('x')));
        self::assertSame('desistiu', $this->historico((int) $unidade->getId())[0]['changes']['resultado']);
    }

    #[TestDox('Unidade que ficou inapta, sem e-mail, com marca Corrigir no e-mail ou já enviada: não manda e não derruba o worker')]
    public function testNaoManda(): void
    {
        $inapta = UnidadeDaAssembleiaFactory::new()->inapta()->create(['assembleia' => $this->assembleia, 'identificacao' => '1', 'email' => 'inapta.voto@exemplo.com'])->_real();
        $semEmail = $this->unidade('2', null);
        $marcada = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $this->assembleia, 'identificacao' => '3', 'email' => 'marcada.voto@exemplo.com', 'marcaCorrigir' => ['email' => 'valor']])->_real();
        $jaEnviada = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $this->assembleia, 'identificacao' => '4', 'email' => 'enviada.voto@exemplo.com', 'linkEnviadoEm' => new \DateTimeImmutable('-1 day')])->_real();

        foreach ([$inapta, $semEmail, $marcada, $jaEnviada] as $unidade) {
            $this->entregar($this->mensagem($unidade));
        }

        self::assertEmailCount(0);
        self::assertNull($this->linkEnviadoEm($marcada));
        self::assertSame('ignorada', $this->historico((int) $jaEnviada->getId())[0]['changes']['resultado'], 'quem já recebeu também deixa linha final');
        self::assertSame('ignorada', $this->historico((int) $inapta->getId())[0]['changes']['resultado']);
    }

    #[TestDox('Assembleia que deixou de estar publicada, unidade apagada e escritório trocado na mensagem: nada sai e nada quebra')]
    public function testSumiuOuOutroEscritorio(): void
    {
        $unidade = $this->unidade('301', 'ana.voto@exemplo.com');
        $outro = TenantFactory::createOne()->_real();

        $this->entregar(new EnviarLinkDaUnidade((int) $unidade->getId(), (int) $outro->getId(), (int) $this->assembleia->getId()));
        $this->entregar(new EnviarLinkDaUnidade((int) $unidade->getId(), (int) $this->tenant->getId(), (int) $this->assembleia->getId() + 99999));
        $this->entregar(new EnviarLinkDaUnidade(987654321, (int) $this->tenant->getId(), (int) $this->assembleia->getId()));
        $this->em->getConnection()->executeStatement("UPDATE voto.assembleia SET estado = 'rascunho' WHERE id = ?", [$this->assembleia->getId()]);
        $this->em->clear();
        $this->entregar($this->mensagem($unidade));

        self::assertEmailCount(0);
        self::assertNull($this->linkEnviadoEm($unidade));
    }

    #[TestDox('O e-mail do worker conta na cota de envio do sistema (comercial_envio, origem "sistema")')]
    public function testContaNaCota(): void
    {
        $antes = (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM comercial_envio WHERE origem = 'sistema'");
        $unidade = $this->unidade('301', 'ana.voto@exemplo.com');

        $this->entregar($this->mensagem($unidade));

        self::assertSame($antes + 1, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM comercial_envio WHERE origem = 'sistema'"));
    }

    #[TestDox('Nenhuma transação nem trava de linha aberta no momento do envio ao servidor (só a do DAMA do teste)')]
    public function testSemTransacaoNoEnvio(): void
    {
        $conexao = $this->em->getConnection();
        $base = $conexao->getTransactionNestingLevel();
        $nivelNoEnvio = null;
        $this->mailerFalso(function () use ($conexao, &$nivelNoEnvio): void {
            $nivelNoEnvio = $conexao->getTransactionNestingLevel();
        });
        $unidade = $this->unidade('301', 'ana.voto@exemplo.com');

        $this->entregar($this->mensagem($unidade));

        self::assertSame($base, $nivelNoEnvio, 'o servidor de e-mail é chamado fora de qualquer transação nova');
        self::assertNotNull($this->linkEnviadoEm($unidade));
    }

    #[TestDox('"Gerar novo link" DURANTE o envio da fila: o e-mail do link antigo sai, mas a unidade NÃO é marcada e fica pendente')]
    public function testLinkNovoDuranteOEnvioNaoMarca(): void
    {
        $unidade = $this->unidade('301', 'ana.voto@exemplo.com');
        $this->mailerFalso(function () use ($unidade): void {
            static::getContainer()->get(GerarNovoLinkDaUnidadeUseCase::class)->executar($this->tenant, (int) $this->assembleia->getId(), (int) $unidade->getId());
        });

        $this->entregar($this->mensagem($unidade));

        self::assertNull($this->linkEnviadoEm($unidade));
        $resultados = array_map(static fn (array $l): string => $l['changes']['resultado'], $this->historico((int) $unidade->getId()));
        self::assertSame(['novo_link', 'ignorada'], $resultados);
    }

    #[TestDox('"Gerar novo link" DURANTE o Reenviar: a unidade não fica marcada com o link novo')]
    public function testLinkNovoDuranteOReenvioNaoMarca(): void
    {
        $unidade = $this->unidade('301', 'ana.voto@exemplo.com');
        $this->mailerFalso(function () use ($unidade): void {
            static::getContainer()->get(GerarNovoLinkDaUnidadeUseCase::class)->executar($this->tenant, (int) $this->assembleia->getId(), (int) $unidade->getId());
        });

        static::getContainer()->get(EnviarLinksPorEmailUseCase::class)->executar($this->tenant, (int) $this->assembleia->getId(), (int) $unidade->getId());

        self::assertNull($this->linkEnviadoEm($unidade));
        $ultimo = array_slice($this->historico((int) $unidade->getId()), -1)[0]['changes'];
        self::assertSame(['reenvio', 'ignorada'], [$ultimo['modo'], $ultimo['resultado']]);
    }

    #[TestDox('InvalidArgumentException que não é endereço fora da RFC: falha (volta para a fila), nunca "recusado"; no Reenviar só conta a falha')]
    public function testArgumentoInvalidoQueNaoEEnderecoEFalha(): void
    {
        $this->mailerFalso(static function (): void {
            throw new \InvalidArgumentException('qualquer outro argumento ana.voto@exemplo.com');
        });
        $unidade = $this->unidade('301', 'ana.voto@exemplo.com');

        try {
            $this->entregar($this->mensagem($unidade));
            self::fail('tem de relançar para a fila tentar de novo');
        } catch (\RuntimeException $falha) {
            self::assertStringNotContainsString('ana.voto@exemplo.com', $falha->getMessage());
        }
        self::assertSame('falhou', $this->historico((int) $unidade->getId())[0]['changes']['resultado']);

        $resultado = static::getContainer()->get(EnviarLinksPorEmailUseCase::class)->executar($this->tenant, (int) $this->assembleia->getId(), (int) $unidade->getId());
        self::assertSame(1, $resultado->falhas, 'a resposta da tela é a de sempre');
        self::assertSame('falhou', array_slice($this->historico((int) $unidade->getId()), -1)[0]['changes']['resultado']);
        self::assertNull($this->linkEnviadoEm($unidade));
    }

    #[TestDox('O motivo da falha entra no histórico em palavra fixa, na fila e no Reenviar, sem a resposta do servidor')]
    public function testMotivoDaFalhaNoHistorico(): void
    {
        $this->mailerFalso(static function (): void {
            throw new UnexpectedResponseException('Expected 250 but got 550 ana.voto@exemplo.com', 550);
        });
        $unidade = $this->unidade('301', 'ana.voto@exemplo.com');
        try {
            $this->entregar($this->mensagem($unidade));
        } catch (\RuntimeException) {
        }
        static::getContainer()->get(EnviarLinksPorEmailUseCase::class)->executar($this->tenant, (int) $this->assembleia->getId(), (int) $unidade->getId());

        $linhas = $this->historico((int) $unidade->getId());
        self::assertSame([['todos', 'falhou', 'recusada'], ['reenvio', 'falhou', 'recusada']], array_map(static fn (array $l): array => [$l['changes']['modo'], $l['changes']['resultado'], $l['changes']['motivo']], $linhas));
        foreach ($this->todoOHistorico() as $texto) {
            self::assertStringNotContainsString('exemplo.com', $texto);
        }
    }

    private function mailerFalso(callable $aoEnviar): void
    {
        static::getContainer()->set('mailer.mailer', new class ($aoEnviar) implements MailerInterface {
            public function __construct(private readonly \Closure|array|string $aoEnviar)
            {
            }

            public function send(RawMessage $message, ?\Symfony\Component\Mailer\Envelope $envelope = null): void
            {
                ($this->aoEnviar)();
            }
        });
    }

    private function unidade(string $identificacao, ?string $email): UnidadeDaAssembleia
    {
        return UnidadeDaAssembleiaFactory::createOne(['assembleia' => $this->assembleia, 'identificacao' => $identificacao, 'email' => $email, 'responsavel' => 'Ana Responsável'])->_real();
    }

    private function mensagem(UnidadeDaAssembleia $unidade, ?int $solicitante = null): EnviarLinkDaUnidade
    {
        return new EnviarLinkDaUnidade((int) $unidade->getId(), (int) $this->tenant->getId(), (int) $this->assembleia->getId(), $solicitante);
    }

    private function entregar(EnviarLinkDaUnidade $mensagem): void
    {
        static::getContainer()->get(EnviarLinkDaUnidadeHandler::class)($mensagem);
    }

    private function linkEnviadoEm(UnidadeDaAssembleia $unidade): mixed
    {
        return $this->em->getConnection()->fetchOne('SELECT link_enviado_em FROM voto.assembleia_unidade WHERE id = ?', [$unidade->getId()]) ?: null;
    }

    /** @return list<array{changes: array<string, mixed>, actor_user_id: int|null}> */
    private function historico(int $unidadeId): array
    {
        $linhas = $this->em->getConnection()->fetchAllAssociative(
            'SELECT changes, actor_user_id FROM audit_log WHERE action = ? AND entity_class = ? AND entity_id = ? ORDER BY id',
            [HistoricoDoEnvioDeLinks::ACAO, UnidadeDaAssembleia::class, (string) $unidadeId],
        );

        return array_map(static fn (array $l): array => ['changes' => json_decode((string) $l['changes'], true), 'actor_user_id' => null === $l['actor_user_id'] ? null : (int) $l['actor_user_id']], $linhas);
    }

    /** @return list<string> */
    private function todoOHistorico(): array
    {
        return $this->em->getConnection()->fetchFirstColumn('SELECT changes::text FROM audit_log WHERE action = ?', [HistoricoDoEnvioDeLinks::ACAO]);
    }
}
