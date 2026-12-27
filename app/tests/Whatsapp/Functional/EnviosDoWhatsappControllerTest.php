<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Functional;

use App\Entity\Tenant\Tenant;
use App\Shared\Telefone\TelefoneE164;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Whatsapp\Controller\EnviosDoWhatsappController;
use App\Whatsapp\DTO\AndamentoDaCampanhaOutput;
use App\Whatsapp\DTO\PedidoDaAbaDeEnvios;
use App\Whatsapp\Entity\CampanhaDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDoModelo;
use App\Whatsapp\Enum\SituacaoDaCampanha;
use App\Whatsapp\Enum\SituacaoDoModelo;
use App\Whatsapp\UseCase\CriarCampanhaDoWhatsappUseCase;
use App\Whatsapp\UseCase\ImportarContatosDoWhatsappUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * As rotas da aba Envios (PR 3.1): prévia, criar e agendar, acompanhar, pausar, retomar e cancelar, teste, importar e
 * as planilhas. Só o primário, com o token `whatsapp_envios`; o envio de outro escritório não existe (IDOR).
 */
#[CoversClass(EnviosDoWhatsappController::class)]
#[CoversClass(PedidoDaAbaDeEnvios::class)]
#[CoversClass(AndamentoDaCampanhaOutput::class)]
final class EnviosDoWhatsappControllerTest extends JusPrimeWebTestCase
{
    use MontagemFuncionalDoWhatsapp;

    private const TOKEN = 'TOKEN_whatsapp_envios';

    private int $telefones = 0;

    protected function setUp(): void
    {
        $this->montar();
    }

    #[TestDox('prévia: os KPIs, o fora da lista por motivo e o texto do modelo com o primeiro elegível')]
    public function testPrevia(): void
    {
        $tenant = $this->cenario();
        $modelo = $this->modelo($tenant, 'Olá, {{1}}. Seu processo andou.');
        $this->contato($tenant, 'Maria Souza');
        $this->contato($tenant, 'Pedro')->bloquear(null, new \DateTimeImmutable());
        $this->em->flush();

        $this->client->request('GET', '/whatsapp/envios/previa?modelo=' . $modelo->getId());

        self::assertResponseIsSuccessful();
        $dados = $this->json();
        self::assertSame(1, $dados['elegiveis']);
        self::assertSame(1, $dados['fora']);
        self::assertSame([['motivo' => 'bloqueado', 'rotulo' => 'Contato bloqueado', 'quantos' => 1]], $dados['fora_por_motivo']);
        self::assertSame('Olá, {{1}}. Seu processo andou.', $dados['previa']);
    }

    #[TestDox('enviar em fila: 200 com o andamento; outro envio junto é recusado; sem token 403')]
    public function testCriar(): void
    {
        $tenant = $this->cenario();
        $modelo = $this->modelo($tenant);
        $this->contato($tenant, 'Maria Souza');
        $this->contato($tenant, 'João Lima');

        $this->postar('/whatsapp/envios/campanhas', ['modelo' => $modelo->getId(), 'valores' => []], self::TOKEN);

        self::assertResponseIsSuccessful();
        $andamento = $this->json()['andamento'];
        self::assertSame('enviando', $andamento['situacao']);
        self::assertSame(['feitos' => 0, 'total' => 2, 'enviadas' => 0], ['feitos' => $andamento['feitos'], 'total' => $andamento['total'], 'enviadas' => $andamento['enviadas']]);
        self::assertSame('aviso_geral', $andamento['modelo']);

        $this->postar('/whatsapp/envios/campanhas', ['modelo' => $modelo->getId()], self::TOKEN);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(CriarCampanhaDoWhatsappUseCase::EM_ANDAMENTO, $this->json()['erro']);

        $this->postar('/whatsapp/envios/campanhas', ['modelo' => $modelo->getId()], 'TOKEN_outro');
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('modelo com variáveis: o POST com um valor por {{n}} cria a campanha com os valores; sem eles, 422')]
    public function testCriarComValores(): void
    {
        $tenant = $this->cenario();
        $modelo = $this->modelo($tenant, 'Olá, {{1}}. Sua audiência é {{2}}.');
        $this->contato($tenant, 'Maria Souza');

        $this->postar('/whatsapp/envios/campanhas', ['modelo' => $modelo->getId(), 'valores' => []], self::TOKEN);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Preencha cada campo do modelo.', $this->json()['erro']);

        $this->postar('/whatsapp/envios/campanhas', ['modelo' => $modelo->getId(), 'valores' => ['{nome}', ' amanhã às 14h ']], self::TOKEN);

        self::assertResponseIsSuccessful();
        self::assertSame('enviando', $this->json()['andamento']['situacao']);
        $campanha = $this->em->getRepository(CampanhaDoWhatsapp::class)->findOneBy(['tenant' => $tenant]);
        self::assertNotNull($campanha);
        self::assertSame(['{nome}', 'amanhã às 14h'], $campanha->getVariaveis());
    }

