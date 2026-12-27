<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Shared\Telefone\TelefoneE164;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Whatsapp\DTO\DestinatarioDoAlertaOutput;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Entity\ModeloDeAlerta;
use App\Whatsapp\Enum\TipoDeConsentimento;
use App\Whatsapp\Exception\AlertaRecusado;
use App\Whatsapp\Service\PublicoDoAlerta;
use App\Whatsapp\UseCase\ExcluirModeloDeAlertaUseCase;
use App\Whatsapp\UseCase\ListarDestinatariosDoAlertaUseCase;
use App\Whatsapp\UseCase\ObterAlertaDoWhatsappUseCase;
use App\Whatsapp\UseCase\PreverAlertaUseCase;
use App\Whatsapp\UseCase\SalvarModeloDeAlertaUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Aba Alerta, PR 5.2 (docs/specs/whatsapp-api-oficial-1812.md): o público (elegíveis, fora por motivo, limite da
 * Meta), o texto padrão, a prévia e os modelos salvos (até 30, troca pelo nome, trilha). Tudo só do primário (§5).
 */
#[CoversClass(PublicoDoAlerta::class)]
#[CoversClass(ObterAlertaDoWhatsappUseCase::class)]
#[CoversClass(ListarDestinatariosDoAlertaUseCase::class)]
#[CoversClass(PreverAlertaUseCase::class)]
#[CoversClass(SalvarModeloDeAlertaUseCase::class)]
#[CoversClass(ExcluirModeloDeAlertaUseCase::class)]
final class AlertaDoWhatsappTest extends KernelTestCase
{
    use CenarioDoWhatsapp;
    use Factories;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    #[TestDox('público: todos os contatos menos bloqueado e descadastrado (B15); consentimento e falta de telefone não tiram (B14); por nome, limite inicial de 250')]
    public function testPublicoPorMotivo(): void
    {
        $tenant = TenantFactory::createOne()->_real();
        $this->contato($tenant, 'Zeca Lima', '5561999990001');
        $this->contato($tenant, 'Ângela Reis', '5561999990002');
        $this->contato($tenant, 'Bruno Bloqueado', '5561999990003')->bloquear(null, new \DateTimeImmutable());
        $this->contato($tenant, 'Dora Descadastrada', '5561999990004')->mudarConsentimento(TipoDeConsentimento::Retirado);
        $this->contato($tenant, 'Sem Número', null);
        $this->contato($tenant, 'Bia Concedeu', '5561999990005')->mudarConsentimento(TipoDeConsentimento::Concedido);
        $this->contato(TenantFactory::createOne()->_real(), 'De Outro Escritório', '5561999990009');
        $this->em->flush();

        $publico = static::getContainer()->get(PublicoDoAlerta::class)->doEscritorio($tenant);

        self::assertSame(['Ângela Reis', 'Bia Concedeu', 'Sem Número', 'Zeca Lima'], array_map(static fn (DestinatarioDoAlertaOutput $d): string => $d->nome, $publico->elegiveis));
        self::assertSame('(61) 99999-0002', $publico->elegiveis[0]->telefone);
        self::assertNull($publico->elegiveis[2]->telefone, 'só com o BSUID: recebe pelo identificador da Meta');
        self::assertSame(['bloqueado' => 1, 'descadastrado' => 1, 'acima_do_limite' => 0], $publico->fora);
        self::assertSame(250, $publico->limite);
        self::assertFalse($publico->limiteDaMeta);
        self::assertSame(['elegiveis' => 4, 'fora' => 2, 'foraPorMotivo' => $publico->fora, 'limite' => 250, 'limiteDaMeta' => false], $publico->resumoParaJson());
    }

