<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Tenant\Tenant;
use App\Tests\Whatsapp\Apoio\AvisoDaContaDaMeta;
use App\Tests\Whatsapp\Apoio\AvisoDaMeta;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Tests\Whatsapp\Falso\ClienteDaMetaFalso;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Enum\SituacaoDaConexao;
use App\Whatsapp\Message\ProcessarAvisoDaMeta;
use App\Whatsapp\MessageHandler\ProcessarAvisoDaMetaHandler;
use App\Whatsapp\Meta\DadosDoNumero;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\EventoRecebidoDoWhatsappRepository;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\UseCase\AtualizarSituacaoDoModeloUseCase;
use App\Whatsapp\UseCase\ReceberAvisoDaContaUseCase;
use App\Whatsapp\UseCase\ReceberAvisoDaMetaUseCase;
use App\Whatsapp\Webhook\LeitorDoAvisoDaMeta;
use App\Whatsapp\Webhook\LeitorDosAvisosDaConta;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Os avisos da conta gravam no escritório certo (spec whatsapp-api-oficial-1812, PR 4.1 e §11): corpos de exemplo da
 * Meta, sem chamar a Meta (o cliente é o falso).
 */
#[CoversClass(ReceberAvisoDaContaUseCase::class)]
#[CoversClass(ProcessarAvisoDaMetaHandler::class)]
final class ReceberAvisoDaContaTest extends KernelTestCase
{
    use CenarioDoWhatsapp;

