<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Auth\User;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Factory\Voto\PautaDaAssembleiaFactory;
use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use App\Voto\DTO\IncluirParticipanteInput;
use App\Voto\DTO\PautaNaCedulaOutput;
use App\Voto\DTO\PautaNoPainel;
use App\Voto\DTO\RegistrarVotoInput;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\EstadoDaPauta;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\InclusaoSoDaAdministracaoException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\ParticipacaoNaPautaRepository;
use App\Voto\Repository\PautaDaAssembleiaRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\AcessoAAssembleia;
use App\Voto\Service\HistoricoDoEnvioDeLinks;
use App\Voto\Service\LeitorDaListaDeUnidades;
use App\Voto\Service\SeloDeIntegridadeDaAssembleia;
use App\Voto\Service\SerializacaoDaConfiguracao;
use App\Voto\Service\TokenDaUnidade;
use App\Voto\Service\TransacaoDoVoto;
use App\Voto\UseCase\EnviarLinksPorEmailUseCase;
use App\Voto\UseCase\GerarDocumentoDeAuditoriaUseCase;
use App\Voto\UseCase\IncluirParticipanteUseCase;
use App\Voto\UseCase\MontarCedulaUseCase;
use App\Voto\UseCase\MontarPainelDeUnidadesUseCase;
use App\Voto\UseCase\ObterAndamentoDoEnvioDeLinksUseCase;
use App\Voto\UseCase\ObterAssembleiaUseCase;
use App\Voto\UseCase\ObterAtaDaAssembleiaUseCase;
use App\Voto\UseCase\ObterParticipacaoDaPautaUseCase;
use App\Voto\UseCase\RegistrarAuditoriaDaInclusaoDeParticipanteUseCase;
use App\Voto\UseCase\RegistrarVotoUseCase;
use Doctrine\DBAL\Driver\PDO\Exception as ErroDoPdo;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Incluir participante com a assembleia iniciada, contra o banco (spec voto-incluir-participante-1612, seção 9): a pauta
 * encerrada não muda em nada, as demais contam a unidade, e a lista da abertura fica como estava.
 */
#[CoversClass(IncluirParticipanteUseCase::class)]
#[CoversClass(RegistrarAuditoriaDaInclusaoDeParticipanteUseCase::class)]
#[Group('voto')]
final class IncluirParticipanteNoBancoTest extends KernelTestCase
{
    use ComPessoasDoEscritorioDoVoto;
    use Factories;

    private const MOTIVO = 'Faltou na planilha da administradora';

