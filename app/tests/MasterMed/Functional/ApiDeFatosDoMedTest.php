<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Functional;

use App\MasterMed\Entity\MedConsumoDoMes;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Entity\MedSiteDoDia;
use App\MasterMed\Enum\EstadoDaIntegracao;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\OrigemDaVisita;
use App\MasterMed\Enum\SentidoDaIntegracao;
use App\MasterMed\Enum\SituacaoDoUsuario;
use App\MasterMed\Enum\ViaDoResultado;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedConsumoDoMesRepository;
use App\MasterMed\Repository\MedIntegracaoRepository;
use App\MasterMed\Repository\MedOrdemRepository;
use App\MasterMed\Repository\MedSiteDoDiaRepository;
use App\MasterMed\Repository\MedUsuarioRepository;
use App\MasterMed\Service\AssinaturaDoMed;
use App\MasterMed\Service\ChavesDaApiDeFatos;
use App\MasterMed\Service\RegistroDeSegurancaDoMed;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * API 1 do Master Med (spec master-med 7.0, 7.1 e 8; testes do PR 4 na seção 13): o Med manda fatos assinados, de
 * servidor para servidor. Assina com o segredo do .env.test e o relógio de agora. Cobre aceito, repetido, as recusas
 * da assinatura (sem gravar nada), as da lista fechada (mensagem inteira recusada, sem o valor), a regra de ordem, cada
 * família do espelho, os limites, o tamanho do corpo e a ausência de sessão.
 */
#[CoversNothing]
final class ApiDeFatosDoMedTest extends JusPrimeWebTestCase
{
    private const CAMINHO = '/api/med/v1/fatos';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    #[TestDox('no-store também no 404 e no 405 pedidos com o caminho codificado (/%61pi/med/...)')]
    public function testNoStoreComOCaminhoCodificado(): void
    {
        foreach (['/%61pi/med/v1/fatos' => 405, '/%61pi/med/nao-existe' => 404] as $caminho => $codigo) {
            $this->client->request('GET', $caminho);

            self::assertResponseStatusCodeSame($codigo, $caminho);
            self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'), $caminho);
        }
    }