    private EntityManagerInterface $em;
    private ClienteDaMetaFalso $meta;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->meta = new ClienteDaMetaFalso();
        $this->meta->numero = new DadosDoNumero('+55 61 3000-0000', 'Escritório', 'YELLOW', false);
    }

    #[TestDox('Limite do número: grava o nível, lê a qualidade na Meta e deixa os dois na trilha; o outro escritório não muda')]
    public function testLimiteEQualidade(): void
    {
        [$a, $conexaoA] = $this->escritorioConectado('PN-A', 'WABA-A');
        [, $conexaoB] = $this->escritorioConectado('PN-B', 'WABA-B');

        $this->processar(AvisoDaContaDaMeta::limiteDoNumero('WABA-A', 'TIER_2K'));

        $this->em->refresh($conexaoA);
        $this->em->refresh($conexaoB);
        self::assertSame(2000, $conexaoA->getLimiteDeDestinatarios());
        self::assertSame('YELLOW', $conexaoA->getQualidade());
        self::assertNull($conexaoB->getLimiteDeDestinatarios());
        self::assertSame(['limite_de_envio', 'qualidade_do_numero'], $this->acoesDaTrilha($a));
        self::assertSame([['lerNumero', 'PN-A']], $this->meta->chamadas);
    }

    #[TestDox('Limite do portfólio sem teto vira -1 e não lê o número; o mesmo limite de novo não repete a trilha')]
    public function testPortfolioSemTeto(): void
    {
        [$a, $conexao] = $this->escritorioConectado('PN-A', 'WABA-A');

        $this->processar(AvisoDaContaDaMeta::limiteDoPortfolio('WABA-A', 'TIER_UNLIMITED'));
        $this->processar(AvisoDaContaDaMeta::limiteDoPortfolio('WABA-A', 'TIER_UNLIMITED'));

        $this->em->refresh($conexao);
        self::assertSame(ConexaoWhatsapp::LIMITE_SEM_TETO, $conexao->getLimiteDeDestinatarios());
        self::assertSame(['limite_de_envio'], $this->acoesDaTrilha($a));
        self::assertSame([], $this->meta->chamadas);
    }

    #[TestDox('Falha ao ler a qualidade na Meta não impede gravar o limite')]
    public function testFalhaNaQualidade(): void
    {
        [, $conexao] = $this->escritorioConectado('PN-A', 'WABA-A');
        $this->meta->falha = new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'fora do ar');

        $this->processar(AvisoDaContaDaMeta::limiteDoNumero('WABA-A', 'TIER_10K'));

        $this->em->refresh($conexao);
        self::assertSame(10000, $conexao->getLimiteDeDestinatarios());
        self::assertNull($conexao->getQualidade());
    }

    #[TestDox('Conta travada suspende; reativada volta a conectada; apagada suspende')]
    public function testTravaEReativacao(): void
    {
        [$a, $conexao] = $this->escritorioConectado('PN-A', 'WABA-A');

        $this->processar(AvisoDaContaDaMeta::contaTravada('WABA-A'));
        $this->em->refresh($conexao);
        self::assertSame(SituacaoDaConexao::Suspensa, $conexao->getSituacao());

        $this->processar(AvisoDaContaDaMeta::contaTravada('WABA-A', 'REINSTATE', AvisoDaContaDaMeta::HORA + 60));
        $this->em->refresh($conexao);
        self::assertSame(SituacaoDaConexao::Conectada, $conexao->getSituacao());

        $this->processar(AvisoDaContaDaMeta::contaApagada('WABA-A', AvisoDaContaDaMeta::HORA + 120));
        $this->em->refresh($conexao);
        self::assertSame(SituacaoDaConexao::Suspensa, $conexao->getSituacao());
        self::assertSame(['conta_travada_pela_meta', 'conta_reativada_pela_meta', 'conta_travada_pela_meta'], $this->acoesDaTrilha($a));
    }

    #[TestDox('Aviso fora de ordem: a trava atrasada não derruba a reativação que já valeu (regra da M1)')]
    public function testTravaAtrasadaNaoDerrubaAReativacao(): void
    {
        [$a, $conexao] = $this->escritorioConectado('PN-A', 'WABA-A');

        $this->processar(AvisoDaContaDaMeta::contaTravada('WABA-A', 'DISABLE', AvisoDaContaDaMeta::HORA));
        $this->processar(AvisoDaContaDaMeta::contaTravada('WABA-A', 'REINSTATE', AvisoDaContaDaMeta::HORA + 120));
        $this->processar(AvisoDaContaDaMeta::contaTravada('WABA-A', 'DISABLE', AvisoDaContaDaMeta::HORA + 60));

        $this->em->refresh($conexao);
        self::assertSame(SituacaoDaConexao::Conectada, $conexao->getSituacao());
        self::assertEquals(new \DateTimeImmutable('@' . (AvisoDaContaDaMeta::HORA + 120)), $conexao->getSituacaoDaMetaEm());
        self::assertSame(['conta_travada_pela_meta', 'conta_reativada_pela_meta', 'aviso_da_meta'], $this->acoesDaTrilha($a), 'o atrasado só fica na trilha');
    }

    #[TestDox('O mesmo aviso reenviado pela Meta não grava duas vezes na trilha')]
    public function testReenvioNaoRepete(): void
    {
        [$a] = $this->escritorioConectado('PN-A', 'WABA-A');

        $this->processar(AvisoDaContaDaMeta::contaRestringida('WABA-A'));
        $this->processar(AvisoDaContaDaMeta::contaRestringida('WABA-A'));
        $this->processar(AvisoDaContaDaMeta::modeloRecusado('WABA-A'));
        $this->processar(AvisoDaContaDaMeta::modeloRecusado('WABA-A'));

        self::assertSame(['aviso_da_meta', 'modelo_na_meta'], $this->acoesDaTrilha($a));
    }

    #[TestDox('Conta suspensa pela Meta continua recebendo as mensagens do cliente')]
    public function testSuspensaContinuaRecebendo(): void
    {
        [$a] = $this->escritorioConectado('PN-A', 'WABA-A');
        $this->processar(AvisoDaContaDaMeta::contaTravada('WABA-A'));

        $this->processar(AvisoDaMeta::corpo([AvisoDaMeta::entrada('WABA-A', 'PN-A', [AvisoDaMeta::texto('wamid.SUSP1', '5561999998888', 'Chegou na suspensão')])]));

        $mensagens = $this->em->getRepository(MensagemDoWhatsapp::class)->findBy(['tenant' => $a]);
        self::assertSame(['Chegou na suspensão'], array_map(static fn (MensagemDoWhatsapp $m): ?string => $m->getTexto(), $mensagens));
    }

    #[TestDox('Restrição e violação só entram na trilha; país da conta é ignorado')]
    public function testSoNaTrilha(): void
    {
        [$a, $conexao] = $this->escritorioConectado('PN-A', 'WABA-A');

        $this->processar(AvisoDaContaDaMeta::contaRestringida('WABA-A'));
        $this->processar(AvisoDaContaDaMeta::violacao('WABA-A'));
        $this->processar(AvisoDaContaDaMeta::paisDaConta('WABA-A'));

        $this->em->refresh($conexao);
        self::assertSame(SituacaoDaConexao::Conectada, $conexao->getSituacao());
        $eventos = $this->trilhaDe($a);
        self::assertSame(['aviso_da_meta', 'aviso_da_meta'], array_map(static fn (EventoDaTrilhaDoWhatsapp $e): string => $e->getAcao(), $eventos));
        self::assertSame(['RESTRICTED_BIZ_INITIATED_MESSAGING', 'RESTRICTED_ADD_PHONE_NUMBER_ACTION'], $eventos[0]->getDados()['restricoes']);
        self::assertSame('ADULT', $eventos[1]->getDados()['violacao']);
    }

    #[TestDox('Situação, qualidade e categoria do modelo entram na trilha, sem texto do modelo')]
    public function testModelos(): void
    {
        [$a] = $this->escritorioConectado('PN-A', 'WABA-A');

        $this->processar(AvisoDaContaDaMeta::modeloRecusado('WABA-A'));
        $this->processar(AvisoDaContaDaMeta::qualidadeDoModelo('WABA-A'));
        $this->processar(AvisoDaContaDaMeta::categoriaDoModelo('WABA-A'));

        $dados = array_map(static fn (EventoDaTrilhaDoWhatsapp $e): array => $e->getDados(), $this->trilhaDe($a));
        self::assertSame(['situacao' => 'REJECTED', 'detalhe' => 'INVALID_FORMAT', 'modelo' => 'abandoned_cart', 'idioma' => 'en', 'modelo_na_meta' => '1689556908129835'], $dados[0]);
        self::assertSame('YELLOW', $dados[1]['qualidade']);
        self::assertSame('MARKETING', $dados[2]['categoria']);
        self::assertStringNotContainsString('parameters', json_encode($dados, \JSON_THROW_ON_ERROR));
    }

    #[TestDox('Conta desconhecida ou conexão desconectada pelo escritório: nada muda')]
    public function testSemConexaoAtiva(): void
    {
        [$a, $conexao] = $this->escritorioConectado('PN-A', 'WABA-A');
        $conexao->desconectar(null);
        $this->em->flush();

        $this->processar(AvisoDaContaDaMeta::limiteDoPortfolio('WABA-A', 2000));
        $this->processar(AvisoDaContaDaMeta::contaTravada('WABA-A', 'REINSTATE'));
        $this->processar(AvisoDaContaDaMeta::contaTravada('WABA-X'));

        $this->em->refresh($conexao);
        self::assertSame(SituacaoDaConexao::Desconectada, $conexao->getSituacao());
        self::assertNull($conexao->getLimiteDeDestinatarios());
        self::assertSame([], $this->acoesDaTrilha($a));
    }

    private function processar(string $corpo): void
    {
        $c = static::getContainer();
        $handler = new ProcessarAvisoDaMetaHandler(
            $c->get(LeitorDoAvisoDaMeta::class),
            $c->get(ReceberAvisoDaMetaUseCase::class),
            new LeitorDosAvisosDaConta(),
            new ReceberAvisoDaContaUseCase(
                $this->em,
                $c->get(ConexaoWhatsappRepository::class),
                $c->get(EventoRecebidoDoWhatsappRepository::class),
                $c->get(TrilhaDoWhatsapp::class),
                $this->meta,
                self::cofreDeTeste(),
                new NullLogger(),
                $c->get(ClockInterface::class),
            ),
            $c->get(AtualizarSituacaoDoModeloUseCase::class),
        );
        $handler(new ProcessarAvisoDaMeta($corpo));
    }

    /** @return list<EventoDaTrilhaDoWhatsapp> */
    private function trilhaDe(Tenant $tenant): array
    {
        return $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findBy(['tenant' => $tenant], ['id' => 'ASC']);
    }

    /** @return list<string> */
    private function acoesDaTrilha(Tenant $tenant): array
    {
        return array_map(static fn (EventoDaTrilhaDoWhatsapp $e): string => $e->getAcao(), $this->trilhaDe($tenant));
    }
}