    #[TestDox('sem elegíveis: 422 com o texto do servidor, nada gravado')]
    public function testCriarSemElegiveis(): void
    {
        $tenant = $this->cenario();
        $modelo = $this->modelo($tenant);

        $this->postar('/whatsapp/envios/campanhas', ['modelo' => $modelo->getId()], self::TOKEN);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(CriarCampanhaDoWhatsappUseCase::NINGUEM_ELEGIVEL, $this->json()['erro']);
        self::assertSame(0, $this->em->getRepository(CampanhaDoWhatsapp::class)->count(['tenant' => $tenant]));
    }

    #[TestDox('agendar: data no futuro vira campanha agendada; data torta ou no passado, 422')]
    public function testAgendar(): void
    {
        $tenant = $this->cenario();
        $modelo = $this->modelo($tenant);
        $this->contato($tenant, 'Maria Souza');

        $this->postar('/whatsapp/envios/campanhas', ['modelo' => $modelo->getId(), 'agendadaPara' => '31/12/2099 09:30'], self::TOKEN);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(PedidoDaAbaDeEnvios::DATA_INVALIDA, $this->json()['erro']);

        $this->postar('/whatsapp/envios/campanhas', ['modelo' => $modelo->getId(), 'agendadaPara' => '2020-01-01T12:00:00.000Z'], self::TOKEN);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Escolha uma data e hora no futuro para agendar.', $this->json()['erro']);

        $quando = (new \DateTimeImmutable('+2 days'))->setTime(12, 30)->setTimezone(new \DateTimeZone('UTC'));
        $this->postar('/whatsapp/envios/campanhas', ['modelo' => $modelo->getId(), 'agendadaPara' => $quando->format('Y-m-d\TH:i:s.v\Z')], self::TOKEN);
        self::assertResponseIsSuccessful();
        $andamento = $this->json()['andamento'];
        self::assertSame('agendada', $andamento['situacao']);
        self::assertSame(1, $andamento['total']);
        self::assertNotNull($andamento['agendadaPara']);
        self::assertSame($quando->getTimestamp(), (new \DateTimeImmutable($andamento['agendadaPara']))->getTimestamp());
        // Outra agendada, em outro horário, passa; a repetida (mesmo modelo, valores e horário) é recusada; o envio
        // imediato não espera a agendada. Cancelar tira só a agendada pedida.
        $this->postar('/whatsapp/envios/campanhas', ['modelo' => $modelo->getId(), 'agendadaPara' => $quando->modify('+1 day')->format('Y-m-d\TH:i:s.v\Z')], self::TOKEN);
        self::assertResponseIsSuccessful();
        $this->postar('/whatsapp/envios/campanhas', ['modelo' => $modelo->getId(), 'agendadaPara' => $quando->format('Y-m-d\TH:i:s.v\Z')], self::TOKEN);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(CriarCampanhaDoWhatsappUseCase::REPETIDO, $this->json()['erro']);
        $this->postar('/whatsapp/envios/campanhas', ['modelo' => $modelo->getId()], self::TOKEN);
        self::assertResponseIsSuccessful();
        self::assertSame('enviando', $this->json()['andamento']['situacao']);

        $this->postar('/whatsapp/envios/campanhas/' . $andamento['id'] . '/cancelar', [], self::TOKEN);
        self::assertResponseIsSuccessful();
        self::assertSame('cancelada', $this->json()['andamento']['situacao']);
        self::assertSame(1, $this->em->getRepository(CampanhaDoWhatsapp::class)->count(['tenant' => $tenant, 'situacao' => SituacaoDaCampanha::Agendada]));
    }