    #[TestDox('1. conta.criada válida: 200 aceito, conta no espelho, recibo aceito, ligação ativa, no-store e sem cookie')]
    public function testContaCriada(): void
    {
        $idConta = $this->idNovo();

        $r = $this->enviarFato('conta.criada', $this->dadosDaConta($idConta, 'Dra. Ana'), $id = $this->uuid());

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['resultado' => 'aceito'], $r);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame([], $this->client->getResponse()->headers->getCookies(), 'a API não abre sessão');
        $conta = $this->conta($idConta);
        self::assertNotNull($conta);
        self::assertSame('Dra. Ana', $conta->getNomeDoMedico());
        self::assertSame(['falta_crm'], $conta->getMotivosDoSite());
        self::assertSame('2026-12-01', $conta->getCriadaEm()->format('Y-m-d'));
        $recibo = $this->recibo($id);
        self::assertSame(['aceito', null, 'conta.criada', 'med-1'], [$recibo['resultado'], $recibo['motivo'], $recibo['tipo'], $recibo['id_da_chave']]);
        self::assertSame($conta->getId(), $recibo['conta_id']);
        $integracao = $this->servico(MedIntegracaoRepository::class)->daChaveENoSentido('med-1', SentidoDaIntegracao::Fatos);
        self::assertSame(EstadoDaIntegracao::Ativa, $integracao?->getEstado());
        self::assertNotNull($integracao->getUltimoFatoEm());
    }

    #[TestDox('2. a mesma mensagem duas vezes: 200 repetido e uma linha só')]
    public function testMesmaMensagemDuasVezes(): void
    {
        $id = $this->uuid();
        $corpo = $this->corpo('conta.criada', $this->dadosDaConta($this->idNovo(), 'Dra. Ana'), $id);

        $this->enviar($corpo, $id);
        $r = $this->enviar($corpo, $id);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['resultado' => 'repetido'], $r);
        self::assertSame(1, $this->linhasDaMensagem($id));
    }

    #[TestDox('3. assinatura errada, chave desconhecida, instante 6 min atrás e à frente, cabeçalho faltando: 401 e nada gravado')]
    public function testAssinaturaInvalida(): void
    {
        $casos = [
            'assinatura errada' => ['assinatura' => str_repeat('a', 64)],
            'chave desconhecida' => ['chave' => 'med-9'],
            '6 min atrás' => ['instante' => gmdate('Y-m-d\TH:i:s\Z', time() - 360)],
            '6 min à frente' => ['instante' => gmdate('Y-m-d\TH:i:s\Z', time() + 360)],
            'sem a assinatura' => ['assinatura' => null],
            'sem a chave' => ['chave' => null],
        ];
        foreach ($casos as $nome => $mudanca) {
            $id = $this->uuid();
            $r = $this->enviar($this->corpo('conta.criada', $this->dadosDaConta($this->idNovo(), 'X'), $id), $id, $mudanca);

            self::assertSame(401, $this->client->getResponse()->getStatusCode(), $nome);
            self::assertSame('assinatura_invalida', $r['erro'], $nome);
            self::assertSame('Assinatura ausente, inválida ou fora da janela de tempo.', $r['mensagem'], $nome);
            self::assertSame(0, $this->linhasDaMensagem($id), $nome . ': 401 nunca grava o recibo');
            $this->assertSemCache($nome);
        }
    }

    #[TestDox('4. o par 2 de chaves (med-2) também aceita')]
    public function testParDois(): void
    {
        $id = $this->uuid();
        $segredo2 = $this->ambiente('MED_FATOS_SEGREDO_2');

        $r = $this->enviar($this->corpo('conta.criada', $this->dadosDaConta($this->idNovo(), 'Dr. Beto'), $id), $id, ['chave' => 'med-2'], $segredo2);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('aceito', $r['resultado']);
        self::assertSame('med-2', $this->recibo($id)['id_da_chave']);
    }

    #[TestDox('5. campo proibido a mais: 422 campo_proibido, nada no espelho, recibo recusado sem o valor')]
    public function testCampoProibido(): void
    {
        $idConta = $this->idNovo();
        $id = $this->uuid();

        $r = $this->enviarFato('conta.criada', $this->dadosDaConta($idConta, 'Dra. Ana') + ['cpf' => '12345678909'], $id);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('campo_proibido', $r['erro']);
        self::assertStringNotContainsString("\u{2014}", $r['mensagem'], 'sem travessão');
        self::assertNull($this->conta($idConta), 'a mensagem inteira é recusada');
        $recibo = $this->recibo($id);
        self::assertSame(['recusado', 'campo_proibido:cpf', 'conta.criada'], [$recibo['resultado'], $recibo['motivo'], $recibo['tipo']]);
        self::assertStringNotContainsString('12345678909', implode('|', array_map('strval', $recibo)));
        self::assertNull($this->servico(MedIntegracaoRepository::class)->daChaveENoSentido('med-1', SentidoDaIntegracao::Fatos), 'recusa não ativa a ligação');
    }

    #[TestDox('5b. o registro de segurança leva status, motivo, chave e mensagem; nunca o valor, o corpo nem a assinatura')]
    public function testRegistroDeSeguranca(): void
    {
        $registros = new class () extends AbstractLogger {
            /** @var list<array{0: string, 1: array<array-key, mixed>}> */
            public array $linhas = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->linhas[] = [(string) $message, $context];
            }
        };
        $this->client->disableReboot();
        static::getContainer()->set(RegistroDeSegurancaDoMed::class, new RegistroDeSegurancaDoMed($registros));

        $this->enviarFato('conta.criada', $this->dadosDaConta($this->idNovo(), 'A') + ['cpf' => '12345678909'], $id = $this->uuid());
        $this->enviar('{"x":"segredo-do-corpo"}', $id2 = $this->uuid(), ['assinatura' => str_repeat('b', 64)]);

        self::assertCount(2, $registros->linhas);
        [$mensagem, $contexto] = $registros->linhas[0];
        self::assertSame('med_api.fato_recusado', $mensagem);
        self::assertSame(422, $contexto['status']);
        self::assertSame('campo_proibido:cpf', $contexto['motivo']);
        self::assertSame(['med-1', $id], [$contexto['idDaChave'], $contexto['idDaMensagem']]);
        self::assertSame(['status' => 401, 'motivo' => 'assinatura_errada', 'idDaChave' => 'med-1', 'ip' => '127.0.0.1', 'idDaMensagem' => $id2], $registros->linhas[1][1]);
        $tudo = (string) json_encode($registros->linhas);
        self::assertStringNotContainsString('12345678909', $tudo);
        self::assertStringNotContainsString('segredo-do-corpo', $tudo);
        self::assertStringNotContainsString(str_repeat('b', 64), $tudo);
    }

    #[TestDox('6. campo desconhecido: 422 campo_desconhecido; campo faltando: 422 campo_ausente')]
    public function testCampoDesconhecidoEAusente(): void
    {
        $r = $this->enviarFato('conta.criada', $this->dadosDaConta($this->idNovo(), 'A') + ['apelido' => 'Aninha'], $id = $this->uuid());
        self::assertResponseStatusCodeSame(422);
        self::assertSame('campo_desconhecido', $r['erro']);
        self::assertSame('campo_desconhecido:apelido', $this->recibo($id)['motivo']);
        $this->assertSemCache('422');

        $dados = $this->dadosDaConta($this->idNovo(), 'A');
        unset($dados['questionario']);
        $r = $this->enviarFato('conta.criada', $dados, $id = $this->uuid());
        self::assertResponseStatusCodeSame(422);
        self::assertSame('campo_ausente', $r['erro']);
        self::assertSame('campo_ausente:questionario', $this->recibo($id)['motivo']);
    }

    #[TestDox('7. fato mais velho não sobrescreve: o nome continua o novo e o recibo diz mais_velho')]
    public function testFatoMaisVelho(): void
    {
        $idConta = $this->idNovo();
        $this->enviarFato('conta.criada', $this->dadosDaConta($idConta, 'Nome Novo'), $this->uuid(), time() - 10);

        $r = $this->enviarFato('conta.atualizada', $this->dadosDaConta($idConta, 'Nome Velho'), $id = $this->uuid(), time() - 60);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('aceito', $r['resultado']);
        self::assertSame('Nome Novo', $this->conta($idConta)?->getNomeDoMedico());
        self::assertSame('mais_velho', $this->recibo($id)['motivo']);

        $this->enviarFato('conta.atualizada', $this->dadosDaConta($idConta, 'Nome Mais Novo'), $this->uuid(), time());
        self::assertSame('Nome Mais Novo', $this->conta($idConta)?->getNomeDoMedico(), 'o mais novo aplica o retrato inteiro');
    }

    #[TestDox('8. usuario.criado aplica; usuário de conta desconhecida: aceito conta_desconhecida e nada criado')]
    public function testUsuario(): void
    {
        $conta = $this->contaNoEspelho();
        $this->enviarFato('usuario.criado', $this->dadosDoUsuario(34, $conta->getIdNoMed()), $this->uuid());
        $this->enviarFato('usuario.removido', ['situacao' => 'removido'] + $this->dadosDoUsuario(34, $conta->getIdNoMed()), $this->uuid());

        $usuario = $this->servico(MedUsuarioRepository::class)->daContaPeloIdNoMed($this->conta($conta->getIdNoMed()) ?? $conta, 34);
        self::assertSame('Ana Exemplo', $usuario?->getNome());
        self::assertSame(SituacaoDoUsuario::Removido, $usuario->getSituacao(), 'removido fica na tabela, com a situação');

        $idDesconhecida = $this->idNovo();
        $r = $this->enviarFato('usuario.criado', $this->dadosDoUsuario(35, $idDesconhecida), $id = $this->uuid());
        self::assertResponseStatusCodeSame(200);
        self::assertSame('aceito', $r['resultado']);
        self::assertSame('conta_desconhecida', $this->recibo($id)['motivo']);
        self::assertNull($this->conta($idDesconhecida));
        self::assertSame(0, (int) $this->conexao()->fetchOne('SELECT COUNT(*) FROM med_usuario WHERE id_no_med = 35'));
    }

    #[TestDox('9. consumo.do_mes cria a linha do mês e atualiza os limites da conta; mês antigo não desfaz o limite')]
    public function testConsumo(): void
    {
        $conta = $this->contaNoEspelho();

        $r = $this->enviarFato('consumo.do_mes', $this->dadosDoConsumo($conta->getIdNoMed(), '2026-11', 7, 5_000_000_000, 3), $this->uuid());

        self::assertResponseStatusCodeSame(200);
        self::assertSame('aceito', $r['resultado']);
        $daConta = $this->conta($conta->getIdNoMed());
        self::assertNotNull($daConta);
        $consumo = $this->servico(MedConsumoDoMesRepository::class)->daContaNoMes($daConta, '2026-11');
        self::assertInstanceOf(MedConsumoDoMes::class, $consumo);
        self::assertSame(7, $consumo->getAtendimentos());
        self::assertSame(5_000_000_000, $daConta->getLimiteDeArmazenamento());
        self::assertSame(3, $daConta->getLimiteDeUsuarios());

        $this->enviarFato('consumo.do_mes', $this->dadosDoConsumo($conta->getIdNoMed(), '2026-10', 1, 1_000, 1), $this->uuid());
        $daConta = $this->conta($conta->getIdNoMed());
        self::assertSame(5_000_000_000, $daConta?->getLimiteDeArmazenamento(), 'mês anterior não troca o limite de hoje');
        self::assertSame(3, $daConta->getLimiteDeUsuarios());
    }

    #[TestDox('10. ordem.confirmada muda uma ordem pendente para confirmada, pela via do fato')]
    public function testOrdemConfirmada(): void
    {
        $conta = $this->contaNoEspelho();
        $idDaOrdem = $this->uuid();
        $em = $this->servico(EntityManagerInterface::class);
        $em->persist(new MedOrdem($idDaOrdem, 'conta.suspender', 'Master Teste', new \DateTimeImmutable('-1 hour'), new \DateTimeImmutable('+1 day'), $em->find(MedConta::class, $conta->getId())));
        $em->flush();

        $r = $this->enviarFato('ordem.confirmada', ['ordem' => $idDaOrdem, 'tipo' => 'conta.suspender', 'conta' => $conta->getIdNoMed(), 'motivo' => null], $id = $this->uuid());

        self::assertResponseStatusCodeSame(200);
        self::assertSame('aceito', $r['resultado']);
        $this->servico(EntityManagerInterface::class)->clear();
        $ordem = $this->servico(MedOrdemRepository::class)->porIdDaOrdem($idDaOrdem);
        self::assertSame(EstadoDaOrdem::Confirmada, $ordem?->getEstado());
        self::assertSame(ViaDoResultado::Fato, $ordem->getResultadoVia());
        self::assertNotNull($ordem->getRespondidaEm());
        self::assertNull($this->recibo($id)['motivo']);
    }

    #[TestDox('10b. site.visitas_do_dia cria a linha da conta, dia e origem; fato mais velho é descartado; o mais novo substitui')]
    public function testVisitasDoDia(): void
    {
        $conta = $this->contaNoEspelho();
        $dados = ['conta' => $conta->getIdNoMed(), 'dia' => self::diaDasVisitas(), 'origem' => 'instagram', 'visitas' => 40, 'contatos' => 3];
        $agora = time();

        $r = $this->enviarFato('site.visitas_do_dia', $dados, $this->uuid(), $agora - 100);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('aceito', $r['resultado']);
        $linha = $this->linhaDeVisitas($conta->getIdNoMed());
        self::assertSame([40, 3], [$linha?->getVisitas(), $linha?->getContatos()]);

        $this->enviarFato('site.visitas_do_dia', ['visitas' => 99] + $dados, $id = $this->uuid(), $agora - 500);
        self::assertSame('mais_velho', $this->recibo($id)['motivo']);
        self::assertSame(40, $this->linhaDeVisitas($conta->getIdNoMed())?->getVisitas(), 'o mais velho não sobrescreve');

        $this->enviarFato('site.visitas_do_dia', ['visitas' => 55, 'contatos' => 6] + $dados, $this->uuid(), $agora - 10);
        $nova = $this->linhaDeVisitas($conta->getIdNoMed());
        self::assertSame([55, 6], [$nova?->getVisitas(), $nova?->getContatos()]);
        self::assertSame(1, $this->servico(Connection::class)->fetchOne('SELECT COUNT(*) FROM med_site_do_dia'), 'uma linha por conta, dia e origem');
    }

    #[TestDox('10c. site.visitas_do_dia de conta desconhecida: aceito conta_desconhecida e nada criado; outro tipo site.* segue sem espelho')]
    public function testVisitasContaDesconhecidaEOutroTipoSite(): void
    {
        $this->enviarFato('site.visitas_do_dia', ['conta' => 987654, 'dia' => self::diaDasVisitas(), 'origem' => 'site', 'visitas' => 1, 'contatos' => 0], $id = $this->uuid());

        self::assertResponseStatusCodeSame(200);
        self::assertSame('conta_desconhecida', $this->recibo($id)['motivo']);
        self::assertSame(0, $this->servico(Connection::class)->fetchOne('SELECT COUNT(*) FROM med_site_do_dia'));
    }

    #[TestDox('11. chamado.aberto válido: 200 aceito, o chamado entra no espelho (sem motivo)')]
    public function testChamadoSemEspelho(): void
    {
        $conta = $this->contaNoEspelho();
        $dados = [
            'id' => 1, 'conta' => $conta->getIdNoMed(), 'tipo' => 'duvida', 'assunto' => 'Como publicar', 'abertoEm' => gmdate('Y-m-d\TH:i:s\Z'),
            'situacao' => 'em_analise', 'minutos' => null, 'valorDaHoraCentavos' => null, 'aprovadoEm' => null,
        ];

        $r = $this->enviarFato('chamado.aberto', $dados, $id = $this->uuid());

        self::assertResponseStatusCodeSame(200);
        self::assertSame('aceito', $r['resultado']);
        self::assertSame([null, $conta->getId()], [$this->recibo($id)['motivo'], $this->recibo($id)['conta_id']]);
        self::assertSame(1, (int) $this->servico(Connection::class)->fetchOne('SELECT COUNT(*) FROM med_chamado WHERE id_no_med = 1'));
    }

    #[TestDox('11b. artigo.enviado válido: 200 aceito, o artigo entra no espelho (sem motivo); o rascunho entra também, só a tela o esconde')]
    public function testArtigoEntraNoEspelho(): void
    {
        $conta = $this->contaNoEspelho();
        $dados = [
            'id' => 7, 'conta' => $conta->getIdNoMed(), 'titulo' => 'Primeira consulta', 'autor' => 'Dra. Autora', 'data' => '2026-12-06',
            'resultadoDaConferencia' => 'a_revisar', 'motivo' => null, 'situacao' => 'em_conferencia',
        ];

        $r = $this->enviarFato('artigo.enviado', $dados, $id = $this->uuid());

        self::assertResponseStatusCodeSame(200);
        self::assertSame('aceito', $r['resultado']);
        self::assertSame([null, $conta->getId()], [$this->recibo($id)['motivo'], $this->recibo($id)['conta_id']]);
        self::assertSame('em_conferencia', $this->servico(Connection::class)->fetchOne('SELECT situacao FROM med_artigo WHERE id_no_med = 7'));

        $this->enviarFato('artigo.atualizado', ['id' => 8, 'situacao' => 'rascunho', 'resultadoDaConferencia' => null] + $dados, $outro = $this->uuid());
        self::assertSame([null, 'rascunho'], [$this->recibo($outro)['motivo'], $this->servico(Connection::class)->fetchOne('SELECT situacao FROM med_artigo WHERE id_no_med = 8')]);
    }

    #[TestDox('12. id do corpo diferente do cabeçalho: 422 corpo_invalido; tipo inscricao.atualizada: 422 tipo_desconhecido')]
    public function testEnvelope(): void
    {
        $id = $this->uuid();
        $r = $this->enviar($this->corpo('conta.criada', $this->dadosDaConta($this->idNovo(), 'A'), $this->uuid()), $id);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('corpo_invalido', $r['erro']);
        self::assertSame('corpo_invalido:id', $this->recibo($id)['motivo']);

        $r = $this->enviarFato('inscricao.atualizada', ['conta' => 1], $id = $this->uuid());
        self::assertResponseStatusCodeSame(422);
        self::assertSame('tipo_desconhecido', $r['erro']);
        self::assertSame(['tipo_desconhecido:tipo', 'inscricao.atualizada'], [$this->recibo($id)['motivo'], $this->recibo($id)['tipo']]);

        $r = $this->enviar('isto não é json', $id = $this->uuid());
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['corpo_invalido:corpo', 'desconhecido'], [$this->recibo($id)['motivo'], $this->recibo($id)['tipo']]);
    }

    #[TestDox('13. acima do limite por endereço: 429 limite_de_pedidos com Retry-After')]
    public function testLimites(): void
    {
        $this->limiteReal('limiter.med_fatos_ip', 2);
        $this->enviarFato('conta.criada', $this->dadosDaConta($this->idNovo(), 'A'), $this->uuid());
        $this->enviarFato('conta.criada', $this->dadosDaConta($this->idNovo(), 'B'), $this->uuid());
        self::assertResponseStatusCodeSame(200);

        $r = $this->enviarFato('conta.criada', $this->dadosDaConta($this->idNovo(), 'C'), $id = $this->uuid());

        self::assertResponseStatusCodeSame(429);
        self::assertSame('limite_de_pedidos', $r['erro']);
        self::assertMatchesRegularExpression('/^[1-9]\d*$/', (string) $this->client->getResponse()->headers->get('Retry-After'));
        $this->assertSemCache('429');
        self::assertSame(0, $this->linhasDaMensagem($id));
    }

    #[TestDox('13b. a cota por chave só conta assinatura válida: acima dela, 429 limite_de_pedidos')]
    public function testLimitePorChave(): void
    {
        $this->limiteReal('limiter.med_fatos_chave', 2);
        $this->enviarFato('conta.criada', $this->dadosDaConta($this->idNovo(), 'X'), $this->uuid());
        self::assertResponseStatusCodeSame(200);
        $this->enviar('{}', $this->uuid(), ['chave' => 'med-9']);
        self::assertResponseStatusCodeSame(401);
        $this->enviarFato('conta.criada', $this->dadosDaConta($this->idNovo(), 'D'), $this->uuid());
        self::assertResponseStatusCodeSame(200);
        $r = $this->enviarFato('conta.criada', $this->dadosDaConta($this->idNovo(), 'E'), $this->uuid());
        self::assertResponseStatusCodeSame(429);
        self::assertSame('limite_de_pedidos', $r['erro']);
    }

    #[TestDox('14. corpo acima de 65536 bytes: 413 corpo_muito_grande, nada gravado')]
    public function testCorpoGrande(): void
    {
        $id = $this->uuid();
        $corpo = $this->corpo('conta.criada', $this->dadosDaConta($this->idNovo(), 'A'), $id);
        $corpo = substr($corpo, 0, -1) . ',"x":"' . str_repeat('a', 65536) . '"}';

        $r = $this->enviar($corpo, $id);

        self::assertResponseStatusCodeSame(413);
        self::assertSame('corpo_muito_grande', $r['erro']);
        $this->assertSemCache('413');
        self::assertSame(0, $this->linhasDaMensagem($id));
    }

    #[TestDox('14b. Content-Length declarado acima de 65536: 413 antes de ler o corpo')]
    public function testCorpoGrandeDeclarado(): void
    {
        $this->client->request('POST', self::CAMINHO, [], [], ['CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => '70000'], '{}');

        self::assertResponseStatusCodeSame(413);
        $this->assertSemCache('413 declarado');
    }

    #[TestDox('15. sem nenhum segredo configurado: 401 e nada gravado')]
    public function testSemSegredo(): void
    {
        static::getContainer()->set(ChavesDaApiDeFatos::class, new ChavesDaApiDeFatos(null, null, null, null));
        $id = $this->uuid();

        $r = $this->enviar($this->corpo('conta.criada', $this->dadosDaConta($this->idNovo(), 'A'), $id), $id);

        self::assertResponseStatusCodeSame(401);
        self::assertSame('assinatura_invalida', $r['erro']);
        self::assertSame(0, $this->linhasDaMensagem($id));
    }

    #[TestDox('16. GET na rota: 405 e nenhuma sessão aberta')]
    public function testGet(): void
    {
        $this->client->request('GET', self::CAMINHO);

        self::assertResponseStatusCodeSame(405);
        self::assertSame([], $this->client->getResponse()->headers->getCookies());
        $this->assertSemCache('405 do roteador, fora do controller');
    }

    #[TestDox('17. quebra de linha no fim de um campo com formato fechado (uf "SP\\n") é 422 valor_invalido, não 500')]
    public function testQuebraDeLinhaNoFimDoFormato(): void
    {
        $dados = ['uf' => "SP\n"] + $this->dadosDaConta($this->idNovo(), 'A');

        $r = $this->enviarFato('conta.criada', $dados, $id = $this->uuid());

        self::assertResponseStatusCodeSame(422);
        self::assertSame('valor_invalido', $r['erro']);
        self::assertSame('valor_invalido:uf', $this->recibo($id)['motivo']);
    }

    #[TestDox('18. ordem.confirmada que cita outra conta não muda a ordem: aceito com o motivo conta_divergente')]
    public function testOrdemDeOutraConta(): void
    {
        $conta = $this->contaNoEspelho();
        $outra = $this->contaNoEspelho();
        $idDaOrdem = $this->uuid();
        $em = $this->servico(EntityManagerInterface::class);
        $em->persist(new MedOrdem($idDaOrdem, 'conta.suspender', 'Master Teste', new \DateTimeImmutable('-1 hour'), new \DateTimeImmutable('+1 day'), $em->find(MedConta::class, $conta->getId())));
        $em->flush();

        $r = $this->enviarFato('ordem.confirmada', ['ordem' => $idDaOrdem, 'tipo' => 'conta.suspender', 'conta' => $outra->getIdNoMed(), 'motivo' => null], $id = $this->uuid());

        self::assertResponseStatusCodeSame(200);
        self::assertSame('aceito', $r['resultado']);
        self::assertSame('conta_divergente', $this->recibo($id)['motivo']);
        $this->servico(EntityManagerInterface::class)->clear();
        self::assertSame(EstadoDaOrdem::Pendente, $this->servico(MedOrdemRepository::class)->porIdDaOrdem($idDaOrdem)?->getEstado());
    }

    private function assertSemCache(string $caso): void
    {
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'), $caso);
    }

    /** @param array<string, mixed> $dados @return array<string, mixed> */
    private function enviarFato(string $tipo, array $dados, string $id, ?int $aconteceuEm = null): array
    {
        return $this->enviar($this->corpo($tipo, $dados, $id, $aconteceuEm), $id);
    }

    /** @param array<string, mixed> $dados */
    private function corpo(string $tipo, array $dados, string $id, ?int $aconteceuEm = null): string
    {
        $envelope = ['versao' => 1, 'id' => $id, 'tipo' => $tipo, 'aconteceuEm' => gmdate('Y-m-d\TH:i:s\Z', $aconteceuEm ?? time()), 'dados' => $dados];

        return (string) json_encode($envelope, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * Assina e envia. `$mudanca` troca (ou tira, com null) um cabeçalho depois de assinar.
     *
     * @param array<string, string|null> $mudanca
     *
     * @return array<string, mixed>
     */
    private function enviar(string $corpo, string $id, array $mudanca = [], ?string $segredo = null): array
    {
        $instante = $mudanca['instante'] ?? gmdate('Y-m-d\TH:i:s\Z');
        $assinatura = (new AssinaturaDoMed())->assinar($instante, $id, 'POST', self::CAMINHO, $corpo, $segredo ?? $this->ambiente('MED_FATOS_SEGREDO'));
        $cabecalhos = array_merge(['chave' => 'med-1', 'instante' => $instante, 'mensagem' => $id, 'assinatura' => $assinatura], $mudanca);
        $servidor = ['CONTENT_TYPE' => 'application/json'];
        foreach ($cabecalhos as $nome => $valor) {
            if ($valor !== null) {
                $servidor['HTTP_X_BLUEJUS_' . strtoupper($nome)] = $valor;
            }
        }
        $this->client->request('POST', self::CAMINHO, [], [], $servidor, $corpo);

        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /** @return array<string, mixed> */
    private function dadosDaConta(int $id, string $nome): array
    {
        return [
            'id' => $id, 'nomeDoMedico' => $nome, 'especialidade' => 'Cardiologia', 'cidade' => 'Maceió', 'uf' => 'AL',
            'modalidade' => 'presencial', 'agenda' => 'aberta', 'enderecoDoSite' => null, 'situacaoDoSite' => 'retido',
            'motivosDoSite' => ['falta_crm'], 'situacaoDaConta' => 'em_teste', 'questionario' => 40,
            'criadaEm' => '2026-12-01', 'ultimoAcesso' => '2026-12-10',
        ];
    }

    /** @return array<string, mixed> */
    private function dadosDoUsuario(int $id, int $conta): array
    {
        return ['id' => $id, 'conta' => $conta, 'nome' => 'Ana Exemplo', 'papel' => 'secretaria', 'situacao' => 'ativo'];
    }

    /** @return array<string, mixed> */
    private function dadosDoConsumo(int $conta, string $mes, int $atendimentos, int $limiteDeArmazenamento, int $limiteDeUsuarios): array
    {
        return [
            'conta' => $conta, 'mes' => $mes, 'atendimentos' => $atendimentos, 'documentos' => 2, 'armazenamentoUsadoBytes' => 1_000,
            'armazenamentoLimiteBytes' => $limiteDeArmazenamento, 'usuarios' => 2, 'limiteDeUsuarios' => $limiteDeUsuarios,
        ];
    }

    /** Uma conta já no espelho, gravada direto (o fato de conta tem o próprio teste). */
    private function contaNoEspelho(): MedConta
    {
        $agora = new \DateTimeImmutable('-1 day');
        $conta = new MedConta($this->idNovo(), new \DateTimeImmutable('2026-12-01'), $agora, $agora, $agora, nomeDoMedico: 'Dra. Espelho');
        $em = $this->servico(EntityManagerInterface::class);
        $em->persist($conta);
        $em->flush();

        return $conta;
    }

    private static function diaDasVisitas(): string
    {
        return gmdate('Y-m-d', time() - 5 * 86400);
    }

    private function linhaDeVisitas(int $idNoMed): ?MedSiteDoDia
    {
        $conta = $this->conta($idNoMed);

        return $conta === null ? null : $this->servico(MedSiteDoDiaRepository::class)->daContaNoDia($conta, new \DateTimeImmutable(self::diaDasVisitas()), OrigemDaVisita::Instagram);
    }

    private function conta(int $idNoMed): ?MedConta
    {
        $this->servico(EntityManagerInterface::class)->clear();

        return $this->servico(MedContaRepository::class)->porIdNoMed('med', $idNoMed);
    }

    /** @return array<string, mixed> */
    private function recibo(string $idDaMensagem): array
    {
        $linha = $this->conexao()->fetchAssociative('SELECT * FROM med_fato_recebido WHERE id_da_mensagem = ?', [$idDaMensagem]);
        self::assertIsArray($linha, 'recibo não gravado');

        return $linha;
    }

    private function linhasDaMensagem(string $idDaMensagem): int
    {
        return (int) $this->conexao()->fetchOne('SELECT COUNT(*) FROM med_fato_recebido WHERE id_da_mensagem = ?', [$idDaMensagem]);
    }

    /**
     * O pool `cache.rate_limiter` do teste é zerado a cada requisição; aqui o limitador é o de verdade, com a mesma
     * política da configuração, sobre um armazenamento em memória que sobrevive às requisições deste teste.
     */
    private function limiteReal(string $servico, int $limite): void
    {
        $this->client->disableReboot();
        static::getContainer()->set($servico, new RateLimiterFactory(
            ['id' => $servico, 'policy' => 'sliding_window', 'limit' => $limite, 'interval' => '1 minute'],
            new InMemoryStorage(),
        ));
    }

    private function conexao(): Connection
    {
        return $this->servico(Connection::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $classe
     *
     * @return T
     */
    private function servico(string $classe): object
    {
        $servico = static::getContainer()->get($classe);
        self::assertInstanceOf($classe, $servico);

        return $servico;
    }

    private function ambiente(string $nome): string
    {
        $valor = $_ENV[$nome] ?? $_SERVER[$nome] ?? getenv($nome);
        self::assertIsString($valor);
        self::assertNotSame('', $valor);

        return $valor;
    }

    /** Um id no Med que não colide com outro teste (a suíte roda no mesmo banco, com rollback). */
    private function idNovo(): int
    {
        return random_int(100_000, 2_000_000_000);
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
