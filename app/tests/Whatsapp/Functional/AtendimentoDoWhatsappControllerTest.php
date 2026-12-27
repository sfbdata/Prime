<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Master\Entity\RecursoEstado;
use App\Master\Service\RegraDosMasters;
use App\Tenant\Enum\SituacaoNaEquipe;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Whatsapp\Apoio\AtendimentoDeTeste;
use App\Whatsapp\Controller\AtendimentoDoWhatsappController;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Rotas JSON do atendimento (PR 2.3, spec whatsapp-api-oficial-1812 §5, B4, B5 e B9): caminho feliz de cada grupo,
 * 404 para conversa de outro escritório ou que o colaborador não vê, 403 do colaborador ao editar resposta rápida, 403
 * do Master da plataforma sem vínculo (B5) e 403 com CSRF inválido.
 *
 * O CSRF vem de um armazenamento falso (`TOKEN_<id>`), como nos testes do Dashboard; o estado da chave `whatsapp` e a
 * liberação do escritório são montados em cada teste.
 */
#[CoversClass(AtendimentoDoWhatsappController::class)]
final class AtendimentoDoWhatsappControllerTest extends JusPrimeWebTestCase
{
    use AtendimentoDeTeste;
    use Factories;

    private const TOKEN = 'TOKEN_' . AtendimentoDoWhatsappController::CSRF;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;
    private ConversaDoWhatsapp $conversa;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->escritorio = TenantFactory::createOne(['name' => 'Escritório do Atendimento ' . uniqid()])->_real();
        $this->ligarALiberacao();
        $this->instalarCsrf();
        $this->conversa = $this->conversaAberta($this->escritorio);
    }

    #[TestDox('Botão direito: assumir, fixar, finalizar, reabrir e não lida devolvem o estado novo; marcar todas como lidas conta as que mudaram')]
    public function testAcoesDaConversa(): void
    {
        $primario = $this->pessoa($this->escritorio, 'primario', 'Pessoa Primária');
        $this->entrar($primario);
        $id = $this->conversa->getId();

        $resposta = $this->postar('/whatsapp/conversas/' . $id . '/assumir');
        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['ok']);
        self::assertSame(['id' => $primario->getId(), 'nome' => 'Pessoa Primária'], $resposta['conversa']['responsavel']);

        self::assertTrue($this->postar('/whatsapp/conversas/' . $id . '/fixar')['conversa']['fixada']);
        self::assertSame('finalizada', $this->postar('/whatsapp/conversas/' . $id . '/finalizar')['conversa']['situacao']);

        $recusa = $this->postar('/whatsapp/conversas/' . $id . '/finalizar');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['ok' => false, 'erro' => 'Este atendimento já foi finalizado.'], $recusa);

        $reaberta = $this->postar('/whatsapp/conversas/' . $id . '/reabrir')['conversa'];
        self::assertSame('aberta', $reaberta['situacao']);
        self::assertSame($this->conversa->getAtendimentoAtual()?->getProtocolo(), $reaberta['protocolo']);

        self::assertFalse($this->postar('/whatsapp/conversas/' . $id . '/nao-lida')['conversa']['lida']);
        self::assertSame(['ok' => true, 'marcadas' => 1], $this->postar('/whatsapp/conversas/lidas'));

        $this->postar('/whatsapp/conversas/' . $id . '/qualquer-coisa');
        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox('Transferir: a equipe do modal lista quem pode receber; transferir para quem não tem o módulo dá 422')]
    public function testTransferir(): void
    {
        $primario = $this->pessoa($this->escritorio, 'primario', 'Pessoa Primária');
        $colaborador = $this->pessoa($this->escritorio, 'colaborador', 'Pessoa Colaboradora');
        $semModulo = $this->pessoa($this->escritorio, 'sem_modulo', 'Pessoa Sem Módulo');
        $this->entrar($primario);

        $equipe = $this->obter('/whatsapp/equipe')['equipe'];
        self::assertEqualsCanonicalizing([
            ['id' => $primario->getId(), 'nome' => 'Pessoa Primária'],
            ['id' => $colaborador->getId(), 'nome' => 'Pessoa Colaboradora'],
        ], $equipe);

        $resposta = $this->postar('/whatsapp/conversas/' . $this->conversa->getId() . '/transferir', ['usuarioId' => $colaborador->getId()]);
        self::assertResponseIsSuccessful();
        self::assertSame($colaborador->getId(), $resposta['conversa']['responsavel']['id']);

        $recusa = $this->postar('/whatsapp/conversas/' . $this->conversa->getId() . '/transferir', ['usuarioId' => $semModulo->getId()]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Escolha alguém da equipe com acesso ao WhatsApp.', $recusa['erro']);
    }

    #[TestDox('Etiquetas: o colaborador cria, lista e marca na conversa; nome vazio dá 422')]
    public function testEtiquetas(): void
    {
        $this->entrar($this->pessoa($this->escritorio, 'colaborador'));

        $etiqueta = $this->postar('/whatsapp/etiquetas', ['nome' => ' Prazo '])['etiqueta'];
        self::assertResponseIsSuccessful();
        self::assertSame('Prazo', $etiqueta['nome']);
        self::assertSame($etiqueta, $this->postar('/whatsapp/etiquetas', ['nome' => 'PRAZO'])['etiqueta'], 'nome repetido devolve a mesma');
        self::assertSame([$etiqueta], $this->obter('/whatsapp/etiquetas')['etiquetas']);

        $conversa = $this->postar('/whatsapp/conversas/' . $this->conversa->getId() . '/etiquetas', ['etiquetaId' => $etiqueta['id'], 'marcar' => true])['conversa'];
        self::assertSame([$etiqueta], $conversa['etiquetas']);
        $conversa = $this->postar('/whatsapp/conversas/' . $this->conversa->getId() . '/etiquetas', ['etiquetaId' => $etiqueta['id'], 'marcar' => false])['conversa'];
        self::assertSame([], $conversa['etiquetas']);

        $this->postar('/whatsapp/conversas/' . $this->conversa->getId() . '/etiquetas', ['etiquetaId' => 999999, 'marcar' => true]);
        self::assertResponseStatusCodeSame(404);

        self::assertSame('O nome da etiqueta precisa ter de 1 a 40 caracteres.', $this->postar('/whatsapp/etiquetas', ['nome' => '  '])['erro']);
        self::assertResponseStatusCodeSame(422);
    }

    #[TestDox('Respostas rápidas: o primário cria, edita e exclui; atalho inválido dá 422')]
    public function testRespostasRapidasDoPrimario(): void
    {
        $this->entrar($this->pessoa($this->escritorio, 'primario'));

        $criada = $this->postar('/whatsapp/respostas-rapidas', ['atalho' => '/prazo', 'titulo' => 'Prazo', 'texto' => 'O prazo vence amanhã.'])['resposta'];
        self::assertResponseIsSuccessful();
        $editada = $this->postar('/whatsapp/respostas-rapidas/' . $criada['id'], ['atalho' => '/prazo', 'titulo' => 'Prazo final', 'texto' => 'Vence hoje.'])['resposta'];
        self::assertSame(['id' => $criada['id'], 'atalho' => '/prazo', 'titulo' => 'Prazo final', 'texto' => 'Vence hoje.'], $editada);
        self::assertSame([$editada], $this->obter('/whatsapp/respostas-rapidas')['respostas']);

        $recusa = $this->postar('/whatsapp/respostas-rapidas', ['atalho' => 'sem-barra', 'titulo' => 'X', 'texto' => 'Y']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('O atalho começa com / e tem de 2 a 30 caracteres: letras minúsculas, números, - e _.', $recusa['erro']);

        self::assertSame(['ok' => true], $this->postar('/whatsapp/respostas-rapidas/' . $criada['id'] . '/excluir'));
        self::assertSame([], $this->obter('/whatsapp/respostas-rapidas')['respostas']);
        $this->postar('/whatsapp/respostas-rapidas/' . $criada['id'] . '/excluir');
        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox('B9: o colaborador lista as respostas rápidas, mas criar, editar e excluir dão 403')]
    public function testColaboradorNaoEditaRespostaRapida(): void
    {
        $this->entrar($this->pessoa($this->escritorio, 'primario'));
        $criada = $this->postar('/whatsapp/respostas-rapidas', ['atalho' => '/oi', 'titulo' => 'Oi', 'texto' => 'Olá!'])['resposta'];
        $this->entrar($this->pessoa($this->escritorio, 'colaborador'));

        self::assertSame([$criada], $this->obter('/whatsapp/respostas-rapidas')['respostas']);
        foreach ([
            ['/whatsapp/respostas-rapidas', ['atalho' => '/novo', 'titulo' => 'Novo', 'texto' => 'Texto']],
            ['/whatsapp/respostas-rapidas/' . $criada['id'], ['atalho' => '/oi', 'titulo' => 'Oi', 'texto' => 'Mudou']],
            ['/whatsapp/respostas-rapidas/' . $criada['id'] . '/excluir', []],
        ] as [$caminho, $corpo]) {
            $recusa = $this->postar($caminho, $corpo);
            self::assertResponseStatusCodeSame(403);
            self::assertSame('Só o usuário primário do escritório cria, edita e exclui respostas rápidas.', $recusa['erro']);
        }
        self::assertSame([$criada], $this->obter('/whatsapp/respostas-rapidas')['respostas']);
    }

    #[TestDox('V4 nas ações: o colaborador que vê pela pasta a conversa de outra pessoa recebe 403 em assumir, liberar, transferir, finalizar e arquivar; fixar segue livre')]
    public function testAcoesNaConversaDeOutraPessoa(): void
    {
        $this->conversa->assumir($this->pessoa($this->escritorio, 'colaborador'), new \DateTimeImmutable());
        $colega = $this->pessoa($this->escritorio, 'colaborador');
        $this->verPelaPasta($colega, $this->escritorio, $this->conversa);
        $id = $this->conversa->getId();

        $this->entrar($colega);
        foreach (['/assumir', '/liberar', '/transferir', '/finalizar', '/arquivar'] as $acao) {
            $resposta = $this->postar('/whatsapp/conversas/' . $id . $acao, ['usuarioId' => $colega->getId()]);
            self::assertResponseStatusCodeSame(403, $acao);
            self::assertSame('Este atendimento está com outra pessoa da equipe. Só o usuário primário assume, transfere, finaliza ou arquiva o atendimento de outra pessoa.', $resposta['erro'], $acao);
        }
        $this->postar('/whatsapp/conversas/' . $id . '/fixar');
        self::assertResponseIsSuccessful();
    }

    #[TestDox('404: conversa de outro escritório e conversa de outro colaborador sem pasta (B4), sem mudar nada')]
    public function testConversaQueNaoSeVe(): void
    {
        $outro = TenantFactory::createOne()->_real();
        $deOutroEscritorio = $this->conversaAberta($outro, '5561977776666');
        $this->conversa->assumir($this->pessoa($this->escritorio, 'colaborador'), new \DateTimeImmutable());
        $this->em->flush();

        $this->entrar($this->pessoa($this->escritorio, 'primario'));
        self::assertSame('Não encontrado. A lista pode estar desatualizada; recarregue a página.', $this->postar('/whatsapp/conversas/' . $deOutroEscritorio->getId() . '/arquivar')['erro']);
        self::assertResponseStatusCodeSame(404);

        $this->entrar($this->pessoa($this->escritorio, 'colaborador'));
        foreach (['/arquivar', '/assumir', '/transferir', '/etiquetas'] as $acao) {
            $this->postar('/whatsapp/conversas/' . $this->conversa->getId() . $acao, ['usuarioId' => 1, 'etiquetaId' => 1, 'marcar' => true]);
            self::assertResponseStatusCodeSame(404, $acao);
        }
        $this->em->clear();
        $conversa = $this->em->find(ConversaDoWhatsapp::class, $this->conversa->getId());
        self::assertFalse((bool) $conversa?->isArquivada());
        self::assertFalse((bool) $this->em->find(ConversaDoWhatsapp::class, $deOutroEscritorio->getId())?->isArquivada());
    }

    /**
     * O Master sem vínculo ATIVO chega às rotas de dois jeitos: com o escritório na sessão e o vínculo suspenso (as
     * barreiras deixam o Master passar, a chave, a liberação e o `PermissionChecker` também) ou sem escritório na sessão.
     * Nos dois, 403 e nada muda.
     */
    #[TestDox('B5: o Master da plataforma sem vínculo ativo recebe 403 nas rotas de conversa e no resto do atendimento')]
    public function testMasterSemVinculo(): void
    {
        $master = UserFactory::createOne(['roles' => [RegraDosMasters::PAPEL_MASTER]])->_real();
        $vinculo = new UserTenant($master, $this->escritorio);
        $vinculo->alterarSituacao(SituacaoNaEquipe::Suspenso);
        $this->em->persist($vinculo);
        $this->em->flush();

        $this->entrar($master);
        $this->tentarComoMaster($master);

        $this->client->loginUser($master);
        $sessao = $this->client->getSession();
        $sessao->remove('current_tenant_id');
        $sessao->save();
        $this->tentarComoMaster($master);

        $this->em->clear();
        $conversa = $this->em->find(ConversaDoWhatsapp::class, $this->conversa->getId());
        self::assertNull($conversa?->getResponsavel());
        self::assertFalse((bool) $conversa?->isArquivada());
    }

    private function tentarComoMaster(User $master): void
    {
        foreach (['/assumir', '/arquivar', '/finalizar', '/transferir', '/etiquetas'] as $acao) {
            $this->postar('/whatsapp/conversas/' . $this->conversa->getId() . $acao, ['usuarioId' => $master->getId()]);
            self::assertResponseStatusCodeSame(403, $acao);
        }
        $this->postar('/whatsapp/conversas/lidas');
        self::assertResponseStatusCodeSame(403);
        foreach (['/whatsapp/equipe', '/whatsapp/etiquetas', '/whatsapp/respostas-rapidas'] as $caminho) {
            $this->client->request('GET', $caminho);
            self::assertResponseStatusCodeSame(403, $caminho);
        }
    }

    #[TestDox('CSRF inválido: 403, sem mudar a conversa')]
    public function testCsrfInvalido(): void
    {
        $this->entrar($this->pessoa($this->escritorio, 'primario'));

        $recusa = $this->postar('/whatsapp/conversas/' . $this->conversa->getId() . '/arquivar', [], 'token-errado');

        self::assertResponseStatusCodeSame(403);
        self::assertSame('Sua sessão expirou. Recarregue a página e tente de novo.', $recusa['erro']);
        $this->em->clear();
        self::assertFalse((bool) $this->em->find(ConversaDoWhatsapp::class, $this->conversa->getId())?->isArquivada());
    }

    #[TestDox('Sem o módulo whatsapp: 403 nas rotas do atendimento')]
    public function testSemModulo(): void
    {
        $this->entrar($this->pessoa($this->escritorio, 'sem_modulo'));

        $this->postar('/whatsapp/conversas/' . $this->conversa->getId() . '/assumir');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/whatsapp/respostas-rapidas');
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @param array<string, mixed> $corpo
     *
     * @return array<string, mixed>
     */
    private function postar(string $caminho, array $corpo = [], string $token = self::TOKEN): array
    {
        $this->client->request('POST', $caminho, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], json_encode($corpo, \JSON_THROW_ON_ERROR));

        return $this->json();
    }

    /** @return array<string, mixed> */
    private function obter(string $caminho): array
    {
        $this->client->request('GET', $caminho);
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        $dados = json_decode((string) $this->client->getResponse()->getContent(), true);

        return \is_array($dados) ? $dados : [];
    }

    private function entrar(User $usuario): void
    {
        $this->logarComTenant($this->client, $usuario, $this->escritorio);
    }

    private function ligarALiberacao(): void
    {
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp']);
        $estado?->reativar(null, new \DateTimeImmutable());
        $configuracao = new ConfiguracaoDoWhatsapp($this->escritorio);
        $configuracao->liberarPeloMaster();
        $this->em->persist($configuracao);
        $this->em->flush();
    }

    private function instalarCsrf(): void
    {
        static::getContainer()->set('security.csrf.token_storage', new class () implements ClearableTokenStorageInterface {
            public function getToken(string $tokenId): string
            {
                return 'TOKEN_' . $tokenId;
            }

            public function setToken(string $tokenId, string $token): void
            {
            }

            public function removeToken(string $tokenId): ?string
            {
                return null;
            }

            public function hasToken(string $tokenId): bool
            {
                return true;
            }

            public function clear(): void
            {
            }
        });
    }
}