    #[TestDox('acompanhar, pausar, retomar e cancelar pelo servidor; ação que não cabe dá 422')]
    public function testControlar(): void
    {
        $tenant = $this->cenario();
        $modelo = $this->modelo($tenant);
        $this->contato($tenant, 'Maria Souza');
        $this->postar('/whatsapp/envios/campanhas', ['modelo' => $modelo->getId()], self::TOKEN);
        $id = $this->json()['andamento']['id'];

        $this->client->request('GET', '/whatsapp/envios/campanhas/' . $id);
        self::assertSame('enviando', $this->json()['andamento']['situacao']);

        $this->postar('/whatsapp/envios/campanhas/' . $id . '/pausar', [], self::TOKEN);
        self::assertSame('pausada', $this->json()['andamento']['situacao']);
        $this->postar('/whatsapp/envios/campanhas/' . $id . '/pausar', [], self::TOKEN);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Só um envio em andamento pode ser pausado.', $this->json()['erro']);

        $this->postar('/whatsapp/envios/campanhas/' . $id . '/retomar', [], self::TOKEN);
        self::assertSame('enviando', $this->json()['andamento']['situacao']);

        $this->postar('/whatsapp/envios/campanhas/' . $id . '/cancelar', [], self::TOKEN);
        self::assertSame('cancelada', $this->json()['andamento']['situacao']);
        $this->em->clear();
        self::assertSame(SituacaoDaCampanha::Cancelada, $this->em->getRepository(CampanhaDoWhatsapp::class)->find($id)?->getSituacao());

        $this->postar('/whatsapp/envios/campanhas/' . $id . '/cancelar', [], 'TOKEN_outro');
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('outro escritório: o envio não existe para o primário de lá (consultar e cancelar)')]
    public function testOutroEscritorio(): void
    {
        $tenant = $this->cenario();
        $modelo = $this->modelo($tenant);
        $this->contato($tenant, 'Maria Souza');
        $this->postar('/whatsapp/envios/campanhas', ['modelo' => $modelo->getId()], self::TOKEN);
        $id = $this->json()['andamento']['id'];

        $this->cenario();
        $this->client->request('GET', '/whatsapp/envios/campanhas/' . $id);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Envio não encontrado.', $this->json()['erro']);
        $this->postar('/whatsapp/envios/campanhas/' . $id . '/cancelar', [], self::TOKEN);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(SituacaoDaCampanha::Enviando->value, $this->em->getConnection()->fetchOne('SELECT situacao FROM whatsapp_campanha WHERE id = ?', [$id]), 'o envio do outro escritório segue como estava');

        $this->client->request('GET', '/whatsapp/envios/previa?modelo=' . $modelo->getId());
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Modelo não encontrado.', $this->json()['erro']);
    }

    #[TestDox('enviar teste: vai ao telefone do escritório; sem o telefone cadastrado, 422 explicando onde cadastrar')]
    public function testTeste(): void
    {
        $tenant = $this->cenario();
        $modelo = $this->modelo($tenant);

        $this->postar('/whatsapp/envios/teste', ['modelo' => $modelo->getId(), 'valores' => []], self::TOKEN);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(EnviosDoWhatsappController::SEM_TELEFONE_DO_ESCRITORIO, $this->json()['erro']);
        self::assertCount(0, $this->meta->modelosEnviados);

        $tenant->setTelefone('(61) 99876-5432');
        $this->em->flush();
        $this->postar('/whatsapp/envios/teste', ['modelo' => $modelo->getId(), 'valores' => []], self::TOKEN);
        self::assertResponseIsSuccessful();
        self::assertSame(['ok' => true], $this->json());
        self::assertCount(1, $this->meta->modelosEnviados);
    }