    private User $administracao;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->prepararEscritorioDoVoto();
        $this->administracao = $this->primario();
    }

    #[TestDox('A pauta encerrada fica idêntica (aptos, percentual, resultado) e as outras contam a unidade nova')]
    public function testQuorumDaEncerradaNaoMuda(): void
    {
        $a = $this->assembleia(['encerrada', 'aberta', 'suspensa', 'aguardando']);
        $this->votarDireto($a, 1, '101');
        $antes = $this->pautasLidas($a);

        $this->incluir($a, '201');

        $depois = $this->pautasLidas($a);
        self::assertEquals($antes[1], $depois[1], 'a pauta encerrada não muda em nada');
        foreach ([2, 3, 4] as $ordem) {
            self::assertSame($antes[$ordem]->unidadesAptas + 1, $depois[$ordem]->unidadesAptas, 'pauta ' . $ordem);
        }
    }

    #[TestDox('Peso por fração: o peso apto da encerrada não muda e o da aberta soma a fração nova')]
    public function testPesoPorFracao(): void
    {
        $a = $this->assembleia(['encerrada', 'aberta'], porFracao: true);
        $antes = $this->pautasLidas($a);

        $this->incluir($a, '201', fracao: '0,25');

        $depois = $this->pautasLidas($a);
        self::assertSame($antes[1]->pesoApto, $depois[1]->pesoApto);
        self::assertSame(bcadd($antes[2]->pesoApto, '0.25', 6), $depois[2]->pesoApto);
        $this->recusado(fn () => $this->incluir($a, '202'), 'fração');
    }

    #[TestDox('Prazo vencido que ninguém tinha lido: a inclusão encerra a pauta e ela não conta a unidade')]
    public function testPrazoVencidoEncerraAntes(): void
    {
        $a = $this->assembleia(['vencida', 'aberta']);

        $this->incluir($a, '201');

        $pauta = $this->pauta($a, 1);
        self::assertSame(EstadoDaPauta::Encerrada, $pauta->getEstado());
        self::assertSame(1, $pauta->getVersaoDaLista());
        self::assertSame(2, $this->pautasLidas($a)[1]->unidadesAptas);
        self::assertSame(3, $this->pautasLidas($a)[2]->unidadesAptas);
    }

    #[TestDox('A unidade incluída vota nas pautas não encerradas e não vê a encerrada na cédula')]
    public function testVotaNasNaoEncerradas(): void
    {
        $a = $this->assembleia(['encerrada', 'aberta', 'aguardando']);
        $token = $this->tokenDa($this->incluir($a, '201'));

        $cedula = static::getContainer()->get(MontarCedulaUseCase::class)->executar($token);
        self::assertNotNull($cedula);
        self::assertSame(['Pauta 2', 'Pauta 3'], array_map(static fn (PautaNaCedulaOutput $p): string => $p->titulo, $cedula->pautas));
        $this->votar($token, $this->pauta($a, 2));
        self::assertSame(1, $this->pautasLidas($a)[2]->votantes);
        $this->recusado(fn () => $this->votar($token, $this->pauta($a, 1)));
        $participacao = static::getContainer()->get(ObterParticipacaoDaPautaUseCase::class)->executar($token);
        self::assertIsArray($participacao);
        self::assertStringNotContainsString('"' . $this->pauta($a, 1)->getId() . '"', (string) json_encode($participacao));
    }

    #[TestDox('Duas inclusões com um encerramento no meio: cada pauta fica com a versão certa da lista')]
    public function testDuasInclusoes(): void
    {
        $a = $this->assembleia(['encerrada', 'aberta', 'aberta']);
        $primeira = $this->incluir($a, '201');
        $this->pauta($a, 2)->encerrar('Mesa', PautaDaAssembleia::MOTIVO_DA_MESA);
        $this->em->flush();
        $segunda = $this->incluir($a, '202');

        self::assertSame([2, 3], [$this->unidade($primeira)->getVersaoDaLista(), $this->unidade($segunda)->getVersaoDaLista()]);
        self::assertSame([1, 2, null], array_map(fn (int $o): ?int => $this->pauta($a, $o)->getVersaoDaLista(), [1, 2, 3]));
        self::assertSame([2, 3, 4], array_map(static fn (PautaNoPainel $p): int => $p->unidadesAptas, array_values($this->pautasLidas($a))));
        self::assertNotSame($this->unidade($primeira)->getInclusaoHash(), $this->unidade($segunda)->getInclusaoHash());
    }

    #[TestDox('Votos, contadores, links, lista da abertura e o hash dela não mudam; a trilha não leva dado pessoal')]
    public function testOQueJaExistiaNaoMuda(): void
    {
        $a = $this->assembleia(['aberta', 'aberta']);
        $this->votarDireto($a, 1, '101');
        $foto = fn (): array => [
            $this->linhas('SELECT * FROM voto.assembleia_unidade WHERE assembleia_id = ? AND versao_da_lista = 1 ORDER BY id', $a),
            $this->linhas('SELECT * FROM voto.assembleia_pauta WHERE assembleia_id = ? ORDER BY id', $a),
            $this->linhas('SELECT o.* FROM voto.assembleia_opcao o JOIN voto.assembleia_pauta p ON p.id = o.pauta_id WHERE p.assembleia_id = ? ORDER BY o.id', $a),
            $this->linhas('SELECT v.* FROM voto.assembleia_participacao v JOIN voto.assembleia_pauta p ON p.id = v.pauta_id WHERE p.assembleia_id = ? ORDER BY v.id', $a),
            $this->linhas('SELECT * FROM voto.assembleia WHERE id = ?', $a),
        ];
        $antes = $foto();

        $id = $this->incluir($a, '201', email: 'nova@exemplo.com');

        self::assertSame($antes, $foto());
        $nova = $this->unidade($id);
        self::assertSame(self::MOTIVO, $nova->getInclusaoMotivo());
        self::assertSame('Gestora de Teste', $nova->getIncluidaPorNome());
        self::assertSame(Assembleia::hashDasUnidades($this->relida($a)->getUnidades()->toArray()), $nova->getInclusaoHash());
        $trilha = $this->em->getConnection()->fetchAllAssociative('SELECT actor_user_id, changes FROM audit_log WHERE action = ? AND entity_id = ?', ['voto_inclu', (string) $a->getId()]);
        self::assertCount(1, $trilha);
        self::assertSame($this->administracao->getId(), $trilha[0]['actor_user_id']);
        $mudancas = json_decode((string) $trilha[0]['changes'], true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(['evento', 'assembleia_id', 'unidade_id', 'versao_da_lista', 'hash_da_lista'], array_keys($mudancas));
        self::assertSame([$id, 2], [$mudancas['unidade_id'], $mudancas['versao_da_lista']]);
    }

    #[TestDox('O selo de integridade só ganha as inclusões quando há inclusão')]
    public function testSelo(): void
    {
        $a = $this->assembleia(['aberta']);
        $selar = fn (): string => static::getContainer()->get(SeloDeIntegridadeDaAssembleia::class)
            ->selar($this->relida($a), static::getContainer()->get(ParticipacaoNaPautaRepository::class)->paraConferencia($this->relida($a)))->json;
        self::assertStringNotContainsString('inclusoes', $selar());

        $id = $this->incluir($a, '201');

        $json = json_decode($selar(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertCount(1, $json['inclusoes']);
        self::assertContains($this->unidade($id)->getInclusaoHash(), $json['inclusoes'][0]);
    }

    /** @param array<string, string> $campos */
    #[TestDox('Recusa: $_dataName, e nada é gravado')]
    #[DataProvider('recusas')]
    public function testRecusas(array $campos, string $trecho): void
    {
        $a = $this->assembleia(['encerrada', 'aberta']);
        $input = new IncluirParticipanteInput(...$campos + ['identificacao' => '201', 'motivo' => self::MOTIVO]);

        $this->recusado(fn () => $this->useCase()->executar($this->escritorio, (int) $a->getId(), $input, $this->administracao, 'Gestora de Teste'), $trecho);

        $this->em->clear();
        self::assertCount(2, $this->relida($a)->getUnidades());
        self::assertNull($this->pauta($a, 1)->getVersaoDaLista());
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function recusas(): iterable
    {
        yield 'motivo curto' => [['motivo' => ' abc '], 'Informe o motivo'];
        yield 'motivo longo' => [['motivo' => str_repeat('a', 501)], 'Informe o motivo'];
        yield 'unidade repetida' => [['identificacao' => ' 101 ', 'bloco' => 'a'], 'já está na lista'];
        yield 'situação que não vota' => [['situacao' => 'inadimplente'], 'apto a votar'];
        yield 'CPF inválido' => [['cpf' => '123'], 'CPF'];
        yield 'e-mail inválido' => [['email' => 'sem-arroba'], 'mail'];
        yield 'sem identificação' => [['identificacao' => ''], ''];
    }

    #[TestDox('Antes da abertura manda pela lista; depois de tudo encerrado ou arquivada, recusa')]
    public function testForaDoMomento(): void
    {
        $this->recusado(fn () => $this->incluir($this->assembleia(['aguardando'], travada: false), '201'), 'inclua pela lista');
        $this->recusado(fn () => $this->incluir($this->assembleia(['encerrada', 'vencida']), '201'), 'já terminou');
        $arquivada = $this->assembleia(['aberta']);
        $this->em->getConnection()->executeStatement('UPDATE voto.assembleia SET arquivada_em = now() WHERE id = ?', [$arquivada->getId()]);
        // A entidade em memória ainda diz "não arquivada": vale o que está no banco depois das travas.
        $this->recusado(fn () => $this->incluir($arquivada, '201'), 'já terminou');
    }

    #[TestDox('Só a Administração; de outro escritório é 404')]
    public function testQuemPode(): void
    {
        $a = $this->assembleia(['aberta']);
        $input = new IncluirParticipanteInput('201', motivo: self::MOTIVO);
        $master = UserFactory::createOne(['roles' => ['ROLE_SUPER_ADMIN']])->_real();
        self::assertGreaterThan(0, $this->useCase()->executar($this->escritorio, (int) $a->getId(), $input, $master, 'Master'));

        try {
            $this->useCase()->executar($this->escritorio, (int) $a->getId(), $input, $this->colega(), 'Colega');
            self::fail('colega com o módulo não inclui');
        } catch (InclusaoSoDaAdministracaoException) {
        }
        $alheia = AssembleiaFactory::new()->publicada()->create()->_real();
        $this->expectException(AssembleiaNaoEncontradaException::class);
        $this->useCase()->executar($this->escritorio, (int) $alheia->getId(), $input, $this->administracao, 'Gestora');
    }

    #[TestDox('Pauta restrita a um bloco: a unidade de outro bloco não entra no total dela nem na cédula')]
    public function testPautaComGrupos(): void
    {
        $a = $this->assembleia(['aberta', 'aberta'], gruposDaSegunda: ['B']);
        $antes = $this->pautasLidas($a);

        $token = $this->tokenDa($this->incluir($a, '201', bloco: 'C'));
        self::assertSame($antes[2]->unidadesAptas, $this->pautasLidas($a)[2]->unidadesAptas);
        self::assertCount(1, static::getContainer()->get(MontarCedulaUseCase::class)->executar($token)->pautas ?? []);

        $this->incluir($a, '202', bloco: 'b');
        self::assertSame($antes[2]->unidadesAptas + 1, $this->pautasLidas($a)[2]->unidadesAptas);
    }

    #[TestDox('Portal por nome e CPF: sem CPF recusa; com CPF inclui e o portal continua nesse modo')]
    public function testPortalPorCpf(): void
    {
        $a = $this->assembleia(['aberta']);
        foreach ($a->getUnidades() as $i => $unidade) {
            (new \ReflectionProperty($unidade, 'cpf'))->setValue($unidade, 0 === $i ? '52998224725' : '11144477735');
        }
        $this->em->flush();
        $unidades = static::getContainer()->get(UnidadeDaAssembleiaRepository::class);
        self::assertTrue($unidades->portalPedeCpf($a));

        $this->recusado(fn () => $this->incluir($a, '201'), 'Informe o CPF');
        $this->incluir($a, '201', cpf: '390.533.447-05');

        self::assertTrue($unidades->portalPedeCpf($this->relida($a)));
    }

    #[TestDox('Painel, relação da ata e documento de auditoria da encerrada não mostram a unidade nova')]
    public function testLeitoresDaEncerrada(): void
    {
        $a = $this->assembleia(['encerrada', 'aberta']);
        $this->votarDireto($a, 1, '101');
        $auditar = fn () => static::getContainer()->get(GerarDocumentoDeAuditoriaUseCase::class)->executar($this->escritorio, (int) $a->getId(), (int) $this->pauta($a, 1)->getId(), $this->administracao, 'Gestora');
        $painel = fn (int $ordem): array => array_map(static fn ($u): string => $u->identificacao, static::getContainer()->get(MontarPainelDeUnidadesUseCase::class)
            ->executar($this->escritorio, (int) $a->getId(), (int) $this->pauta($a, $ordem)->getId(), $this->administracao)->unidades);
        $ata = fn () => static::getContainer()->get(ObterAtaDaAssembleiaUseCase::class)->executar($this->escritorio, (int) $a->getId(), 'Gestora', ator: $this->administracao);
        $primeira = (int) $this->pauta($a, 1)->getId();
        [$antes, $painelAntes, $relacaoAntes] = [$auditar(), $painel(1), $ata()->relacao[$primeira]];

        // Mesma identificação em outro bloco: sem a versão, o bloco apareceria e o código BJA mudaria.
        $this->incluir($a, '101', bloco: 'Z');

        $depois = $auditar();
        self::assertSame([$antes->codigo, $antes->aptos], [$depois->codigo, $depois->aptos]);
        self::assertSame(['101', '102'], $painelAntes);
        self::assertSame($painelAntes, $painel(1), 'nem o jeito de escrever as unidades muda');
        self::assertSame(['A · 101', '102', 'Z · 101'], $painel(2));
        $ataDepois = $ata();
        self::assertEquals($relacaoAntes, $ataDepois->relacao[$primeira]);
        $inclusao = $ataDepois->inclusoes[0];
        self::assertSame(['Z · 101', self::MOTIVO, 2], [$inclusao->unidade, $inclusao->motivo, $inclusao->versao]);
        $semRelacao = static::getContainer()->get(ObterAtaDaAssembleiaUseCase::class)->executar($this->escritorio, (int) $a->getId(), 'Fila');
        self::assertCount(1, $semRelacao->inclusoes);
        self::assertNull($semRelacao->inclusoes[0]->unidade);
        self::assertNull($semRelacao->inclusoes[0]->motivo);
    }

    #[TestDox('Simulação reiniciada volta à versão 1 e a próxima abertura trava a lista inteira')]
    public function testReiniciarSimulacao(): void
    {
        $a = $this->assembleia(['encerrada', 'aberta'], simulacao: true);
        $id = $this->incluir($a, '201');
        $this->incluir($a, '202');
        $a = $this->relida($a);

        $a->reiniciarSimulacao(static fn (): array => [$s = bin2hex(random_bytes(16)), hash('sha256', $s)]);
        $this->em->flush();
        $this->em->clear();

        self::assertSame([], $this->relida($a)->inclusoesDepoisDaAbertura());
        self::assertNull($this->pauta($a, 1)->getVersaoDaLista());
        self::assertNull($this->unidade($id)->getInclusaoMotivo());
        $a = $this->relida($a);
        $a->publicar();
        $this->pauta($a, 1)->abrir('Mesa', 1, null);
        self::assertSame(Assembleia::hashDasUnidades($a->getUnidades()->toArray()), $a->getHashDaLista());
        self::assertCount(4, $a->getUnidades());
    }

    #[TestDox('O banco recusa duas unidades na mesma versão da lista')]
    public function testIndiceUnico(): void
    {
        $a = $this->assembleia(['aberta']);
        $this->incluir($a, '201');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->getConnection()->executeStatement("UPDATE voto.assembleia_unidade SET versao_da_lista = 2 WHERE assembleia_id = ? AND identificacao = '101'", [$a->getId()]);
    }

    #[TestDox('Corrida que chega ao índice único vira mensagem, nunca erro 500')]
    public function testCorridaViraMensagem(): void
    {
        $a = $this->assembleia(['aberta']);
        $transacao = new class () implements TransacaoDoVoto {
            public function executar(callable $trabalho): mixed
            {
                throw new UniqueConstraintViolationException(ErroDoPdo::new(new \PDOException('23505')), null);
            }

            public function gravar(): void
            {
            }
        };

        $this->recusado(fn () => $this->useCase($transacao)->executar($this->escritorio, (int) $a->getId(), new IncluirParticipanteInput('201', motivo: self::MOTIVO), $this->administracao, 'Gestora'), 'Outra pessoa incluiu');
    }

    /** O papel não lê `voto.liberacao` de propósito (é do Master), então a cédula inteira não roda com ele: aqui, as colunas. */
    #[TestDox('O papel do banco do Voto (voto_acesso) lê e grava as colunas novas, sem GRANT próprio')]
    public function testComOPapelDoBancoDoVoto(): void
    {
        $a = $this->assembleia(['encerrada', 'aberta']);
        $this->incluir($a, '201');
        $banco = $this->em->getConnection();
        PapelDoVotoNoBancoDeTeste::preparar($banco);
        $banco->executeStatement('SET ROLE voto_acesso');
        self::assertSame('voto_acesso', $banco->fetchOne('SELECT current_user'));

        $unidades = static::getContainer()->get(UnidadeDaAssembleiaRepository::class);
        self::assertSame(2, $unidades->versaoAtualDaLista($a));
        $colunas = ['incluida_em', 'incluida_por_nome', 'inclusao_motivo', 'inclusao_hash', 'versao_da_lista'];
        $gravar = implode(', ', array_map(static fn (string $c): string => $c . ' = ' . $c, $colunas));
        self::assertSame(3, $banco->executeStatement("UPDATE voto.assembleia_unidade SET {$gravar} WHERE assembleia_id = ?", [$a->getId()]));
        self::assertSame(2, $banco->executeStatement('UPDATE voto.assembleia_pauta SET versao_da_lista = versao_da_lista WHERE assembleia_id = ?', [$a->getId()]));

        $banco->executeStatement('RESET ROLE');
    }

    #[TestDox('Inclusão no meio do "enviar a todos": a rodada não muda, nem quando o link da unidade nova sai à parte')]
    public function testInclusaoNoMeioDoEnvio(): void
    {
        $a = $this->assembleia(['aberta']);
        foreach ($a->getUnidades() as $i => $unidade) {
            (new \ReflectionProperty($unidade, 'email'))->setValue($unidade, 'pessoa' . $i . '@exemplo.com');
        }
        static::getContainer()->get(HistoricoDoEnvioDeLinks::class)->solicitou((int) $this->escritorio->getId(), $a, $this->administracao, array_map(static fn (UnidadeDaAssembleia $u): int => (int) $u->getId(), $a->getUnidades()->getValues()));
        $a->getUnidades()->first()->registrarEnvioDoLink(new \DateTimeImmutable('+1 second'));
        $this->em->flush();
        $andamento = fn () => static::getContainer()->get(ObterAndamentoDoEnvioDeLinksUseCase::class)->executar($this->escritorio, (int) $a->getId());
        $antes = $andamento();

        $this->incluir($a, '201', email: 'nova@exemplo.com');

        $depois = $andamento();
        self::assertSame([2, 1], [$antes->total, $antes->enviados]);
        self::assertSame([$antes->total, $antes->enviados, $antes->falhas, $antes->restantes], [$depois->total, $depois->enviados, $depois->falhas, $depois->restantes]);
        self::assertSame($antes->faltam + 1, $depois->faltam);

        $nova = $this->em->getRepository(UnidadeDaAssembleia::class)->findOneBy(['assembleia' => $a, 'identificacao' => '201']);
        $envio = static::getContainer()->get(EnviarLinksPorEmailUseCase::class)->executar($this->escritorio, (int) $a->getId(), (int) $nova?->getId(), $this->administracao);

        $final = $andamento();
        self::assertSame(1, $envio->enviados, 'o link da unidade nova saiu');
        self::assertSame([2, 1, $antes->falhas, $antes->restantes], [$final->total, $final->enviados, $final->falhas, $final->restantes], 'o envio à parte não conta na rodada');
        self::assertSame($antes->faltam, $final->faltam);
    }

    /**
     * @param list<string> $estados         uma pauta por item: aguardando, aberta, suspensa, vencida (aberta com o prazo passado) ou encerrada
     * @param list<string> $gruposDaSegunda
     */
    private function assembleia(array $estados, bool $porFracao = false, bool $simulacao = false, bool $travada = true, array $gruposDaSegunda = []): Assembleia
    {
        $fabrica = AssembleiaFactory::new(['tenant' => $this->escritorio])->publicada();
        $fabrica = $porFracao ? $fabrica->porFracao() : $fabrica;
        $a = ($simulacao ? $fabrica->simulacao() : $fabrica)->create()->_real();
        foreach ($estados as $i => $estado) {
            $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $a, 'ordem' => $i + 1, 'titulo' => 'Pauta ' . ($i + 1)] + (1 === $i && [] !== $gruposDaSegunda ? ['grupos' => $gruposDaSegunda] : []))->comOpcoesPadrao();
            $criada = match ($estado) {
                'aguardando' => $pauta,
                'encerrada' => $pauta->encerrada(),
                'vencida' => $pauta->aberta(prazoAte: new \DateTimeImmutable('-1 minute')),
                default => $pauta->aberta(),
            };
            $criada = $criada->create()->_real();
            if ('suspensa' === $estado) {
                $criada->suspender('Pausa para esclarecimento', 'Mesa');
            }
        }
        foreach (['101', '102'] as $identificacao) {
            UnidadeDaAssembleiaFactory::createOne(['assembleia' => $a, 'identificacao' => $identificacao, 'bloco' => 'A', 'fracao' => '0.500000']);
        }
        $this->em->refresh($a);
        if ($travada) {
            $a->travarLista(new \DateTimeImmutable('-30 minutes'));
        }
        $this->em->flush();

        return $a;
    }

    private function incluir(Assembleia $a, string $identificacao, string $bloco = '', string $fracao = '', string $email = '', string $cpf = ''): int
    {
        return $this->useCase()->executar(
            $this->escritorio,
            (int) $a->getId(),
            new IncluirParticipanteInput($identificacao, bloco: $bloco, fracao: $fracao, responsavel: 'Pessoa Nova', email: $email, cpf: $cpf, motivo: self::MOTIVO),
            $this->administracao,
            'Gestora de Teste',
        );
    }

    private function useCase(?TransacaoDoVoto $transacao = null): IncluirParticipanteUseCase
    {
        $c = static::getContainer();
        if (null === $transacao) {
            return $c->get(IncluirParticipanteUseCase::class);
        }

        return new IncluirParticipanteUseCase(
            $c->get(AssembleiaRepository::class),
            $c->get(PautaDaAssembleiaRepository::class),
            $c->get(UnidadeDaAssembleiaRepository::class),
            $c->get(AcessoAAssembleia::class),
            $c->get(LeitorDaListaDeUnidades::class),
            $c->get(TokenDaUnidade::class),
            $c->get(SerializacaoDaConfiguracao::class),
            $transacao,
            new RegistrarAuditoriaDaInclusaoDeParticipanteUseCase($this->em),
            $c->get(ClockInterface::class),
            $c->get(TranslatorInterface::class),
        );
    }

    private function recusado(callable $acao, string $trecho = ''): void
    {
        try {
            $acao();
        } catch (OperacaoInvalidaNaAssembleiaException $recusa) {
            self::assertStringContainsString($trecho, $recusa->getMessage());

            return;
        }
        self::fail('Devia ser recusado: ' . $trecho);
    }

    private function relida(Assembleia $a): Assembleia
    {
        $relida = $this->em->find(Assembleia::class, $a->getId());
        self::assertInstanceOf(Assembleia::class, $relida);

        return $relida;
    }

    private function pauta(Assembleia $a, int $ordem): PautaDaAssembleia
    {
        return $this->em->getRepository(PautaDaAssembleia::class)->findOneBy(['assembleia' => $a->getId(), 'ordem' => $ordem]) ?? self::fail('pauta ' . $ordem);
    }

    private function unidade(int $id): UnidadeDaAssembleia
    {
        return $this->em->find(UnidadeDaAssembleia::class, $id) ?? self::fail('unidade ' . $id);
    }

    private function tokenDa(int $id): string
    {
        return UnidadeDaAssembleiaFactory::tokenDe($this->unidade($id));
    }

    /** @return array<int, PautaNoPainel> por ordem, como o painel e os resultados leem */
    private function pautasLidas(Assembleia $a): array
    {
        $lidas = static::getContainer()->get(ObterAssembleiaUseCase::class)->executar($this->escritorio, (int) $a->getId())->pautas;

        return array_combine(array_map(static fn (PautaNoPainel $p): int => $p->ordem, $lidas), $lidas);
    }

    private function votar(string $token, PautaDaAssembleia $pauta): void
    {
        static::getContainer()->get(RegistrarVotoUseCase::class)->executar(new RegistrarVotoInput($token, (int) $pauta->getId(), [(int) $pauta->getOpcoesDeVoto()[0]->getId()]));
    }

    /** Vota mesmo na pauta já encerrada do cenário: reabre por um instante e devolve o estado. */
    private function votarDireto(Assembleia $a, int $ordem, string $identificacao): void
    {
        $pauta = $this->pauta($a, $ordem);
        $estado = new \ReflectionProperty($pauta, 'estado');
        $era = $pauta->getEstado();
        $estado->setValue($pauta, EstadoDaPauta::Aberta);
        $this->em->flush();
        $this->votar(UnidadeDaAssembleiaFactory::tokenDe($this->unidadeDe($a, $identificacao)), $pauta);
        $estado->setValue($pauta, $era);
        $this->em->flush();
    }

    /** @return list<array<string, mixed>> */
    private function linhas(string $sql, Assembleia $a): array
    {
        return $this->em->getConnection()->fetchAllAssociative($sql, [$a->getId()]);
    }
}