    #[TestDox('público: o limite da Meta corta os excedentes (A7); -1 é sem teto')]
    public function testPublicoComLimiteDaMeta(): void
    {
        [$tenant, $conexao] = $this->escritorioConectado('pnid-alerta-' . uniqid(), 'waba-alerta-' . uniqid());
        foreach (['Ana', 'Beto', 'Caio'] as $i => $nome) {
            $this->contato($tenant, $nome, '556199999000' . $i);
        }
        $conexao->atualizarDaMeta(null, null, 2, false);
        $this->em->flush();
        $servico = static::getContainer()->get(PublicoDoAlerta::class);

        $publico = $servico->doEscritorio($tenant);
        self::assertSame(['Ana', 'Beto'], array_map(static fn (DestinatarioDoAlertaOutput $d): string => $d->nome, $publico->elegiveis));
        self::assertSame(1, $publico->fora['acima_do_limite']);
        self::assertSame(2, $publico->limite);
        self::assertTrue($publico->limiteDaMeta);

        $conexao->atualizarDaMeta(null, null, -1, false);
        $this->em->flush();
        $semTeto = $servico->doEscritorio($tenant);
        self::assertCount(3, $semTeto->elegiveis);
        self::assertNull($semTeto->limite);
    }

    #[TestDox('abrir a aba: texto padrão com o número conectado e o do golpista formatado, prévia e modelos')]
    public function testObter(): void
    {
        [$tenant] = $this->escritorioConectado('pnid-alerta-' . uniqid(), 'waba-alerta-' . uniqid());
        $primario = $this->usuario($tenant, true);
        $this->salvar()->executar($primario, $tenant, 'Golpe do PIX', 'Olá, {primeiro_nome}.');

        $alerta = $this->obter()->executar($primario, $tenant, '(61) 99999-0001');

        self::assertStringContainsString('• O nosso único WhatsApp é (61) 3000-0000.', $alerta->textoPadrao);
        self::assertStringContainsString('• O número (61) 99999-0001 foi identificado', $alerta->textoPadrao);
        self::assertStringContainsString('escritório ' . $tenant->getName() . ',', $alerta->textoPadrao);
        self::assertSame('(61) 99999-0001', $alerta->numeroDoGolpista);
        self::assertStringContainsString('Olá, Marcos. Golpistas', $alerta->previaDoPadrao);
        self::assertSame(['Golpe do PIX'], array_map(static fn ($m): string => $m->nome, $alerta->modelos));
        self::assertNull($alerta->modelos[0]->situacaoNaMeta);

        $semGolpista = $this->obter()->executar($primario, $tenant, '  ');
        self::assertNull($semGolpista->numeroDoGolpista);
        self::assertStringNotContainsString('foi identificado', $semGolpista->textoPadrao);
    }

    #[TestDox('número do golpista que não fecha: recusa com 422')]
    public function testNumeroInvalido(): void
    {
        $tenant = TenantFactory::createOne()->_real();
        $primario = $this->usuario($tenant, true);

        $this->expectRecusa('whatsapp.alerta.recusa.numero_invalido', 422, fn () => $this->obter()->executar($primario, $tenant, '123'));
    }

    #[TestDox('salvar: cria, troca o texto do de mesmo nome e registra na trilha só o nome')]
    public function testSalvarETrocar(): void
    {
        $tenant = TenantFactory::createOne()->_real();
        $primario = $this->usuario($tenant, true);

        $criado = $this->salvar()->executar($primario, $tenant, '  Golpe   do PIX ', "  Texto um\n ")->modelo;
        $trocado = $this->salvar()->executar($primario, $tenant, 'Golpe do PIX', 'Texto dois')->modelo;

        self::assertSame('Golpe do PIX', $criado->nome);
        self::assertSame('Texto um', $criado->texto);
        self::assertSame($criado->id, $trocado->id);
        $modelos = $this->em->getRepository(ModeloDeAlerta::class)->findBy(['tenant' => $tenant]);
        self::assertCount(1, $modelos);
        self::assertSame('Texto dois', $modelos[0]->getTexto());
        self::assertSame($primario->getId(), $modelos[0]->getCriadoPor()?->getId());

        $eventos = $this->eventos($tenant);
        self::assertSame(['modelo_de_alerta_salvo', 'modelo_de_alerta_salvo'], array_map(static fn (EventoDaTrilhaDoWhatsapp $e): string => $e->getAcao(), $eventos));
        self::assertSame(['modelo_id' => $criado->id, 'nome' => 'Golpe do PIX', 'substituido' => true], $eventos[1]->getDados());
        self::assertStringNotContainsString('Texto', (string) json_encode(array_map(static fn (EventoDaTrilhaDoWhatsapp $e): array => $e->getDados(), $eventos)));
    }