    #[TestDox('importar: com a declaração, as contagens; sem a declaração ou sem a planilha, 422; sem token, 403')]
    public function testImportar(): void
    {
        $tenant = $this->cenario();
        $csv = "Nome;Telefone;Etiqueta;Consentimento;Origem do consentimento\nMaria;(61) 99999-0001;;sim;Contrato\nJoão;(61) 99999-0002;;não;\nSem fone;;;;\n";

        $this->importar($csv, '0', self::TOKEN);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(ImportarContatosDoWhatsappUseCase::SEM_DECLARACAO, $this->json()['erro']);

        $this->client->request('POST', '/whatsapp/envios/importar', ['declaracao' => '1'], [], ['HTTP_X_CSRF_TOKEN' => self::TOKEN, 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(EnviosDoWhatsappController::SEM_PLANILHA, $this->json()['erro']);

        $this->importar($csv, '1', 'TOKEN_outro');
        self::assertResponseStatusCodeSame(403);

        $this->importar($csv, '1', self::TOKEN);
        self::assertResponseIsSuccessful();
        $resultado = $this->json()['resultado'];
        self::assertSame([2, 0, 1], [$resultado['importados'], $resultado['jaExistiam'], $resultado['totalDeInvalidos']]);
        self::assertSame(2, $this->em->getRepository(ContatoDoWhatsapp::class)->count(['tenant' => $tenant]));
    }

    #[TestDox('planilhas: elegíveis, excluídos, contatos e modelo saem como CSV para baixar, com o nome do desenho')]
    public function testExportar(): void
    {
        $tenant = $this->cenario();
        $this->contato($tenant, 'Maria Souza');
        $hoje = (new \DateTimeImmutable())->format('Y-m-d');

        foreach (['elegiveis' => 'envio-elegiveis-' . $hoje . '.csv', 'excluidos' => 'envio-excluidos-' . $hoje . '.csv', 'contatos' => 'contatos-whatsapp-' . $hoje . '.csv', 'modelo' => 'modelo-importacao-whatsapp.csv'] as $tipo => $arquivo) {
            $this->client->request('GET', '/whatsapp/envios/exportar/' . $tipo);
            self::assertResponseIsSuccessful();
            $resposta = $this->client->getResponse();
            self::assertSame('text/csv; charset=utf-8', $resposta->headers->get('Content-Type'));
            self::assertSame('attachment; filename=' . $arquivo, $resposta->headers->get('Content-Disposition'));
        }
        $this->client->request('GET', '/whatsapp/envios/exportar/elegiveis');
        self::assertStringContainsString('Maria Souza', (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('colaborador com o módulo: 403 em toda rota da aba, sem dado')]
    public function testColaborador(): void
    {
        $tenant = $this->escritorio();
        $this->conexaoConectada($tenant);
        $modelo = $this->modelo($tenant);
        $this->contato($tenant, 'Maria Souza');
        $this->entrarComoColaborador($tenant);

        foreach (['/whatsapp/envios/previa', '/whatsapp/envios/exportar/elegiveis', '/whatsapp/envios/exportar/modelo'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
            self::assertStringNotContainsString('Maria', (string) $this->client->getResponse()->getContent());
        }
        $this->postar('/whatsapp/envios/campanhas', ['modelo' => $modelo->getId()], self::TOKEN);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->em->getRepository(CampanhaDoWhatsapp::class)->count(['tenant' => $tenant]));
    }

    private function cenario(): Tenant
    {
        $tenant = $this->escritorio();
        $this->conexaoConectada($tenant, 'PN' . uniqid(), 'WABA' . uniqid());
        $this->entrarComoPrimario($tenant);

        return $tenant;
    }

    private function modelo(Tenant $tenant, string $corpo = 'Olá, temos novidades no seu caso.'): ModeloDoWhatsapp
    {
        $modelo = ModeloDoWhatsapp::daMeta($tenant, '777' . random_int(100000, 999999), 'aviso_geral', 'pt_BR', CategoriaDoModelo::Utilidade, SituacaoDoModelo::Aprovado, $corpo, [], new \DateTimeImmutable());
        $this->em->persist($modelo);
        $this->em->flush();

        return $modelo;
    }

    private function contato(Tenant $tenant, string $nome): ContatoDoWhatsapp
    {
        $contato = new ContatoDoWhatsapp($tenant, TelefoneE164::deDigitos('55619' . (77770000 + ++$this->telefones)), null, new \DateTimeImmutable());
        $contato->definirNome($nome);
        $this->em->persist($contato);
        $this->em->flush();

        return $contato;
    }

    private function importar(string $csv, string $declaracao, string $token): void
    {
        $caminho = (string) tempnam(sys_get_temp_dir(), 'planilha');
        file_put_contents($caminho, $csv);
        $arquivo = new UploadedFile($caminho, 'contatos.csv', 'text/csv', null, true);
        $this->client->request('POST', '/whatsapp/envios/importar', ['declaracao' => $declaracao], ['planilha' => $arquivo], [
            'HTTP_X_CSRF_TOKEN' => $token,
            'HTTP_ACCEPT' => 'application/json',
        ]);
    }
}
