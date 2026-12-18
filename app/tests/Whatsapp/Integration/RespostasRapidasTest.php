<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Tenant\Tenant;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Whatsapp\Apoio\AtendimentoDeTeste;
use App\Whatsapp\DTO\RespostaRapidaOutput;
use App\Whatsapp\Entity\RespostaRapidaDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\DadoInvalidoNoWhatsappException;
use App\Whatsapp\Exception\ItemNaoEncontradoNoWhatsapp;
use App\Whatsapp\Exception\SoOPrimarioEditaException;
use App\Whatsapp\Repository\RespostaRapidaDoWhatsappRepository;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\RespostasRapidasPadrao;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\UseCase\CriarRespostaRapidaUseCase;
use App\Whatsapp\UseCase\EditarRespostaRapidaUseCase;
use App\Whatsapp\UseCase\ExcluirRespostaRapidaUseCase;
use App\Whatsapp\UseCase\ListarRespostasRapidasUseCase;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Respostas rápidas (PR 2.3, spec whatsapp-api-oficial-1812 §4.3 e B9): todos listam; só o primário cria, edita e
 * exclui; o atalho é único no escritório; a trilha guarda id e atalho, nunca o texto.
 */
#[CoversClass(CriarRespostaRapidaUseCase::class)]
#[CoversClass(EditarRespostaRapidaUseCase::class)]
#[CoversClass(ExcluirRespostaRapidaUseCase::class)]
#[CoversClass(ListarRespostasRapidasUseCase::class)]
#[CoversClass(RespostaRapidaDoWhatsappRepository::class)]
#[CoversClass(RespostasRapidasPadrao::class)]
#[CoversClass(SoOPrimarioEditaException::class)]
final class RespostasRapidasTest extends KernelTestCase
{
    use AtendimentoDeTeste;
    use Factories;