    #[TestDox('salvar: nome e texto vazios ou longos são recusados')]
    public function testValidacoes(): void
    {
        $tenant = TenantFactory::createOne()->_real();
        $primario = $this->usuario($tenant, true);

        $this->expectRecusa('whatsapp.alerta.recusa.nome_vazio', 422, fn () => $this->salvar()->executar($primario, $tenant, '   ', 'Texto'));
        $this->expectRecusa('whatsapp.alerta.recusa.nome_longo', 422, fn () => $this->salvar()->executar($primario, $tenant, str_repeat('n', 81), 'Texto'));
        $this->expectRecusa('whatsapp.alerta.recusa.texto_vazio', 422, fn () => $this->salvar()->executar($primario, $tenant, 'Nome', " \n "));
        $this->expectRecusa('whatsapp.alerta.recusa.texto_longo', 422, fn () => $this->salvar()->executar($primario, $tenant, 'Nome', str_repeat('t', 1025)));
        $this->salvar()->executar($primario, $tenant, str_repeat('n', 80), str_repeat('t', 1024));
        self::assertCount(1, $this->em->getRepository(ModeloDeAlerta::class)->findBy(['tenant' => $tenant]));
    }

    #[TestDox('com 30 salvos, o novo entra e o mais antigo sai (desenho), com o nome dele na resposta e na trilha; trocar o texto de um existente não tira ninguém')]
    public function testLimiteDeTrintaModelos(): void
    {
        $tenant = TenantFactory::createOne()->_real();
        $primario = $this->usuario($tenant, true);
        for ($i = 1; $i <= 30; ++$i) {
            $this->em->persist(new ModeloDeAlerta($tenant, 'Modelo ' . $i, 'Texto', $primario, new \DateTimeImmutable()));
            $this->em->flush();
        }

        $trocado = $this->salvar()->executar($primario, $tenant, 'Modelo 1', 'Texto novo');
        self::assertNull($trocado->maisAntigoSubstituido);

        $novo = $this->salvar()->executar($primario, $tenant, 'Modelo 31', 'Texto');
        self::assertSame('Modelo 1', $novo->maisAntigoSubstituido, 'trocar o texto não muda a vez do mais antigo');

        $nomes = array_map(static fn ($m): string => $m->nome, $this->obter()->executar($primario, $tenant)->modelos);
        self::assertCount(30, $nomes);
        self::assertSame('Modelo 31', $nomes[0]);
        self::assertNotContains('Modelo 1', $nomes);
        $removido = array_values(array_filter($this->eventos($tenant), static fn (EventoDaTrilhaDoWhatsapp $e): bool => 'modelo_de_alerta_removido' === $e->getAcao()));
        self::assertCount(1, $removido);
        self::assertSame('Modelo 1', $removido[0]->getDados()['nome']);
        self::assertSame('limite', $removido[0]->getDados()['motivo']);
    }

