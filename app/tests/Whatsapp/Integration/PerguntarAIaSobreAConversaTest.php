<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Inteligencia\Contexto\MontadorDeContextoDoPush;
use App\Inteligencia\DTO\ConversaDoWhatsappParaAIa;
use App\Inteligencia\Entity\AnaliseDeInteligencia;
use App\Inteligencia\Entity\ConfiguracaoDeInteligencia;
use App\Inteligencia\Enum\StatusDaAnalise;
use App\Inteligencia\Enum\TipoDeAnalise;
use App\Inteligencia\Enum\VersaoDoAceiteDaIa;
use App\Inteligencia\Exception\AceiteDesatualizadoException;
use App\Inteligencia\Exception\PerguntaEmAndamentoException;
use App\Inteligencia\Exception\PerguntaInvalidaException;
use App\Inteligencia\Exception\PerguntaSobreConversaFalhouException;
use App\Inteligencia\Prompt\PromptDaConversaDoWhatsapp;
use App\Inteligencia\Repository\AnaliseDeInteligenciaRepository;
use App\Inteligencia\Repository\ConfiguracaoDeInteligenciaRepository;
use App\Inteligencia\Service\DisponibilidadeDeInteligencia;
use App\Inteligencia\Service\InterpretadorDeRespostaDoChat;
use App\Inteligencia\Service\TravaPostgresDaConversa;
use App\Inteligencia\UseCase\PerguntarSobreConversaDoWhatsappUseCase;
use App\Master\Entity\RecursoEstado;
use App\Master\Service\RecursosDoSistema;
use App\Master\Service\RegraDosMasters;
use App\Pasta\Service\AcessoAPasta;
use App\Repository\UserTenantRepository;
use App\Service\PermissionChecker;
use App\Shared\Telefone\TelefoneE164;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Inteligencia\Support\CriaFixturesInteligenciaTrait;
use App\Tests\Inteligencia\Support\ProvedorFalso;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Exception\ConversaComSegredoDeJustica;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\WhatsappForaDoAlcance;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\ConversaParaAIa;
use App\Whatsapp\Service\MasterNaoLeConversas;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\PortaoDasConversasParaAIa;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use App\Whatsapp\UseCase\PerguntarAIaSobreAConversaUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\NativeClock;
use Zenstruck\Foundry\Test\Factories;

/**
 * "Perguntar ao Claude" na conversa do WhatsApp (PR 2.7, spec whatsapp-api-oficial-1812, B12): a cadeia da IA que já
 * existe, com as travas do WhatsApp sem passe de Master (B5), a visibilidade da B4, o aceite novo, o segredo de justiça e
 * só o que pode sair da conversa (sem notas internas, sem anexos, sem telefone).
 */
#[CoversClass(PerguntarAIaSobreAConversaUseCase::class)]
#[CoversClass(PerguntarSobreConversaDoWhatsappUseCase::class)]
#[CoversClass(PortaoDasConversasParaAIa::class)]
#[CoversClass(ConversaParaAIa::class)]
#[CoversClass(PromptDaConversaDoWhatsapp::class)]
#[CoversClass(ConversaDoWhatsappParaAIa::class)]
final class PerguntarAIaSobreAConversaTest extends KernelTestCase
{
    use CenarioDoWhatsapp;
    use CriaFixturesInteligenciaTrait;
    use Factories;

    private const RESPOSTA = '{"resposta":"Maria pediu a segunda via do boleto.","pontos":[{"tipo":"providencia","texto":"Enviar o boleto"}]}';