    private EntityManagerInterface $em;
    private Tenant $tenant;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = $this->emDoAtendimento();
        $this->tenant = TenantFactory::createOne()->_real();
    }

    #[TestDox('As cinco padrão do desenho, na ordem; a /bemvindo usa {escritorio} no lugar da razão social')]
    public function testPadrao(): void
    {
        static::getContainer()->get(RespostasRapidasPadrao::class)->semear($this->tenant);
        $this->em->flush();

        $lista = $this->listar();

        self::assertSame(['/documentos', '/recebido', '/andamento', '/reuniao', '/bemvindo'], array_map(static fn (RespostaRapidaOutput $r): string => $r->atalho, $lista));
        self::assertSame('Olá! Aqui é do escritório {escritorio}. Recebemos o seu contato e já estamos verificando. Em que posso ajudar?', $lista[4]->texto);
    }

    #[TestDox('Primário cria, edita e exclui; a trilha de configuração guarda id e atalho, sem o texto')]
    public function testPrimarioEdita(): void
    {
        $primario = $this->pessoa($this->tenant, 'primario');

        $criada = $this->criar()->executar($primario, $this->tenant, '/prazo', 'Prazo', 'O prazo vence amanhã.');
        $editada = $this->editar()->executar($primario, $this->tenant, $criada->id, '/prazo-final', 'Prazo final', 'O prazo vence hoje.');

        self::assertSame('/prazo-final', $editada->atalho);
        self::assertSame('O prazo vence hoje.', $editada->texto);
        $evento = $this->eventosDaTrilha($this->tenant, 'resposta_rapida_editada')[0];
        self::assertSame(CategoriaDaTrilha::Configuracao, $evento->getCategoria());
        self::assertEquals(['resposta_id' => $criada->id, 'atalho' => '/prazo-final'], $evento->getDados());
        self::assertCount(1, $this->eventosDaTrilha($this->tenant, 'resposta_rapida_criada'));

        $this->excluir()->executar($primario, $this->tenant, $criada->id);

        self::assertSame([], $this->listar());
        self::assertEquals(['resposta_id' => $criada->id, 'atalho' => '/prazo-final'], $this->eventosDaTrilha($this->tenant, 'resposta_rapida_excluida')[0]->getDados());
    }

    #[TestDox('Colaborador lista, mas não cria, não edita nem exclui (B9)')]
    public function testColaboradorSoUsa(): void
    {
        $primario = $this->pessoa($this->tenant, 'primario');
        $colaborador = $this->pessoa($this->tenant, 'colaborador');
        $resposta = $this->criar()->executar($primario, $this->tenant, '/oi', 'Oi', 'Olá!');

        $tentativas = [
            fn () => $this->criar()->executar($colaborador, $this->tenant, '/novo', 'Novo', 'Texto'),
            fn () => $this->editar()->executar($colaborador, $this->tenant, $resposta->id, '/oi', 'Oi', 'Mudou'),
            fn () => $this->excluir()->executar($colaborador, $this->tenant, $resposta->id),
        ];
        foreach ($tentativas as $tentativa) {
            try {
                $tentativa();
                self::fail('Só o primário edita.');
            } catch (SoOPrimarioEditaException) {
            }
        }
        self::assertCount(1, $this->listar());
        self::assertSame('Olá!', $this->listar()[0]->texto);
    }

    #[TestDox('Atalho repetido no escritório é recusado (criar e editar); em outro escritório, pode')]
    public function testAtalhoUnico(): void
    {
        $primario = $this->pessoa($this->tenant, 'primario');
        $this->criar()->executar($primario, $this->tenant, '/oi', 'Oi', 'Olá!');
        $outra = $this->criar()->executar($primario, $this->tenant, '/tchau', 'Tchau', 'Até logo.');

        foreach ([
            fn () => $this->criar()->executar($primario, $this->tenant, ' /OI ', 'Oi de novo', 'Olá de novo!'),
            fn () => $this->editar()->executar($primario, $this->tenant, $outra->id, '/oi', 'Tchau', 'Até logo.'),
        ] as $tentativa) {
            try {
                $tentativa();
                self::fail('O atalho é único no escritório.');
            } catch (DadoInvalidoNoWhatsappException $e) {
                self::assertSame('whatsapp.recusa.resposta_atalho_repetido', $e->getMessage());
            }
        }

        $mesma = $this->editar()->executar($primario, $this->tenant, $outra->id, '/tchau', 'Despedida', 'Até logo.');
        self::assertSame('Despedida', $mesma->titulo, 'manter o próprio atalho não é repetir');

        $outro = TenantFactory::createOne()->_real();
        self::assertSame('/oi', $this->criar()->executar($this->pessoa($outro, 'primario'), $outro, '/oi', 'Oi', 'Olá!')->atalho);
    }

    #[TestDox('Criar o mesmo atalho ao mesmo tempo: quem perde no índice único recebe a recusa de atalho repetido, não erro 500')]
    public function testCriarAtalhoAoMesmoTempo(): void
    {
        $primario = $this->pessoa($this->tenant, 'primario');
        $conexao = $this->em->getConnection();
        $tenantId = $this->tenant->getId();
        // A outra tela gravou "/prazo" depois que esta consultou o atalho: a consulta não viu e o índice recusa a gravação.
        $conexao->executeStatement("INSERT INTO whatsapp_resposta_rapida (tenant_id, atalho, titulo, texto, atualizada_em) VALUES (?, '/prazo', 'Prazo', 'Texto', NOW())", [$tenantId]);
        $consultaAtrasada = new class (static::getContainer()->get(ManagerRegistry::class)) extends RespostaRapidaDoWhatsappRepository {
            public function atalhoEmUso(Tenant $tenant, string $atalho, ?RespostaRapidaDoWhatsapp $exceto = null): bool
            {
                return false;
            }
        };
        $container = static::getContainer();
        $criar = new CriarRespostaRapidaUseCase($this->em, $consultaAtrasada, $container->get(PrimarioDoWhatsapp::class), $container->get(TrilhaDoWhatsapp::class), $container->get(PapelNaTrilha::class), $container->get(ClockInterface::class));

        try {
            $criar->executar($primario, $this->tenant, '/prazo', 'Prazo de novo', 'Outro texto');
            self::fail('O segundo atalho igual é recusado.');
        } catch (DadoInvalidoNoWhatsappException $e) {
            self::assertSame('whatsapp.recusa.resposta_atalho_repetido', $e->getMessage());
            self::assertInstanceOf(UniqueConstraintViolationException::class, $e->getPrevious());
        }
        self::assertSame(1, (int) $conexao->fetchOne('SELECT COUNT(*) FROM whatsapp_resposta_rapida WHERE tenant_id = ?', [$tenantId]));
        self::assertSame(0, (int) $conexao->fetchOne("SELECT COUNT(*) FROM whatsapp_trilha WHERE tenant_id = ? AND acao = 'resposta_rapida_criada'", [$tenantId]), 'a trilha não registra o que não foi gravado');
    }

    #[TestDox('Resposta de outro escritório: não encontrada para editar nem excluir')]
    public function testOutroEscritorio(): void
    {
        $outro = TenantFactory::createOne()->_real();
        $deLa = $this->criar()->executar($this->pessoa($outro, 'primario'), $outro, '/oi', 'Oi', 'Olá!');
        $primario = $this->pessoa($this->tenant, 'primario');

        foreach ([
            fn () => $this->editar()->executar($primario, $this->tenant, $deLa->id, '/oi', 'Oi', 'Invadido'),
            fn () => $this->excluir()->executar($primario, $this->tenant, $deLa->id),
        ] as $tentativa) {
            try {
                $tentativa();
                self::fail('A resposta de outro escritório não existe aqui.');
            } catch (ItemNaoEncontradoNoWhatsapp) {
            }
        }
        $this->em->clear();
        self::assertSame('Olá!', $this->em->find(RespostaRapidaDoWhatsapp::class, $deLa->id)?->getTexto());
    }

    /** @return list<RespostaRapidaOutput> */
    private function listar(): array
    {
        return static::getContainer()->get(ListarRespostasRapidasUseCase::class)->executar($this->tenant);
    }

    private function criar(): CriarRespostaRapidaUseCase
    {
        return static::getContainer()->get(CriarRespostaRapidaUseCase::class);
    }

    private function editar(): EditarRespostaRapidaUseCase
    {
        return static::getContainer()->get(EditarRespostaRapidaUseCase::class);
    }

    private function excluir(): ExcluirRespostaRapidaUseCase
    {
        return static::getContainer()->get(ExcluirRespostaRapidaUseCase::class);
    }
}