    #[TestDox('excluir: só modelo do escritório; o de outro dá "não encontrado" e continua lá')]
    public function testExcluir(): void
    {
        $tenant = TenantFactory::createOne()->_real();
        $outro = TenantFactory::createOne()->_real();
        $primario = $this->usuario($tenant, true);
        $doOutro = $this->salvar()->executar($this->usuario($outro, true), $outro, 'Do outro', 'Texto')->modelo;
        $meu = $this->salvar()->executar($primario, $tenant, 'Meu', 'Texto')->modelo;

        $this->expectRecusa('whatsapp.alerta.recusa.modelo_nao_encontrado', 404, fn () => $this->excluir()->executar($primario, $tenant, $doOutro->id));
        $this->excluir()->executar($primario, $tenant, $meu->id);

        $this->em->clear();
        self::assertNull($this->em->find(ModeloDeAlerta::class, $meu->id));
        self::assertNotNull($this->em->find(ModeloDeAlerta::class, $doOutro->id));
        $ultimo = $this->eventos($this->em->find(Tenant::class, $tenant->getId()));
        self::assertSame('modelo_de_alerta_removido', end($ultimo)->getAcao());
        self::assertSame(['modelo_id' => $meu->id, 'nome' => 'Meu'], end($ultimo)->getDados());
    }

    #[TestDox('quem não é o primário não usa nenhuma parte da aba (§5)')]
    public function testSoOPrimario(): void
    {
        $tenant = TenantFactory::createOne()->_real();
        $colaborador = $this->usuario($tenant, false);
        $modelo = $this->salvar()->executar($this->usuario($tenant, true), $tenant, 'Modelo', 'Texto')->modelo;
        $prever = static::getContainer()->get(PreverAlertaUseCase::class);
        $listar = static::getContainer()->get(ListarDestinatariosDoAlertaUseCase::class);

        foreach ([
            fn () => $this->obter()->executar($colaborador, $tenant),
            fn () => $listar->executar($colaborador, $tenant),
            fn () => $prever->executar($colaborador, $tenant, 'Texto'),
            fn () => $this->salvar()->executar($colaborador, $tenant, 'Outro', 'Texto'),
            fn () => $this->excluir()->executar($colaborador, $tenant, $modelo->id),
        ] as $acao) {
            $this->expectRecusa('whatsapp.alerta.recusa.so_primario', 403, $acao);
        }
        self::assertCount(1, $this->em->getRepository(ModeloDeAlerta::class)->findBy(['tenant' => $tenant]));
    }

    private function expectRecusa(string $chave, int $status, callable $acao): void
    {
        try {
            $acao();
            self::fail('esperava a recusa ' . $chave);
        } catch (AlertaRecusado $e) {
            self::assertSame($chave, $e->getMessage());
            self::assertSame($status, $e->getCode());
        }
    }

    private function contato(Tenant $tenant, string $nome, ?string $digitos): ContatoDoWhatsapp
    {
        $telefone = null === $digitos ? null : TelefoneE164::deDigitos($digitos);
        $contato = new ContatoDoWhatsapp($tenant, $telefone, null === $digitos ? 'bsuid-' . uniqid() : null, new \DateTimeImmutable());
        $contato->atualizarDoWhatsapp($nome, $telefone, null === $digitos ? 'bsuid-' . uniqid() : null);
        $this->em->persist($contato);
        $this->em->flush();

        return $contato;
    }

    private function usuario(Tenant $tenant, bool $primario): User
    {
        $user = UserFactory::createOne(['fullName' => 'Usuário do alerta', 'roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($tenant)->setName('Perfil do alerta ' . uniqid())->setIsSystem($primario);
        $this->em->persist($papel);
        $this->em->persist((new UserTenant($user, $tenant))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }

    /** @return list<EventoDaTrilhaDoWhatsapp> */
    private function eventos(Tenant $tenant): array
    {
        return array_values($this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findBy(['tenant' => $tenant->getId()], ['id' => 'ASC']));
    }

    private function obter(): ObterAlertaDoWhatsappUseCase
    {
        return static::getContainer()->get(ObterAlertaDoWhatsappUseCase::class);
    }

    private function salvar(): SalvarModeloDeAlertaUseCase
    {
        return static::getContainer()->get(SalvarModeloDeAlertaUseCase::class);
    }

    private function excluir(): ExcluirModeloDeAlertaUseCase
    {
        return static::getContainer()->get(ExcluirModeloDeAlertaUseCase::class);
    }
}
