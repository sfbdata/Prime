<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Auth\User;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Factory\Voto\ParticipacaoNaPautaFactory;
use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Voto\Controller\UnidadesDaAssembleiaController;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\PapelNaEquipe;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\HistoricoDoEnvioDeLinks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Zenstruck\Foundry\Test\Factories;

/**
 * "Editar" com a votação aberta (pedido do dono em 15/12/2026): corrige só responsável, e-mail, telefone e CPF, pela
 * rota própria; o resto do POST é ignorado no servidor, o link não muda e a trilha não leva dado pessoal.
 */
#[CoversClass(UnidadesDaAssembleiaController::class)]
final class CorrigirContatoDaUnidadeControllerTest extends JusPrimeWebTestCase
{
    use ComPessoasDoEscritorioDoVoto;
    use Factories;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->prepararEscritorioDoVoto();
    }

    #[TestDox('Votação aberta: o Editar abre o formulário reduzido (4 campos), salva e volta à linha da unidade')]
    public function testCorrigeComAVotacaoAberta(): void
    {
        $a = $this->assembleiaComUnidades('aberta');
        $a->travarLista();
        $this->em->flush();
        $this->entrar($this->colega());
        $u = $this->unidadeDe($a, '101');
        $id = (int) $u->getId();
        $bloco = $u->getBloco();
        $semente = $u->getSemente();
        $tokenHash = $u->getTokenHash();
        $hashDaLista = $a->getHashDaLista();
        $u->registrarEnvioDoLink(new \DateTimeImmutable('2026-12-15 08:00:00'));
        $this->em->flush();

        $tela = $this->client->request('GET', $this->base($a));
        self::assertCount(0, $tela->filter('#unidade-' . $id . ' .vKm button[disabled]'), 'o Editar não fica mais desabilitado');
        self::assertCount(1, $tela->filter('#unidade-' . $id . ' .vKm [data-voto-revelar]'));
        $form = $tela->filter('#corrigir-unidade-' . $id);
        self::assertCount(1, $form);
        self::assertSame(['responsavel', 'email', 'telefone', 'cpf'], $form->filter('input[type!=hidden]')->each(static fn ($i): string => (string) $i->attr('name')));
        self::assertCount(0, $tela->filter('#editar-unidade-' . $id), 'o formulário completo continua só para antes da abertura');

        $token = (string) $form->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST', $this->base($a) . '/' . $id . '/corrigir-contato', [
            '_token' => $token, 'responsavel' => 'Ana Corrigida', 'email' => 'ana@exemplo.com', 'telefone' => '(11) 98888-7777', 'cpf' => '529.982.247-25',
            // Campos travados no POST: o servidor os ignora.
            'identificacao' => '999', 'bloco' => 'Z', 'situacao' => 'inadimplente', 'fracao' => '0,5', 'apta' => '0',
        ]);

        self::assertResponseRedirects($this->base($a) . '#unidade-' . $id);
        $this->em->clear();
        $depois = $this->em->getRepository(UnidadeDaAssembleia::class)->find($id);
        self::assertSame('Ana Corrigida', $depois->getResponsavel());
        self::assertSame('ana@exemplo.com', $depois->getEmail());
        self::assertSame('11988887777', $depois->getTelefone());
        self::assertSame('52998224725', $depois->getCpf());
        self::assertSame('101', $depois->getIdentificacao());
        self::assertSame($bloco, $depois->getBloco());
        self::assertNull($depois->getSituacao());
        self::assertTrue($depois->isApta());
        self::assertSame($semente, $depois->getSemente(), 'o link não muda');
        self::assertSame($tokenHash, $depois->getTokenHash());
        self::assertNull($depois->getLinkEnviadoEm(), 'o endereço novo ainda não recebeu');
        self::assertSame($hashDaLista, $depois->getAssembleia()->getHashDaLista());
        self::assertSame($hashDaLista, Assembleia::hashDasUnidades($depois->getAssembleia()->getUnidades()->toArray()), 'a conferência do hash segue batendo');
    }

    #[TestDox('E-mail trocado: a unidade entra no "enviar a todos", nada sai sozinho, a tela lembra do Reenviar e o histórico do envio antigo fica')]
    public function testEmailTrocadoVoltaParaPendente(): void
    {
        $a = $this->assembleiaComUnidades('aberta');
        $this->entrar($this->colega());
        $u = $this->unidadeDe($a, '101');
        $id = (int) $u->getId();
        $u->registrarEnvioDoLink(new \DateTimeImmutable('2026-12-15 08:00:00'));
        static::getContainer()->get(HistoricoDoEnvioDeLinks::class)->registrar($u, HistoricoDoEnvioDeLinks::MODO_TODOS, HistoricoDoEnvioDeLinks::ENVIADO, null);
        $this->em->flush();
        $unidades = static::getContainer()->get(UnidadeDaAssembleiaRepository::class);
        self::assertNotContains($id, $unidades->idsParaEnvioDoLink($a));
        $historico = fn (): array => $this->em->getConnection()->fetchAllAssociative('SELECT id, changes FROM audit_log WHERE action = ? AND entity_id = ? ORDER BY id', [HistoricoDoEnvioDeLinks::ACAO, (string) $id]);
        $antes = $historico();
        self::assertCount(1, $antes);

        $this->enviar($a, $id, ['responsavel' => 'Ana Apta', 'email' => 'certo@exemplo.com', 'telefone' => '', 'cpf' => '']);

        self::assertEmailCount(0);
        self::assertContains($id, $unidades->idsParaEnvioDoLink($a));
        $depois = $historico();
        self::assertSame($antes[0], $depois[0], 'o envio antigo continua no histórico');
        self::assertCount(2, $depois);
        self::assertSame('email_trocado', json_decode((string) $depois[1]['changes'], true)['resultado']);
        $tela = $this->client->followRedirect();
        self::assertStringContainsString('o endereço novo ainda não recebeu o link: clique em "Reenviar"', $tela->text());
        self::assertStringNotContainsString('Link enviado em', $tela->filter('#unidade-' . $id)->text());
        self::assertCount(1, $tela->filter('#unidade-' . $id . ' form[action$="/reenviar"]'));
    }

    #[TestDox('A correção grava a trilha com os nomes dos campos e nenhum dado pessoal')]
    public function testTrilhaSemDadoPessoal(): void
    {
        $a = $this->assembleiaComUnidades('aberta');
        $this->entrar($this->colega());
        $id = (int) $this->unidadeDe($a, '101')->getId();

        $this->enviar($a, $id, ['responsavel' => 'Ana Corrigida', 'email' => 'ana@exemplo.com', 'telefone' => '(11) 98888-7777', 'cpf' => '529.982.247-25']);

        $linhas = $this->em->getConnection()->fetchAllAssociative(
            'SELECT action, changes, actor_user_id, created_at FROM audit_log WHERE action = ? AND entity_id = ?',
            ['voto_corri', (string) $a->getId()],
        );
        self::assertCount(1, $linhas);
        self::assertNotNull($linhas[0]['actor_user_id']);
        self::assertNotNull($linhas[0]['created_at']);
        $mudancas = json_decode((string) $linhas[0]['changes'], true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(['responsavel', 'email', 'telefone', 'cpf'], $mudancas['campos']);
        self::assertSame($id, $mudancas['unidade_id']);
        foreach (['Ana', 'exemplo.com', '52998224725', '529.982'] as $dado) {
            self::assertStringNotContainsString($dado, (string) $linhas[0]['changes']);
        }
    }

    #[TestDox('Unidade que já votou: responsável e CPF não mudam (mensagem clara); e-mail e telefone mudam')]
    public function testUnidadeQueJaVotou(): void
    {
        $a = $this->assembleiaComUnidades('aberta');
        $this->entrar($this->colega());
        $u = $this->unidadeDe($a, '101');
        $id = (int) $u->getId();
        ParticipacaoNaPautaFactory::createOne(['unidade' => $u, 'pauta' => $a->getPautas()->first()]);

        $this->enviar($a, $id, ['responsavel' => 'Outra Pessoa', 'email' => 'novo@exemplo.com', 'telefone' => '', 'cpf' => '']);
        $this->em->clear();
        $depois = $this->em->getRepository(UnidadeDaAssembleia::class)->find($id);
        self::assertSame('Ana Apta', $depois->getResponsavel());
        self::assertNotSame('novo@exemplo.com', $depois->getEmail(), 'a recusa não grava nada, nem o e-mail do mesmo pedido');
        $tela = $this->client->followRedirect();
        self::assertStringContainsString('Esta unidade já votou. O responsável e o CPF não podem mais mudar', $tela->text());

        $this->enviar($a, $id, ['responsavel' => 'Ana Apta', 'email' => 'novo@exemplo.com', 'telefone' => '(11) 97777-6666', 'cpf' => '']);
        $this->em->clear();
        $depois = $this->em->getRepository(UnidadeDaAssembleia::class)->find($id);
        self::assertSame('novo@exemplo.com', $depois->getEmail());
        self::assertSame('11977776666', $depois->getTelefone());
        self::assertSame('Ana Apta', $depois->getResponsavel());
    }

    #[TestDox('Assembleia encerrada: o Editar volta a ficar desabilitado e o POST não grava')]
    public function testEncerrada(): void
    {
        $a = $this->assembleiaComUnidades('encerrada');
        $this->entrar($this->colega());
        $id = (int) $this->unidadeDe($a, '101')->getId();

        $tela = $this->client->request('GET', $this->base($a));
        self::assertCount(1, $tela->filter('#unidade-' . $id . ' .vKm button[disabled]'));
        self::assertCount(0, $tela->filter('#corrigir-unidade-' . $id));

        $this->enviar($a, $id, ['responsavel' => 'Nova', 'email' => '', 'telefone' => '', 'cpf' => '']);
        $this->em->clear();
        self::assertSame('Ana Apta', $this->em->getRepository(UnidadeDaAssembleia::class)->find($id)->getResponsavel());
    }

    #[TestDox('Pauta suspensa (a votação não acabou): o Editar abre o formulário de contato e a correção grava')]
    public function testSuspensa(): void
    {
        $a = $this->assembleiaComUnidades('aberta');
        $a->getPautas()->first()->suspender('Pausa para esclarecimento', 'Mesa');
        $this->em->flush();
        $this->entrar($this->colega());
        $id = (int) $this->unidadeDe($a, '101')->getId();

        $tela = $this->client->request('GET', $this->base($a));
        self::assertCount(0, $tela->filter('#unidade-' . $id . ' .vKm button[disabled]'));
        self::assertCount(1, $tela->filter('#corrigir-unidade-' . $id));

        $this->enviar($a, $id, ['responsavel' => 'Ana Suspensa', 'email' => '', 'telefone' => '', 'cpf' => '']);
        $this->em->clear();
        self::assertSame('Ana Suspensa', $this->em->getRepository(UnidadeDaAssembleia::class)->find($id)->getResponsavel());
    }

    #[TestDox('Antes da abertura: o Editar completo segue igual e a rota de correção não grava')]
    public function testAntesDaAbertura(): void
    {
        $a = $this->assembleiaComUnidades('aguardando');
        $this->entrar($this->colega());
        $id = (int) $this->unidadeDe($a, '101')->getId();

        $tela = $this->client->request('GET', $this->base($a));
        self::assertCount(1, $tela->filter('#editar-unidade-' . $id));
        self::assertCount(0, $tela->filter('#corrigir-unidade-' . $id));

        $this->enviar($a, $id, ['responsavel' => 'Nova', 'email' => '', 'telefone' => '', 'cpf' => '']);
        $this->em->clear();
        self::assertSame('Ana Apta', $this->em->getRepository(UnidadeDaAssembleia::class)->find($id)->getResponsavel());
    }

    #[TestDox('Unidade de outro escritório: 404 e nada muda')]
    public function testOutroEscritorio404(): void
    {
        $a = $this->assembleiaComUnidades('aberta');
        $this->entrar($this->colega());
        $outro = TenantFactory::createOne(['name' => 'Outro ' . uniqid()])->_real();
        $alheia = AssembleiaFactory::new(['tenant' => $outro])->create()->_real();
        $deles = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $alheia, 'identificacao' => '777', 'responsavel' => 'Eles'])->_real();
        $idDeles = (int) $deles->getId();

        $this->enviar($a, $idDeles, ['responsavel' => 'Invasor', 'email' => '', 'telefone' => '', 'cpf' => '']);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('Eles', $this->em->getConnection()->fetchOne('SELECT responsavel FROM voto.assembleia_unidade WHERE id = ?', [$idDeles]));
    }

    #[TestDox('Quem só visualiza (auditoria) ou não tem o módulo: 403 e nada muda; a tela nem mostra o formulário')]
    public function testSemPermissao(): void
    {
        $a = $this->assembleiaComUnidades('aberta');
        $id = (int) $this->unidadeDe($a, '101')->getId();
        $auditor = $this->colega();
        $this->membro($a, PapelNaEquipe::Auditoria, $auditor);
        $this->entrar($auditor);

        $tela = $this->client->request('GET', $this->base($a));
        self::assertCount(0, $tela->filter('#corrigir-unidade-' . $id));
        $this->enviar($a, $id, ['responsavel' => 'Nova', 'email' => '', 'telefone' => '', 'cpf' => '']);
        self::assertResponseStatusCodeSame(403);

        $this->entrar($this->colega(comModulo: false));
        $this->enviar($a, $id, ['responsavel' => 'Nova', 'email' => '', 'telefone' => '', 'cpf' => '']);
        self::assertResponseStatusCodeSame(403);

        self::assertSame('Ana Apta', $this->em->getConnection()->fetchOne('SELECT responsavel FROM voto.assembleia_unidade WHERE id = ?', [$id]));
    }

    /** @param array<string, string> $campos */
    private function enviar(Assembleia $a, int $unidade, array $campos): void
    {
        $this->client->request('POST', $this->base($a) . '/' . $unidade . '/corrigir-contato', ['_token' => $this->token('voto_assembleia_' . $a->getId()), ...$campos]);
    }

    private function base(Assembleia $a): string
    {
        return '/voto/assembleias/' . $a->getId() . '/unidades';
    }

    private function entrar(User $user): void
    {
        $this->logarComTenant($this->client, $user, $this->escritorio);
    }

    private function token(string $id): string
    {
        $this->client->request('GET', '/voto/assembleias/nova');
        $sessao = $this->client->getRequest()->getSession();
        $sessao->set('_csrf/' . $id, 'token-de-teste-' . $id);
        $sessao->save();

        return 'token-de-teste-' . $id;
    }
}
