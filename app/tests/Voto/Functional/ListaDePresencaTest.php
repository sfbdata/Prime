<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Permission\Permission;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Entity\Tenant\TenantRolePermission;
use App\Master\Entity\RecursoEstado;
use App\Tests\Auth\Doubles\RateLimiterFactoryEspiao;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Factory\Voto\PautaDaAssembleiaFactory;
use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Voto\Controller\ListaDePresencaController;
use App\Voto\Controller\ValidacaoDaListaDePresencaController;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\LiberacaoDoVoto;
use App\Voto\Entity\MembroDaEquipe;
use App\Voto\Entity\ParticipacaoNaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Enum\CenarioDaAssembleia;
use App\Voto\Enum\PapelNaEquipe;
use App\Voto\Service\EnderecoPublicoDaAssembleia;
use App\Voto\Service\HtmlDaListaDePresenca;
use App\Voto\UseCase\GerarListaDePresencaUseCase;
use App\Voto\UseCase\RegistrarAuditoriaDaRelacaoDeVotantesUseCase;
use App\Voto\UseCase\ValidarListaDePresencaUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Zenstruck\Foundry\Test\Factories;

/**
 * Lista de presença da assembleia (modelo do Farlei de 14/12/2026): unidade, nome, CPF (se pedido) e espaço para assinar,
 * só de quem participou, em ordem de unidade, em Word e PDF. Nunca o voto nem a hora de ninguém. Comissão, auditoria e
 * Gestor Master; cada emissão vai para o audit_log, só com ids. O código no fim do documento abre a validação pública.
 */
