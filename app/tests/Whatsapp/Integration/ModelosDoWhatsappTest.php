<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Tenant\Tenant;
use App\Repository\UserTenantRepository;
use App\Tenant\Service\RegraDosPrimarios;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Tests\Whatsapp\Apoio\PessoasDoEscritorio;
use App\Tests\Whatsapp\Falso\ClienteDaMetaFalso;
use App\Whatsapp\DTO\ModeloInput;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\CategoriaDoModelo;
use App\Whatsapp\Enum\SituacaoDoModelo;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Exception\SoOPrimarioConectaOWhatsappException;
use App\Whatsapp\Exception\WhatsappDesconectado;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Meta\ModeloNaMeta;
use App\Whatsapp\Message\ProcessarAvisoDaMeta;
use App\Whatsapp\MessageHandler\ProcessarAvisoDaMetaHandler;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\ModeloDoWhatsappRepository;
use App\Whatsapp\Service\ConexaoAtivaDoWhatsapp;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\UseCase\AtualizarSituacaoDoModeloUseCase;
use App\Whatsapp\UseCase\CriarModeloDoWhatsappUseCase;
use App\Whatsapp\UseCase\EditarModeloDoWhatsappUseCase;
use App\Whatsapp\UseCase\ExcluirModeloDoWhatsappUseCase;
use App\Whatsapp\UseCase\SincronizarModelosDoWhatsappUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Os modelos do WhatsApp (PR 2.5, B8): criar, editar e excluir só pelo primário, sempre passando pela Meta primeiro;
 * sincronizar a lista da conta; e a situação que chega pelo aviso `message_template_status_update`.
 */
#[CoversClass(CriarModeloDoWhatsappUseCase::class)]
#[CoversClass(EditarModeloDoWhatsappUseCase::class)]
#[CoversClass(ExcluirModeloDoWhatsappUseCase::class)]
#[CoversClass(SincronizarModelosDoWhatsappUseCase::class)]
#[CoversClass(AtualizarSituacaoDoModeloUseCase::class)]
#[CoversClass(ModeloDoWhatsapp::class)]
#[CoversClass(ModeloDoWhatsappRepository::class)]
#[CoversClass(PrimarioDoWhatsapp::class)]
final class ModelosDoWhatsappTest extends KernelTestCase
{
    use CenarioDoWhatsapp;
    use PessoasDoEscritorio;