    private EntityManagerInterface $em;
    private Tenant $tenant;
    private User $primario;
    private ConversaDoWhatsapp $conversa;
    private ConfiguracaoDeInteligencia $ia;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        [$this->tenant] = $this->escritorioConectado('PN-IA', 'WABA-IA');
        $this->primario = $this->usuario(primario: true);
        $this->liberarOWhatsapp();
        $this->ia = $this->ligarIaNoTenant($this->tenant, $this->primario);
        $this->conversa = $this->conversaComMaria();
        $this->provedor()->limpar();
    }

    #[TestDox('Primário pergunta: a resposta volta, a análise fica concluída com só ids e contagens, e a trilha registra sem texto')]
    public function testPerguntaRespondida(): void
    {
        $this->provedor()->responderCom(self::RESPOSTA);

        $resposta = $this->perguntar()->executar($this->primario, $this->tenant, (int) $this->conversa->getId(), '  O que ela pediu?  ');

        self::assertSame('Maria pediu a segunda via do boleto.', $resposta->resposta);
        self::assertSame([['tipo' => 'providencia', 'texto' => 'Enviar o boleto']], $resposta->pontos);
        self::assertSame(3, $resposta->mensagensLidas, 'recebida, enviada e a imagem; a nota e a apagada ficam de fora');

        $analise = $this->em->find(AnaliseDeInteligencia::class, $resposta->analiseId);
        self::assertInstanceOf(AnaliseDeInteligencia::class, $analise);
        self::assertSame(TipoDeAnalise::PerguntaDoWhatsapp, $analise->getTipo());
        self::assertSame(AnaliseDeInteligencia::ALVO_CONVERSA_WHATSAPP, $analise->getAlvoTipo());
        self::assertSame($this->conversa->getId(), $analise->getAlvoId());
        self::assertSame(StatusDaAnalise::Concluida, $analise->getStatus());
        self::assertSame(['conversaId' => $this->conversa->getId(), 'mensagens' => 3], $analise->getContextoResumo());
        self::assertSame(PromptDaConversaDoWhatsapp::VERSAO, $analise->getVersaoDoPrompt());
        self::assertTrue($analise->ehParticular());

        $evento = $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findOneBy(['acao' => PerguntarAIaSobreAConversaUseCase::ACAO_NA_TRILHA, 'tenant' => $this->tenant]);
        self::assertSame(CategoriaDaTrilha::Geral, $evento?->getCategoria());
        self::assertSame(['analise_id' => $resposta->analiseId, 'mensagens' => 3], $evento?->getDados());
    }

    #[TestDox('O que vai ao provedor: primeiro nome, recebidas e enviadas, anexo só como rótulo; nunca a nota, a apagada nem o telefone')]
    public function testOQueSaiParaOProvedor(): void
    {
        $this->provedor()->responderCom(self::RESPOSTA);

        $this->perguntar()->executar($this->primario, $this->tenant, (int) $this->conversa->getId(), 'Resuma');

        $texto = (string) $this->provedor()->ultimoPedido()?->textoDoUsuario();
        self::assertStringContainsString("<contato>\nMaria\n</contato>", $texto);
        self::assertStringContainsString('Contato: Preciso da segunda via', $texto);
        self::assertStringContainsString('Escritório: Claro, já envio', $texto);
        self::assertStringContainsString('Contato: [imagem] foto do boleto', $texto);
        self::assertStringContainsString("<pergunta>\nResuma\n</pergunta>", $texto);
        self::assertStringNotContainsString('Silva', $texto, 'do contato, só o primeiro nome');
        self::assertStringNotContainsString('nota da equipe', $texto, 'nota interna não sai');
        self::assertStringNotContainsString('mensagem apagada', $texto, 'mensagem apagada não sai');
        self::assertStringNotContainsString('99999', $texto, 'o telefone não sai');
    }

    #[TestDox('Com a máscara do escritório ligada, o CPF escrito na conversa vai mascarado')]
    public function testMascaraOCpfDaConversa(): void
    {
        $this->mensagem(MensagemDoWhatsapp::recebida($this->conversa, $this->conversa->getAtendimentoAtual(), 'wamid.cpf', TipoDeMensagem::Texto, 'Meu CPF é 529.982.247-25', new \DateTimeImmutable('-1 minute'), new \DateTimeImmutable()));
        $this->provedor()->responderCom(self::RESPOSTA);

        $this->perguntar()->executar($this->primario, $this->tenant, (int) $this->conversa->getId(), 'Qual o CPF?');

        self::assertStringNotContainsString('529.982.247-25', (string) $this->provedor()->ultimoPedido()?->textoDoUsuario());
    }

    #[TestDox('Colaborador que não vê a conversa (B4) recebe "não encontrada" e o provedor não é chamado')]
    public function testColaboradorQueNaoVe(): void
    {
        $colaborador = $this->criarUsuarioComPermissoes($this->tenant, ['modules.whatsapp.view', 'modules.inteligencia.view'], 'wa');
        $this->conversa->assumirSeLivre($this->usuario(primario: false), new \DateTimeImmutable());
        $this->em->flush();

        $this->esperarRecusa(ConversaNaoEncontrada::class, $colaborador);
    }

    #[TestDox('Colaborador com as duas permissões, na conversa sem responsável, pergunta')]
    public function testColaboradorQueVe(): void
    {
        $colaborador = $this->criarUsuarioComPermissoes($this->tenant, ['modules.whatsapp.view', 'modules.inteligencia.view'], 'wa');
        $this->provedor()->responderCom(self::RESPOSTA);

        $resposta = $this->perguntar()->executar($colaborador, $this->tenant, (int) $this->conversa->getId(), 'Resuma');

        self::assertSame('Maria pediu a segunda via do boleto.', $resposta->resposta);
    }

    #[TestDox('Sem modules.whatsapp.view, a IA não lê a conversa')]
    public function testSemOModuloDoWhatsapp(): void
    {
        $semWhatsapp = $this->criarUsuarioComPermissoes($this->tenant, ['modules.inteligencia.view'], 'ia');

        $this->esperarRecusa(WhatsappForaDoAlcance::class, $semWhatsapp);
    }

    #[TestDox('O Master sem vínculo com o escritório não usa a IA nas conversas (B5)')]
    public function testMasterDeForaRecusado(): void
    {
        $master = UserFactory::createOne(['roles' => [RegraDosMasters::PAPEL_MASTER]])->_real();

        $this->esperarRecusa(WhatsappForaDoAlcance::class, $master);
    }

    #[TestDox('Escritório não liberado pelo Master: recusado, mesmo para o primário')]
    public function testEscritorioNaoLiberado(): void
    {
        $this->em->getRepository(ConfiguracaoDoWhatsapp::class)->findOneBy(['tenant' => $this->tenant])?->bloquearPeloMaster();
        $this->em->flush();

        $this->esperarRecusa(WhatsappForaDoAlcance::class, $this->primario);
    }

    #[TestDox('Chave "whatsapp" do Master desligada: recusado')]
    public function testChaveDoWhatsappDesligada(): void
    {
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp']) ?? new RecursoEstado('whatsapp');
        $estado->desativar('teste', null, null, new \DateTimeImmutable());
        $this->em->persist($estado);
        $this->em->flush();

        $this->esperarRecusa(WhatsappForaDoAlcance::class, $this->primario);
    }

    #[TestDox('Aceite do escritório na versão que não cita as conversas do WhatsApp: recusado sem gravar análise')]
    public function testAceiteAntigo(): void
    {
        (new \ReflectionProperty(ConfiguracaoDeInteligencia::class, 'consentimentoVersao'))->setValue($this->ia, VersaoDoAceiteDaIa::ComDocumentos->value);
        $this->em->flush();

        $this->esperarRecusa(AceiteDesatualizadoException::class, $this->primario);
        self::assertSame(0, $this->analisesDaConversa());
    }

    #[TestDox('Conversa ligada a pasta com processo em segredo de justiça: nada sai')]
    public function testPastaComSegredo(): void
    {
        [$pasta, $processo] = $this->criarPastaComPublicacao($this->tenant);
        $processo->setNivelSigilo(1);
        (new \ReflectionProperty(ConversaDoWhatsapp::class, 'pasta'))->setValue($this->conversa, $pasta);
        $this->em->flush();

        $this->esperarRecusa(ConversaComSegredoDeJustica::class, $this->primario);
    }

    #[TestDox('Pergunta vazia é recusada antes de qualquer gravação')]
    public function testPerguntaVazia(): void
    {
        $this->expectException(PerguntaInvalidaException::class);

        $this->perguntar()->executar($this->primario, $this->tenant, (int) $this->conversa->getId(), '   ');
    }

    #[TestDox('Uma pergunta por vez por pessoa: com outra dela em processamento, mesmo em outra conversa, recusa sem chamar o provedor')]
    public function testUmaPorVezPorPessoa(): void
    {
        $this->perguntaAberta($this->primario, (int) $this->conversa->getId() + 1000, new \DateTimeImmutable('-1 minute'));

        $this->esperarRecusa(PerguntaEmAndamentoException::class, $this->primario);
    }

    #[TestDox('A pergunta aberta de outra pessoa na mesma conversa não trava quem pergunta')]
    public function testOutraPessoaNaMesmaConversa(): void
    {
        $colaborador = $this->criarUsuarioComPermissoes($this->tenant, ['modules.whatsapp.view', 'modules.inteligencia.view'], 'wa');
        $this->perguntaAberta($colaborador, (int) $this->conversa->getId(), new \DateTimeImmutable('-1 minute'));
        $this->provedor()->responderCom(self::RESPOSTA);

        $resposta = $this->perguntar()->executar($this->primario, $this->tenant, (int) $this->conversa->getId(), 'Resuma');

        self::assertSame('Maria pediu a segunda via do boleto.', $resposta->resposta);
    }

    #[TestDox('A pergunta presa em processamento há mais de 5 minutos vira falha e não trava a nova')]
    public function testPerguntaPresaViraFalha(): void
    {
        $presa = $this->perguntaAberta($this->primario, (int) $this->conversa->getId(), new \DateTimeImmutable('-6 minutes'));
        $this->provedor()->responderCom(self::RESPOSTA);

        $this->perguntar()->executar($this->primario, $this->tenant, (int) $this->conversa->getId(), 'Resuma');

        $this->em->refresh($presa);
        self::assertSame(StatusDaAnalise::Falhou, $presa->getStatus());
        self::assertSame(PerguntarSobreConversaDoWhatsappUseCase::MOTIVO_DA_PRESA, $presa->getErroMotivo());
    }

    #[TestDox('Conversa de outro escritório pelo id: "não encontrada", sem chamar o provedor')]
    public function testConversaDeOutroEscritorio(): void
    {
        [$outro] = $this->escritorioConectado('PN-IA-2', 'WABA-IA-2');
        $contato = new ContatoDoWhatsapp($outro, TelefoneE164::deDigitos('5561988887777'), null, new \DateTimeImmutable());
        $alheia = new ConversaDoWhatsapp($outro, $contato);
        $this->em->persist($contato);
        $this->em->persist($alheia);
        $this->em->flush();

        try {
            $this->perguntar()->executar($this->primario, $this->tenant, (int) $alheia->getId(), 'Resuma');
            self::fail('Deveria recusar.');
        } catch (ConversaNaoEncontrada) {
        }
        self::assertFalse($this->provedor()->foiChamado());
    }

    #[TestDox('Saem só as 40 mensagens mais recentes, cada uma cortada em 600 caracteres')]
    public function testCorteDasMensagens(): void
    {
        $atendimento = $this->conversa->getAtendimentoAtual();
        $momento = new \DateTimeImmutable('-30 minutes');
        for ($i = 1; $i <= 44; ++$i) {
            $texto = $i === 44 ? str_repeat('x', 700) : sprintf('linha numero %02d', $i);
            $this->em->persist(MensagemDoWhatsapp::recebida($this->conversa, $atendimento, 'wamid.c' . $i, TipoDeMensagem::Texto, $texto, $momento->modify("+$i seconds"), $momento));
        }
        $this->em->flush();
        $this->provedor()->responderCom(self::RESPOSTA);

        $resposta = $this->perguntar()->executar($this->primario, $this->tenant, (int) $this->conversa->getId(), 'Resuma');

        $texto = (string) $this->provedor()->ultimoPedido()?->textoDoUsuario();
        self::assertSame(ConversaParaAIa::MAXIMO_DE_MENSAGENS, $resposta->mensagensLidas);
        self::assertStringNotContainsString('linha numero 04', $texto, 'as mais antigas ficam de fora');
        self::assertStringContainsString('linha numero 05', $texto);
        self::assertStringContainsString(str_repeat('x', ConversaParaAIa::TAMANHO_MAXIMO - 1) . '…', $texto, 'cortada com reticências, 600 no total');
        self::assertStringNotContainsString(str_repeat('x', ConversaParaAIa::TAMANHO_MAXIMO), $texto);
    }

    #[TestDox('O provedor falha: recusa com mensagem fixa e a análise fica gravada como falhou (conta na cota)')]
    public function testProvedorFalha(): void
    {
        $this->provedor()->falharDefinitivamente();

        try {
            $this->perguntar()->executar($this->primario, $this->tenant, (int) $this->conversa->getId(), 'Resuma');
            self::fail('Deveria recusar.');
        } catch (PerguntaSobreConversaFalhouException $e) {
            self::assertSame(PerguntaSobreConversaFalhouException::MENSAGEM, $e->getMessage());
        }

        $analise = $this->em->getRepository(AnaliseDeInteligencia::class)->findOneBy(['tenant' => $this->tenant, 'tipo' => TipoDeAnalise::PerguntaDoWhatsapp]);
        self::assertSame(StatusDaAnalise::Falhou, $analise?->getStatus());
        $evento = $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findOneBy(['acao' => PerguntarAIaSobreAConversaUseCase::ACAO_NA_TRILHA, 'tenant' => $this->tenant]);
        self::assertSame($analise?->getId(), $evento?->getDados()['analise_id'] ?? null, 'a consulta fica na trilha também quando o provedor falha');
    }

    private function perguntaAberta(User $quem, int $conversaId, \DateTimeImmutable $criadaEm): AnaliseDeInteligencia
    {
        $aberta = new AnaliseDeInteligencia(
            tenant: $this->tenant,
            solicitante: $quem,
            tipo: TipoDeAnalise::PerguntaDoWhatsapp,
            alvoTipo: AnaliseDeInteligencia::ALVO_CONVERSA_WHATSAPP,
            alvoId: $conversaId,
            versaoDoPrompt: PromptDaConversaDoWhatsapp::VERSAO,
            contextoHash: str_repeat('a', 64),
            contextoResumo: [],
        );
        $aberta->iniciarProcessamento();
        (new \ReflectionProperty(AnaliseDeInteligencia::class, 'criadaEm'))->setValue($aberta, $criadaEm);
        $this->em->persist($aberta);
        $this->em->flush();

        return $aberta;
    }

    /** @param class-string<\Throwable> $recusa */
    private function esperarRecusa(string $recusa, User $quem): void
    {
        try {
            $this->perguntar()->executar($quem, $this->tenant, (int) $this->conversa->getId(), 'Resuma');
            self::fail('Deveria recusar com ' . $recusa);
        } catch (\Throwable $e) {
            self::assertInstanceOf($recusa, $e);
        }
        self::assertFalse($this->provedor()->foiChamado(), 'o provedor não pode ser chamado');
    }

    private function analisesDaConversa(): int
    {
        return \count($this->em->getRepository(AnaliseDeInteligencia::class)->findBy(['tenant' => $this->tenant, 'alvoId' => $this->conversa->getId(), 'tipo' => TipoDeAnalise::PerguntaDoWhatsapp]));
    }

    /** A chave `whatsapp` nasce desligada (migration Version20261218110000): o Master a liga e libera o escritório. */
    private function liberarOWhatsapp(): void
    {
        $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp'])?->reativar(null, new \DateTimeImmutable());
        $configuracao = new ConfiguracaoDoWhatsapp($this->tenant);
        $configuracao->liberarPeloMaster();
        $this->em->persist($configuracao);
        $this->em->flush();
    }

    private function conversaComMaria(): ConversaDoWhatsapp
    {
        $momento = new \DateTimeImmutable('-1 hour');
        $contato = new ContatoDoWhatsapp($this->tenant, TelefoneE164::deDigitos('5561999998888'), null, $momento);
        $contato->atualizarDoWhatsapp('Maria Silva', null, null);
        $conversa = new ConversaDoWhatsapp($this->tenant, $contato);
        $atendimento = new AtendimentoDoWhatsapp($this->tenant, $conversa, (int) $momento->format('Y'), random_int(1, 999999), $momento);
        $conversa->comecarAtendimento($atendimento);
        $conversa->receberDoCliente($momento, 'Preciso da segunda via');
        $this->em->persist($contato);
        $this->em->persist($conversa);
        $this->em->persist($atendimento);
        $this->em->flush();

        $texto = TipoDeMensagem::Texto;
        $this->mensagem(MensagemDoWhatsapp::recebida($conversa, $atendimento, 'wamid.1', $texto, 'Preciso da segunda via', $momento, $momento));
        $this->mensagem(MensagemDoWhatsapp::enviada($conversa, $atendimento, 'Claro, já envio', $this->primario, $momento->modify('+1 minute')));
        $this->mensagem(MensagemDoWhatsapp::nota($conversa, $atendimento, 'nota da equipe: cliente devedora', $this->primario, $momento->modify('+2 minutes')));
        $this->mensagem(MensagemDoWhatsapp::recebida($conversa, $atendimento, 'wamid.2', TipoDeMensagem::Imagem, 'foto do boleto', $momento->modify('+3 minutes'), $momento));
        $apagada = MensagemDoWhatsapp::recebida($conversa, $atendimento, 'wamid.3', $texto, 'mensagem apagada', $momento->modify('+4 minutes'), $momento);
        $this->mensagem($apagada);
        (new \ReflectionProperty(MensagemDoWhatsapp::class, 'apagadaEm'))->setValue($apagada, new \DateTimeImmutable());
        $this->em->flush();

        return $conversa;
    }

    private function mensagem(MensagemDoWhatsapp $mensagem): void
    {
        $this->em->persist($mensagem);
        $this->em->flush();
    }

    private function usuario(bool $primario): User
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($this->tenant)->setName('Perfil ' . uniqid())->setIsSystem($primario);
        $this->em->persist($papel);
        $this->em->persist((new UserTenant($user, $this->tenant))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }

    private function vinculos(): UserTenantRepository
    {
        $repositorio = $this->em->getRepository(UserTenant::class);
        self::assertInstanceOf(UserTenantRepository::class, $repositorio);

        return $repositorio;
    }

    private function provedor(): ProvedorFalso
    {
        return static::getContainer()->get(ProvedorFalso::class);
    }

    private function perguntar(): PerguntarAIaSobreAConversaUseCase
    {
        $c = static::getContainer();
        $primario = $c->get(PrimarioDoWhatsapp::class);
        $visibilidade = new VisibilidadeDasConversas($primario, $c->get(PermissionChecker::class), $c->get(AcessoAPasta::class), $this->em);
        $portao = new PortaoDasConversasParaAIa(
            $c->get(RecursosDoSistema::class),
            $c->get(ConfiguracaoDoWhatsappRepository::class),
            $c->get(PermissionChecker::class),
            new MasterNaoLeConversas($c->get(RegraDosMasters::class), $this->vinculos()),
            $c->get(ConversaDoWhatsappRepository::class),
            $visibilidade,
        );
        $ia = new PerguntarSobreConversaDoWhatsappUseCase(
            $c->get(DisponibilidadeDeInteligencia::class),
            $c->get(ConfiguracaoDeInteligenciaRepository::class),
            $this->provedor(),
            $c->get(AnaliseDeInteligenciaRepository::class),
            $c->get(MontadorDeContextoDoPush::class),
            new PromptDaConversaDoWhatsapp(new NativeClock()),
            new InterpretadorDeRespostaDoChat(),
            new TravaPostgresDaConversa($this->em),
            new NullLogger(),
        );

        return new PerguntarAIaSobreAConversaUseCase(
            $portao,
            new ConversaParaAIa($c->get(MensagemDoWhatsappRepository::class)),
            $ia,
            $c->get(TrilhaDoWhatsapp::class),
            new PapelNaTrilha($primario),
            $this->em,
        );
    }
}