#[CoversClass(ListaDePresencaController::class)]
#[CoversClass(GerarListaDePresencaUseCase::class)]
#[CoversClass(HtmlDaListaDePresenca::class)]
#[CoversClass(ValidacaoDaListaDePresencaController::class)]
#[CoversClass(ValidarListaDePresencaUseCase::class)]
#[Group('voto')]
final class ListaDePresencaTest extends JusPrimeWebTestCase
{
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->escritorio = $this->escritorioLiberado();
    }

    #[TestDox('Word: título, data e hora, sala sem a senha, faixa, só quem votou em ordem de unidade, CPF e assinatura em branco')]
    public function testConteudoDoWord(): void
    {
        $assembleia = $this->assembleia(['titulo' => 'Assembleia Geral', 'entidadeNome' => 'Condomínio Jardim & Cia']);
        $assembleia->definirLinkDaSalaVirtual('https://mesa:senha_da_sala@sala.exemplo.com/j/123?pwd=senha_da_sala');
        $pauta = $this->pauta($assembleia, '2026-12-09 08:30:00', encerrada: true);
        $outra = $this->pauta($assembleia, '2026-12-09 09:40:00', encerrada: true);
        $this->unidade($assembleia, 'Zélia Moça', '10', '52998224725', $pauta, $outra);
        $this->unidade($assembleia, 'Beto Silva', '2', null, $pauta);
        $this->unidade($assembleia, 'Carla Ausente', '3', null);
        $this->entrar($this->colega());

        $documento = $this->documento($this->baixar($assembleia, 'docx', ['com_cpf' => '1']));

        self::assertResponseHeaderSame('Content-Disposition', 'attachment; filename="lista-de-presenca-' . $assembleia->getId() . '.docx"');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $texto = self::texto($documento);
        self::assertStringContainsString('ASSEMBLEIA GERAL|CONDOMÍNIO JARDIM & CIA|Em 09/12/2026, às 08:30, em 1ª convocação, na sala virtual https://sala.exemplo.com/j/123, participaram', $texto);
        self::assertStringNotContainsString('senha_da_sala', $texto, 'a senha da sala não vai para o cartório');
        self::assertStringContainsString('registro em cartório, e a participação se deu por votação eletrônica', $texto);
        self::assertStringContainsString('LISTA DE PRESENÇA|Unidade|Nome|CPF|Assinatura|2|BETO SILVA|10|ZÉLIA MOÇA|529.982.247-25|Validação desta lista|Lista gerada pelo BlueJus em ', self::semVazios($texto), 'ordem de unidade (2 antes de 10), cada um uma vez, sem CPF no cadastro sai em branco, assinatura em branco');
        self::assertStringNotContainsString('CARLA', $texto, 'quem não votou não entra');
        // Só a hora da primeira pauta e a da emissão (no rodapé, que é a do relógio e pode ser 09:40 de verdade).
        self::assertSame(1, preg_match_all('/\d{2}:\d{2}/', explode('Lista gerada pelo BlueJus em', $texto)[0]), 'a hora da segunda pauta não sai');
        self::assertSame(2, preg_match_all('/\d{2}:\d{2}/', $texto), 'só a hora da abertura e a da emissão');
        self::assertStringNotContainsString('PARCIAL', $texto);
        self::assertStringContainsString('<w:tblHeader/>', $documento, 'o cabeçalho se repete em cada página');
    }

    #[TestDox('O código do documento abre a página pública sem login: só entidade, assembleia, data, total, geração e situação')]
    public function testValidacaoSemLogin(): void
    {
        $assembleia = $this->assembleia(['titulo' => 'Assembleia Geral', 'entidadeNome' => 'Condomínio Jardim']);
        $this->unidade($assembleia, 'Zélia Moça', '10', '52998224725', $this->pauta($assembleia, '2026-12-09 08:30:00', encerrada: true));
        $codigo = $this->codigoEmitido($assembleia);
        $this->client->getCookieJar()->clear();

        $tela = $this->client->request('GET', (string) parse_url((new EnderecoPublicoDaAssembleia('https://exemplo.test/'))->daValidacaoDaLista($codigo), \PHP_URL_PATH));

        self::assertResponseIsSuccessful('o endereço do QR é o da página');
        $ok = $tela->filter('.pv-ok')->text();
        foreach (['Lista gerada pelo BlueJus.', 'Condomínio Jardim', 'Assembleia Geral', '09/12/2026, 08:30', 'Participantes1', 'SituaçãoCompleta'] as $dado) {
            self::assertStringContainsString($dado, $ok);
        }
        self::assertCount(0, $tela->filter('.pv-aviso, .pv-erro'));
        self::assertDoesNotMatchRegularExpression('/Z[ée]lia|529\.?982/iu', (string) $this->client->getResponse()->getContent(), 'nunca nome nem CPF');
        $cabecalhos = $this->client->getResponse()->headers;
        self::assertSame('noindex, nofollow', $cabecalhos->get('X-Robots-Tag'));
        self::assertStringContainsString('no-store', (string) $cabecalhos->get('Cache-Control'));
        $digitado = $this->client->request('GET', '/voto/validar?codigo=' . strtolower(str_replace('-', '', $codigo)));
        self::assertCount(1, $digitado->filter('.pv-ok'), 'digitado sem traços e em minúsculas');
    }

    #[TestDox('Voto depois da emissão: o código segue válido, com o total da época, era parcial e avisa que mudou')]
    public function testValidacaoAvisaMudanca(): void
    {
        $assembleia = $this->assembleia();
        $pauta = $this->pauta($assembleia, '2026-12-09 08:30:00');
        $this->unidade($assembleia, 'Ana', '1', null, $pauta);
        $codigo = $this->codigoEmitido($assembleia);
        $this->em->clear();
        $assembleia = $this->em->find(Assembleia::class, $assembleia->getId());
        self::assertNotNull($assembleia);
        $this->unidade($assembleia, 'Beto', '2', null, $assembleia->getPautas()->first() ?: self::fail('sem pauta'));

        $tela = $this->client->request('GET', '/voto/validar/' . $codigo);

        self::assertStringContainsString('Participantes1', $tela->filter('.pv-ok')->text());
        self::assertStringContainsString('Parcial', $tela->filter('.pv-ok')->text());
        self::assertStringContainsString('Houve mudança depois', $tela->filter('.pv-aviso')->text());
    }

    #[TestDox('Logado em outro escritório, ou sem escritório na sessão, o código vale igual')]
    public function testValidacaoLogadoEmOutroEscritorio(): void
    {
        $assembleia = $this->assembleia();
        $this->unidade($assembleia, 'Ana', '1', null, $this->pauta($assembleia, '2026-12-09 08:30:00'));
        $codigo = $this->codigoEmitido($assembleia);
        $this->escritorio = $this->escritorioLiberado();
        $visitante = $this->colega();

        $this->entrar($visitante);
        $tela = $this->client->request('GET', '/voto/validar/' . $codigo);
        self::assertCount(1, $tela->filter('.pv-ok'));
        self::assertCount(0, $tela->filter('.pv-aviso'), 'sem o filtro do escritório, a lista de hoje é a mesma');

        $this->client->getCookieJar()->clear();
        $this->client->loginUser($visitante);
        self::assertCount(1, $this->client->request('GET', '/voto/validar/' . $codigo)->filter('.pv-ok'));
    }

    #[TestDox('Código inventado ou alterado não é reconhecido; histórico excluído mostra só o que está no código')]
    public function testValidacaoRecusaEHistoricoExcluido(): void
    {
        $assembleia = $this->assembleia(['titulo' => 'Assembleia Apagada']);
        $this->unidade($assembleia, 'Ana', '1', null, $this->pauta($assembleia, '2026-12-09 08:30:00', encerrada: true));
        $codigo = $this->codigoEmitido($assembleia);

        foreach (['qualquer coisa', 'BJL-' . implode('-', array_fill(0, 8, '0000')), substr($codigo, 0, -1) . ('0' === substr($codigo, -1) ? '1' : '0')] as $falso) {
            $tela = $this->client->request('GET', '/voto/validar', ['codigo' => $falso]);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $tela->filter('.pv-erro'), $falso);
            self::assertCount(0, $tela->filter('.pv-ok'), $falso);
        }

        $this->em->getConnection()->executeStatement('UPDATE voto.assembleia SET historico_excluido_em = now() WHERE id = ?', [$assembleia->getId()]);
        $this->em->clear();
        $tela = $this->client->request('GET', '/voto/validar/' . $codigo);
        self::assertCount(1, $tela->filter('.pv-ok'));
        self::assertStringNotContainsString('Assembleia Apagada', $tela->text());
        self::assertStringContainsString('foram excluídos', $tela->filter('.pv-aviso')->text());
    }

    #[TestDox('Limite: cada código conferido gasta a cota do IP; a página sem código não gasta')]
    public function testLimiteDaValidacaoPorIp(): void
    {
        $espiao = new RateLimiterFactoryEspiao();
        static::getContainer()->set('limiter.voto_lista_validacao', $espiao);
        $this->client->disableReboot();

        $vazia = $this->client->request('GET', '/voto/validar', [], [], ['REMOTE_ADDR' => '203.0.113.77']);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $vazia->filter('.pv-ok, .pv-erro, .pv-aviso'));
        self::assertSame([], $espiao->chavesConsumidas);
        $this->client->request('GET', '/voto/validar/BJL-0000', [], [], ['REMOTE_ADDR' => '203.0.113.77']);
        self::assertSame(['203.0.113.77'], $espiao->chavesConsumidas);
    }

    #[TestDox('Cota estourada: 429 com o aviso, sem conferir o código')]
    public function testCotaDaValidacaoEstourada(): void
    {
        static::getContainer()->set('limiter.voto_lista_validacao', new RateLimiterFactoryEspiao(aceita: false));

        $tela = $this->client->request('GET', '/voto/validar/BJL-0000');

        self::assertResponseStatusCodeSame(429);
        self::assertStringContainsString('Muitas tentativas', $tela->filter('.pv-aviso')->text());
        self::assertCount(0, $tela->filter('.pv-erro'));
    }

    #[TestDox('Sem "Incluir CPF" a coluna não existe; sem data, sala e entidade sai a linha para completar')]
    public function testSemCpfEComLacunas(): void
    {
        $assembleia = $this->assembleia(['entidadeNome' => '']);
        $this->unidade($assembleia, 'Ana', '1', '52998224725', $this->pauta($assembleia, '2026-12-09 08:30:00'));
        $this->entrar($this->colega());

        $texto = self::texto($this->documento($this->baixar($assembleia, 'docx')));

        self::assertStringNotContainsString('CPF', $texto);
        self::assertStringNotContainsString('529.982', $texto);
        self::assertStringContainsString('no local ____________________, participaram', $texto);
        self::assertStringContainsString('|' . str_repeat('_', 40) . '|', $texto, 'a entidade em linha');
        self::assertStringContainsString('LISTA PARCIAL, gerada em ', $texto, 'a votação ainda está aberta');
    }

    #[TestDox('PDF baixa como anexo; a emissão vai para o audit_log só com ids e se levou o CPF')]
    public function testPdfEAuditoria(): void
    {
        $assembleia = $this->assembleia();
        $pauta = $this->pauta($assembleia, '2026-12-09 08:30:00');
        $this->unidade($assembleia, 'Ana', '1', '52998224725', $pauta);
        $ator = $this->colega();
        $this->entrar($ator);

        $pdf = $this->baixar($assembleia, 'pdf', ['com_cpf' => '1']);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringStartsWith('%PDF', $pdf);
        $linha = $this->em->getConnection()->fetchAssociative('SELECT actor_user_id, changes FROM audit_log WHERE action = ? AND tenant_id = ?', [RegistrarAuditoriaDaRelacaoDeVotantesUseCase::ACAO_PRESENCA, $this->escritorio->getId()]);
        self::assertIsArray($linha);
        self::assertSame($ator->getId(), (int) $linha['actor_user_id']);
        self::assertSame(
            ['evento' => 'Lista de presença emitida', 'assembleia_id' => $assembleia->getId(), 'pauta_ids' => [$pauta->getId()], 'com_cpf' => true],
            json_decode((string) $linha['changes'], true),
        );
    }

    #[TestDox('Votação cancelada não conta: sem outra, ninguém participou (422 em texto, sem emissão)')]
    public function testCanceladaNaoConta(): void
    {
        $assembleia = $this->assembleia();
        $pauta = $this->pauta($assembleia, '2026-12-09 08:30:00');
        $this->unidade($assembleia, 'Ana', '1', null, $pauta);
        $pauta->cancelar('Erro no cadastro da pauta', 'Mesa');
        $this->em->flush();
        $this->entrar($this->colega());

        $aviso = $this->baixar($assembleia, 'pdf');

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'text/plain; charset=UTF-8');
        self::assertSame(GerarListaDePresencaUseCase::NINGUEM_PARTICIPOU, $aviso);
        self::assertSame(0, $this->emissoes());
    }

    #[TestDox('Token vencido responde 422 em texto e não emite')]
    public function testTokenInvalido(): void
    {
        $assembleia = $this->assembleia();
        $this->unidade($assembleia, 'Ana', '1', null, $this->pauta($assembleia, '2026-12-09 08:30:00'));
        $this->entrar($this->colega());

        $this->client->request('POST', $this->url($assembleia, 'pdf'), ['_token' => 'errado']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->emissoes());
    }

    /** @return iterable<string, array{PapelNaEquipe, int}> */
    public static function papeis(): iterable
    {
        yield 'comissão' => [PapelNaEquipe::Comissao, 200];
        yield 'auditoria' => [PapelNaEquipe::Auditoria, 200];
        yield 'fiscal' => [PapelNaEquipe::Fiscal, 403];
        yield 'conselho' => [PapelNaEquipe::Conselho, 403];
    }

    #[DataProvider('papeis')]
    #[TestDox('Com equipe própria: $_dataName recebe $status, e o botão e a janela só aparecem para quem emite')]
    public function testPapelNaEquipe(PapelNaEquipe $papel, int $status): void
    {
        $assembleia = $this->assembleia();
        $this->unidade($assembleia, 'Ana', '1', null, $this->pauta($assembleia, '2026-12-09 08:30:00'));
        $this->em->persist(new MembroDaEquipe($assembleia, PapelNaEquipe::Comissao, 'Presidência', null, '', $this->colega()));
        $pessoa = $this->colega();
        $this->em->persist(new MembroDaEquipe($assembleia, $papel, 'Cargo', null, '', $pessoa));
        $this->em->flush();
        $this->entrar($pessoa);

        $this->baixar($assembleia, 'pdf');

        self::assertResponseStatusCodeSame($status);
        $vezes = 200 === $status ? 1 : 0;
        foreach (['ges', 'aco'] as $aba) {
            $tela = $this->client->request('GET', '/voto?aba=' . $aba);
            self::assertResponseIsSuccessful();
            self::assertCount($vezes, $tela->filter('[data-voto-janela="#janela-presenca-' . $assembleia->getId() . '"]'), $aba);
            self::assertCount($vezes, $tela->filter('#janela-presenca-' . $assembleia->getId() . ' input[name="com_cpf"][checked]'), $aba);
        }
    }

    #[TestDox('404: outro escritório, rascunho e tipo de votação sem lista de votantes')]
    public function testNaoEncontrada(): void
    {
        $this->entrar($this->colega());
        $outro = AssembleiaFactory::new(['cenario' => CenarioDaAssembleia::Condominio])->publicada()->create()->_real();
        $rascunho = AssembleiaFactory::createOne(['tenant' => $this->escritorio, 'cenario' => CenarioDaAssembleia::Condominio])->_real();
        $classe = $this->assembleia(['cenario' => CenarioDaAssembleia::Classe]);

        foreach ([$outro, $rascunho, $classe] as $assembleia) {
            $this->baixar($assembleia, 'pdf');
            self::assertResponseStatusCodeSame(404);
        }
        self::assertSame(0, $this->emissoes());
    }

    /** Emite o Word pela tela e devolve o código impresso no fim dele, com o QR no pacote. */
    private function codigoEmitido(Assembleia $assembleia): string
    {
        $this->entrar($this->colega());
        $documento = $this->documento($this->baixar($assembleia, 'docx'));
        self::assertStringContainsString('r:embed="rIdBlueJusValidacao"', $documento);
        self::assertSame(1, preg_match('/BJL(?:-[0-9A-Z]{4}){8}/', $documento, $achou));

        return $achou[0];
    }

    private function emissoes(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM audit_log WHERE action = ? AND tenant_id = ?', [RegistrarAuditoriaDaRelacaoDeVotantesUseCase::ACAO_PRESENCA, $this->escritorio->getId()]);
    }

    private function url(Assembleia $assembleia, string $formato): string
    {
        return '/voto/assembleias/' . $assembleia->getId() . '/lista-de-presenca/' . $formato;
    }

    /** @param array<string, string> $campos */
    private function baixar(Assembleia $assembleia, string $formato, array $campos = []): string
    {
        $id = 'voto_assembleia_' . $assembleia->getId();
        $this->client->request('GET', '/voto?aba=ges');
        $sessao = $this->client->getRequest()->getSession();
        $sessao->set('_csrf/' . $id, 'token-de-teste-' . $id);
        $sessao->save();
        $this->client->request('POST', $this->url($assembleia, $formato), ['_token' => 'token-de-teste-' . $id] + $campos);

        return (string) $this->client->getResponse()->getContent();
    }

    private function documento(string $docx): string
    {
        self::assertResponseIsSuccessful();
        $caminho = (string) tempnam(sys_get_temp_dir(), 'presenca');
        file_put_contents($caminho, $docx);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($caminho, \ZipArchive::RDONLY), 'a resposta é um .docx (zip)');
        self::assertStringContainsString('NUMPAGES', (string) $zip->getFromName('word/footer1.xml'), 'Página X de Y');
        self::assertStringStartsWith("\x89PNG", (string) $zip->getFromName('word/media/bluejus-validacao.png'), 'o QR');
        $documento = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        unlink($caminho);

        return $documento;
    }

    /** O texto do documento, um parágrafo por "|". */
    private static function texto(string $documento): string
    {
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($documento));
        $partes = [];
        foreach ($dom->getElementsByTagNameNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'p') as $p) {
            $partes[] = $p->textContent;
        }

        return implode('|', $partes);
    }

    private static function semVazios(string $texto): string
    {
        return implode('|', array_filter(explode('|', $texto), static fn (string $t): bool => '' !== $t));
    }

    /** @param array<string, mixed> $campos */
    private function assembleia(array $campos = []): Assembleia
    {
        return AssembleiaFactory::new($campos + ['tenant' => $this->escritorio, 'cenario' => CenarioDaAssembleia::Condominio, 'titulo' => 'AGO ' . uniqid()])->publicada()->create()->_real();
    }

    private function pauta(Assembleia $assembleia, string $abertaEm, bool $encerrada = false): PautaDaAssembleia
    {
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create()->_real();
        $pauta->abrir('Mesa', 1, null, new \DateTimeImmutable($abertaEm));
        if ($encerrada) {
            $pauta->encerrar('Mesa', 'Fim', new \DateTimeImmutable('2026-12-09 11:00:00'));
        }
        $this->em->flush();

        return $pauta;
    }

    private function unidade(Assembleia $assembleia, string $nome, string $identificacao, ?string $cpf, PautaDaAssembleia ...$votouEm): void
    {
        $unidade = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'responsavel' => $nome, 'identificacao' => $identificacao, 'cpf' => $cpf])->_real();
        foreach ($votouEm as $pauta) {
            $this->em->persist(new ParticipacaoNaPauta($unidade, $pauta, new \DateTimeImmutable('2026-12-09 09:41:00')));
        }
        $this->em->flush();
    }

    private function escritorioLiberado(): Tenant
    {
        $escritorio = TenantFactory::createOne(['name' => 'Auditoria do Voto ' . uniqid()])->_real();
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'voto']);
        if (null !== $estado) {
            $estado->reativar(null, new \DateTimeImmutable());
        }
        $liberacao = new LiberacaoDoVoto($escritorio);
        $liberacao->liberar();
        $this->em->persist($liberacao);
        $this->em->flush();

        return $escritorio;
    }

    private function colega(): User
    {
        $user = UserFactory::createOne(['fullName' => 'Pessoa ' . uniqid(), 'roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil ' . uniqid())->setIsSystem(false);
        $this->em->persist($papel);
        $permissao = $this->em->getRepository(Permission::class)->findOneBy(['code' => 'modules.voto.view']);
        if (null === $permissao) {
            $permissao = (new Permission())->setCode('modules.voto.view')->setDescription('Acesso ao módulo Voto (eleições e votações)')->setGroup('modules');
            $this->em->persist($permissao);
        }
        $concessao = (new TenantRolePermission())->setTenantRole($papel)->setPermission($permissao);
        $this->em->persist($concessao);
        $papel->getTenantRolePermissions()->add($concessao);
        $this->em->persist((new UserTenant($user, $this->escritorio))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }

    private function entrar(User $user): void
    {
        $this->logarComTenant($this->client, $user, $this->escritorio);
    }
}