    private EntityManagerInterface $em;
    private ClienteDaMetaFalso $meta;
    private Tenant $tenant;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->meta = new ClienteDaMetaFalso();
        [$this->tenant] = $this->escritorioConectado('PN-MOD', 'WABA-MOD');
    }

    #[TestDox('O primário cria: a Meta recebe o corpo com os exemplos, o modelo fica pendente com o id dela e a trilha registra sem o texto')]
    public function testPrimarioCriaModelo(): void
    {
        $primario = $this->primarioDe($this->tenant);
        $modelo = $this->criar()->executar($primario, $this->tenant, self::input());

        self::assertSame('90001', $modelo->getMetaId());
        self::assertSame(SituacaoDoModelo::Pendente, $modelo->getSituacao());
        self::assertSame(['Maria', '15/01'], $modelo->getExemplos());
        self::assertSame($primario, $modelo->getCriadoPor());
        $pedido = $this->meta->modelosCriados[0];
        self::assertSame([['type' => 'BODY', 'text' => self::CORPO, 'example' => ['body_text' => [['Maria', '15/01']]]]], $pedido->componentes());
        self::assertSame('UTILITY', $pedido->categoria);

        $evento = $this->evento('modelo_criado');
        self::assertSame(CategoriaDaTrilha::Configuracao, $evento?->getCategoria());
        self::assertStringNotContainsString('audiência', (string) json_encode($evento?->getDados()), 'a trilha nunca guarda o texto');
    }

    #[TestDox('Colaborador não cria, não edita nem exclui; nada vai para a Meta')]
    public function testSoOPrimario(): void
    {
        $colaborador = $this->colaboradorDe($this->tenant);
        $modelo = $this->modeloAprovado();

        foreach ([
            fn () => $this->criar()->executar($colaborador, $this->tenant, self::input()),
            fn () => $this->editar()->executar($colaborador, $this->tenant, (int) $modelo->getId(), self::input()),
            fn () => $this->excluir()->executar($colaborador, $this->tenant, (int) $modelo->getId()),
        ] as $acao) {
            try {
                $acao();
                self::fail('Colaborador não pode mexer em modelo.');
            } catch (SoOPrimarioConectaOWhatsappException) {
            }
        }
        self::assertSame([], $this->meta->chamadas);
    }

    #[TestDox('Primário de outro escritório não mexe no modelo deste')]
    public function testOutroEscritorio(): void
    {
        [$outro] = $this->escritorioConectado('PN-OUTRO', 'WABA-OUTRO');
        $modelo = $this->modeloAprovado();

        $this->expectException(PedidoRecusadoNoWhatsapp::class);
        $this->excluir()->executar($this->primarioDe($outro), $outro, (int) $modelo->getId());
    }

    #[TestDox('Regras da Meta conferidas antes: nome, variável sem exemplo, variável na ponta, autenticação, repetido')]
    public function testRegrasAntesDeChamarAMeta(): void
    {
        $primario = $this->primarioDe($this->tenant);
        $this->modeloAprovado();
        $casos = [
            new ModeloInput('Aviso Processual', 'pt_BR', CategoriaDoModelo::Utilidade, self::CORPO, ['Maria', '15/01']),
            new ModeloInput('aviso_novo', 'pt_BR', CategoriaDoModelo::Utilidade, self::CORPO, ['Maria']),
            new ModeloInput('aviso_novo', 'pt_BR', CategoriaDoModelo::Utilidade, 'Olá {{2}}, tudo bem?', ['x']),
            new ModeloInput('aviso_novo', 'pt_BR', CategoriaDoModelo::Utilidade, '{{1}}, sua audiência mudou.', ['x']),
            new ModeloInput('aviso_novo', 'pt_BR', CategoriaDoModelo::Autenticacao, 'Seu código é este.', []),
            new ModeloInput('aviso_novo', 'xx', CategoriaDoModelo::Utilidade, 'Texto simples.', []),
            new ModeloInput('aviso_audiencia', 'pt_BR', CategoriaDoModelo::Utilidade, 'Texto simples.', []),
        ];
        foreach ($casos as $i => $caso) {
            try {
                $this->criar()->executar($primario, $this->tenant, $caso);
                self::fail("Caso {$i} deveria ser recusado.");
            } catch (PedidoRecusadoNoWhatsapp) {
            }
        }
        self::assertSame([], $this->meta->modelosCriados);
    }

    #[TestDox('A Meta recusou a criação: nada fica gravado e o motivo volta')]
    public function testMetaRecusaCriacao(): void
    {
        $this->meta->falha = new FalhaNaMeta(100, 'Invalid parameter', 400);
        try {
            $this->criar()->executar($this->primarioDe($this->tenant), $this->tenant, self::input());
            self::fail('Deveria recusar.');
        } catch (PedidoRecusadoNoWhatsapp $e) {
            self::assertStringContainsString('A Meta recusou o modelo', $e->getMessage());
        }
        self::assertSame([], $this->modelos()->doEscritorio($this->tenant));
    }

    #[TestDox('Sem número conectado não cria')]
    public function testSemConexao(): void
    {
        $tenant = \App\Tests\Factory\Tenant\TenantFactory::createOne()->_real();
        $this->expectException(WhatsappDesconectado::class);
        $this->criar()->executar($this->primarioDe($tenant), $tenant, self::input());
    }

    #[TestDox('Editar: a Meta recebe a categoria e o texto novos; o modelo volta a pendente e o motivo antigo sai')]
    public function testEditar(): void
    {
        $modelo = $this->modeloAprovado();
        $modelo->mudarSituacao(SituacaoDoModelo::Rejeitado, 'INVALID_FORMAT', new \DateTimeImmutable());
        $this->em->flush();

        $this->editar()->executar($this->primarioDe($this->tenant), $this->tenant, (int) $modelo->getId(), new ModeloInput('ignorado', 'en_US', CategoriaDoModelo::Marketing, 'Novo texto para {{1}} hoje.', ['Ana']));

        self::assertSame('7001', $this->meta->modelosEditados[0]['metaId']);
        self::assertSame('aviso_audiencia', $this->meta->modelosEditados[0]['pedido']->nome, 'o nome não muda');
        self::assertSame(SituacaoDoModelo::Pendente, $modelo->getSituacao());
        self::assertNull($modelo->getMotivoDaRejeicao());
        self::assertSame(CategoriaDoModelo::Marketing, $modelo->getCategoria());
        self::assertSame('pt_BR', $modelo->getIdioma());
    }

    #[TestDox('Modelo em análise não se edita')]
    public function testEmAnaliseNaoEdita(): void
    {
        $modelo = $this->modeloAprovado();
        $modelo->mudarSituacao(SituacaoDoModelo::Pendente, null, new \DateTimeImmutable());
        $this->em->flush();

        $this->expectException(PedidoRecusadoNoWhatsapp::class);
        $this->editar()->executar($this->primarioDe($this->tenant), $this->tenant, (int) $modelo->getId(), self::input());
    }

    #[TestDox('Excluir: sai da Meta e do BlueJus; se a Meta já não tem, sai do BlueJus do mesmo jeito')]
    public function testExcluir(): void
    {
        $primario = $this->primarioDe($this->tenant);
        $modelo = $this->modeloAprovado();
        $this->excluir()->executar($primario, $this->tenant, (int) $modelo->getId());
        self::assertSame([['metaId' => '7001', 'nome' => 'aviso_audiencia']], $this->meta->modelosExcluidos);
        self::assertSame([], $this->modelos()->doEscritorio($this->tenant));
        self::assertSame(CategoriaDaTrilha::Apagamento, $this->evento('modelo_excluido')?->getCategoria());

        $outro = $this->modeloAprovado('outro_modelo', '7002');
        $this->meta->falha = new FalhaNaMeta(100, 'Template not found', 404);
        $this->excluir()->executar($primario, $this->tenant, (int) $outro->getId());
        self::assertSame([], $this->modelos()->doEscritorio($this->tenant));
    }

    #[TestDox('Sincronizar: entra o novo, atualiza o existente (pelo id ou pelo nome), sai o que a Meta apagou')]
    public function testSincronizar(): void
    {
        $existente = $this->modeloAprovado();
        $apagadoNaMeta = $this->modeloAprovado('sumiu', '7999');
        $semId = ModeloDoWhatsapp::criadoNoBluejus($this->tenant, 'sem_id', 'pt_BR', CategoriaDoModelo::Utilidade, 'Oi {{1}} ok', ['a'], null, new \DateTimeImmutable());
        $this->em->persist($semId);
        $this->em->flush();
        $idDoApagado = $apagadoNaMeta->getId();

        $this->meta->modelosNaMeta = [
            new ModeloNaMeta('7001', 'aviso_audiencia', 'pt_BR', 'MARKETING', 'PAUSED', 'RED', 'Texto da Meta {{1}}.', [['type' => 'BODY', 'text' => 'Texto da Meta {{1}}.']], null),
            new ModeloNaMeta('8001', 'boas_festas', 'pt_BR', 'MARKETING', 'APPROVED', 'GREEN', 'Boas festas!', [], null),
            new ModeloNaMeta('8002', 'sem_id', 'pt_BR', 'UTILITY', 'REJECTED', null, 'Oi {{1}} ok', [], 'INVALID_FORMAT'),
        ];
        $contagem = $this->sincronizar()->executar($this->tenant, null);

        self::assertSame(['novos' => 1, 'atualizados' => 2, 'removidos' => 1], $contagem);
        self::assertSame(SituacaoDoModelo::Pausado, $existente->getSituacao());
        self::assertSame('RED', $existente->getQualidade());
        self::assertSame(CategoriaDoModelo::Marketing, $existente->getCategoria());
        self::assertSame('8002', $semId->getMetaId());
        self::assertSame('INVALID_FORMAT', $semId->getMotivoDaRejeicao());
        self::assertNull($this->em->find(ModeloDoWhatsapp::class, $idDoApagado));
        self::assertSame(SituacaoDoModelo::Aprovado, $this->modelos()->porMetaId($this->tenant, '8001')?->getSituacao());
        self::assertSame(['novos' => 1, 'atualizados' => 2, 'removidos' => 1], $this->evento('modelos_sincronizados')?->getDados());
    }

    #[TestDox('Aviso da Meta: aprova, rejeita com motivo, exclui; aviso de outra conta não muda nada')]
    public function testSituacaoPeloAviso(): void
    {
        $modelo = $this->modeloAprovado();
        $modelo->mudarSituacao(SituacaoDoModelo::Pendente, null, new \DateTimeImmutable());
        [$outro] = $this->escritorioConectado('PN-OUTRA', 'WABA-OUTRA');
        $doOutro = ModeloDoWhatsapp::daMeta($outro, '7001', 'aviso_audiencia', 'pt_BR', CategoriaDoModelo::Utilidade, SituacaoDoModelo::Pendente, 'x', [], new \DateTimeImmutable());
        $this->em->persist($doOutro);
        $this->em->flush();

        $this->processar(self::avisoDeModelo('WABA-MOD', '7001', 'REJECTED', 'INVALID_FORMAT'));
        self::assertSame(SituacaoDoModelo::Rejeitado, $modelo->getSituacao());
        self::assertSame('INVALID_FORMAT', $modelo->getMotivoDaRejeicao());
        self::assertSame(SituacaoDoModelo::Pendente, $doOutro->getSituacao(), 'o mesmo id em outra conta não muda');

        $this->processar(self::avisoDeModelo('WABA-MOD', '7001', 'APPROVED', 'NONE'));
        self::assertSame(SituacaoDoModelo::Aprovado, $modelo->getSituacao());
        self::assertNull($modelo->getMotivoDaRejeicao());

        $this->processar(self::avisoDeModelo('WABA-MOD', '7001', 'FLAGGED', null));
        self::assertSame(SituacaoDoModelo::Aprovado, $modelo->getSituacao(), 'FLAGGED é só aviso de qualidade');

        $id = $modelo->getId();
        $this->processar(self::avisoDeModelo('WABA-MOD', '7001', 'DELETED', null));
        $this->em->clear();
        self::assertNull($this->em->find(ModeloDoWhatsapp::class, $id));
        self::assertNotNull($this->em->find(ModeloDoWhatsapp::class, $doOutro->getId()));
    }

    #[TestDox('B2: a conta que passou a outro escritório não muda os modelos de quem desconectou; a suspensa ainda recebe o aviso')]
    public function testAvisoSoParaAConexaoAtiva(): void
    {
        // O escritório do setUp desconecta: a linha guarda o WABA-MOD, e a conta passa a outro escritório.
        $doDesconectado = $this->modeloAprovado();
        $conexaoVelha = $this->em->getRepository(ConexaoWhatsapp::class)->findOneBy(['tenant' => $this->tenant]);
        self::assertNotNull($conexaoVelha);
        $conexaoVelha->desconectar(null);
        $this->em->flush();
        self::assertSame('WABA-MOD', $conexaoVelha->getWabaId(), 'o desconectar mantém a conta');
        [$novo, $conexaoNova] = $this->escritorioConectado('PN-MOD-NOVO', 'WABA-MOD');
        $doNovo = ModeloDoWhatsapp::daMeta($novo, '7001', 'aviso_audiencia', 'pt_BR', CategoriaDoModelo::Utilidade, SituacaoDoModelo::Aprovado, self::CORPO, [], new \DateTimeImmutable());
        $this->em->persist($doNovo);
        $this->em->flush();

        $this->processar(self::avisoDeModelo('WABA-MOD', '7001', 'REJECTED', 'INVALID_FORMAT'));

        self::assertSame(SituacaoDoModelo::Rejeitado, $doNovo->getSituacao(), 'o escritório com a conta conectada recebe o aviso');
        self::assertSame(SituacaoDoModelo::Aprovado, $doDesconectado->getSituacao(), 'a cópia velha de quem desconectou não muda');

        $conexaoNova->suspender();
        $this->em->flush();
        $this->processar(self::avisoDeModelo('WABA-MOD', '7001', 'APPROVED', 'NONE', time() + 60));
        self::assertSame(SituacaoDoModelo::Aprovado, $doNovo->getSituacao(), 'a conexão suspensa continua recebendo o aviso');
        self::assertSame(SituacaoDoModelo::Aprovado, $doDesconectado->getSituacao());
    }

    #[TestDox('Preencher troca cada variável pelo valor e conta as variáveis')]
    public function testPreencher(): void
    {
        $modelo = $this->modeloAprovado();
        self::assertSame(2, $modelo->quantidadeDeVariaveis());
        self::assertSame('Olá, Ana. Sua audiência é dia 20/02.', $modelo->preencher(['Ana', '20/02']));
    }

    private const CORPO = 'Olá, {{1}}. Sua audiência é dia {{2}}.';

    #[TestDox('Erro da Meta que não é 404 não apaga o modelo local: a sincronização acerta depois')]
    public function testExcluirComOutroErroMantemOModelo(): void
    {
        $modelo = $this->modeloAprovado();
        $this->meta->falha = new FalhaNaMeta(100, 'Invalid parameter', 400);

        try {
            $this->excluir()->executar($this->primarioDe($this->tenant), $this->tenant, (int) $modelo->getId());
            self::fail('Deveria recusar.');
        } catch (PedidoRecusadoNoWhatsapp $e) {
            self::assertStringNotContainsString('Invalid parameter', $e->getMessage(), 'a frase da Meta, em inglês, não vai para a tela');
        }
        self::assertCount(1, $this->modelos()->doEscritorio($this->tenant));
    }

    #[TestDox('A Meta recusou a edição: o modelo local continua como estava')]
    public function testMetaRecusaEdicao(): void
    {
        $modelo = $this->modeloAprovado();
        $modelo->mudarSituacao(SituacaoDoModelo::Rejeitado, 'INVALID_FORMAT', new \DateTimeImmutable());
        $this->em->flush();
        $this->meta->falha = new FalhaNaMeta(100, 'Invalid parameter', 400);

        try {
            $this->editar()->executar($this->primarioDe($this->tenant), $this->tenant, (int) $modelo->getId(), new ModeloInput('aviso_audiencia', 'pt_BR', CategoriaDoModelo::Marketing, 'Novo texto para {{1}} hoje.', ['Ana']));
            self::fail('Deveria recusar.');
        } catch (PedidoRecusadoNoWhatsapp) {
        }
        self::assertSame(SituacaoDoModelo::Rejeitado, $modelo->getSituacao());
        self::assertSame(CategoriaDoModelo::Utilidade, $modelo->getCategoria());
    }

    #[TestDox('A sincronização de um escritório não toca nos modelos de outro')]
    public function testSincronizarNaoVazaEntreEscritorios(): void
    {
        [$outro] = $this->escritorioConectado('PN-OUTRO', 'WABA-OUTRO');
        $doOutro = ModeloDoWhatsapp::daMeta($outro, '8001', 'do_outro', 'pt_BR', CategoriaDoModelo::Utilidade, SituacaoDoModelo::Aprovado, self::CORPO, [], new \DateTimeImmutable());
        $this->em->persist($doOutro);
        $this->em->flush();

        $this->sincronizar()->executar($this->tenant, null);

        self::assertSame([], $this->modelos()->doEscritorio($this->tenant));
        self::assertCount(1, $this->modelos()->doEscritorio($outro));
    }

    #[TestDox('Aviso fora de ordem: o mais velho que a última situação que valeu é descartado')]
    public function testAvisoForaDeOrdem(): void
    {
        $modelo = ModeloDoWhatsapp::daMeta($this->tenant, '7001', 'aviso_audiencia', 'pt_BR', CategoriaDoModelo::Utilidade, SituacaoDoModelo::Pendente, self::CORPO, [], new \DateTimeImmutable('2026-12-18 08:00:00'));
        $this->em->persist($modelo);
        $this->em->flush();
        $aprovadoEm = (new \DateTimeImmutable('2026-12-18 10:00:00'))->getTimestamp();

        $this->processar(self::avisoDeModelo('WABA-MOD', '7001', 'APPROVED', 'NONE', $aprovadoEm));
        $this->processar(self::avisoDeModelo('WABA-MOD', '7001', 'REJECTED', 'INVALID_FORMAT', $aprovadoEm - 60));
        $this->processar(self::avisoDeModelo('WABA-MOD', '7001', 'PAUSED', null, $aprovadoEm));

        self::assertSame(SituacaoDoModelo::Aprovado, $modelo->getSituacao(), 'o REJECTED atrasado e o de mesmo instante não desfazem o APPROVED');
        self::assertSame($aprovadoEm, $modelo->getSituacaoDaMetaEm()?->getTimestamp());

        $this->processar(self::avisoDeModelo('WABA-MOD', '7001', 'PAUSED', null, $aprovadoEm + 60));
        self::assertSame(SituacaoDoModelo::Pausado, $modelo->getSituacao(), 'o aviso mais novo vale');
    }

    private static function input(): ModeloInput
    {
        return new ModeloInput('aviso_audiencia', 'pt_BR', CategoriaDoModelo::Utilidade, self::CORPO, ['Maria', '15/01']);
    }

    private function modeloAprovado(string $nome = 'aviso_audiencia', string $metaId = '7001'): ModeloDoWhatsapp
    {
        $modelo = ModeloDoWhatsapp::daMeta($this->tenant, $metaId, $nome, 'pt_BR', CategoriaDoModelo::Utilidade, SituacaoDoModelo::Aprovado, self::CORPO, [], new \DateTimeImmutable());
        $this->em->persist($modelo);
        $this->em->flush();

        return $modelo;
    }

    private static function avisoDeModelo(string $wabaId, string $metaId, string $evento, ?string $motivo, ?int $time = null): string
    {
        return (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [array_filter([
            'id' => $wabaId,
            'time' => $time,
            'changes' => [['field' => 'message_template_status_update', 'value' => array_filter([
                'event' => $evento,
                'message_template_id' => (int) $metaId,
                'message_template_name' => 'aviso_audiencia',
                'message_template_language' => 'pt_BR',
                'reason' => $motivo,
            ], static fn ($v): bool => null !== $v)]],
        ], static fn ($v): bool => null !== $v)]]);
    }

    private function processar(string $corpo): void
    {
        $handler = static::getContainer()->get(ProcessarAvisoDaMetaHandler::class);
        $handler(new ProcessarAvisoDaMeta($corpo));
    }

    private function evento(string $acao): ?EventoDaTrilhaDoWhatsapp
    {
        return $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findOneBy(['acao' => $acao, 'tenant' => $this->tenant], ['id' => 'DESC']);
    }

    private function modelos(): ModeloDoWhatsappRepository
    {
        return static::getContainer()->get(ModeloDoWhatsappRepository::class);
    }

    private function primario(): PrimarioDoWhatsapp
    {
        $c = static::getContainer();

        return new PrimarioDoWhatsapp($c->get(UserTenantRepository::class), $c->get(RegraDosPrimarios::class));
    }

    private function conexao(): ConexaoAtivaDoWhatsapp
    {
        return new ConexaoAtivaDoWhatsapp(static::getContainer()->get(ConexaoWhatsappRepository::class), self::cofreDeTeste());
    }

    private function criar(): CriarModeloDoWhatsappUseCase
    {
        $c = static::getContainer();

        return new CriarModeloDoWhatsappUseCase($this->em, $this->modelos(), $this->conexao(), $this->meta, $this->primario(), $c->get(TrilhaDoWhatsapp::class), $c->get(ClockInterface::class));
    }

    private function editar(): EditarModeloDoWhatsappUseCase
    {
        $c = static::getContainer();

        return new EditarModeloDoWhatsappUseCase($this->em, $this->modelos(), $this->conexao(), $this->meta, $this->primario(), $c->get(TrilhaDoWhatsapp::class), $c->get(ClockInterface::class));
    }

    private function excluir(): ExcluirModeloDoWhatsappUseCase
    {
        $c = static::getContainer();

        return new ExcluirModeloDoWhatsappUseCase($this->em, $this->modelos(), $this->conexao(), $this->meta, $this->primario(), $c->get(TrilhaDoWhatsapp::class));
    }

    private function sincronizar(): SincronizarModelosDoWhatsappUseCase
    {
        $c = static::getContainer();

        return new SincronizarModelosDoWhatsappUseCase($this->em, $this->modelos(), $this->conexao(), $this->meta, $c->get(TrilhaDoWhatsapp::class), $c->get(ClockInterface::class));
    }
}
