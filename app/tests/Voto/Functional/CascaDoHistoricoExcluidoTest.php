<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Tests\Functional\JusPrimeWebTestCase;
use App\Voto\Entity\Assembleia;
use App\Voto\EventListener\BarreiraDoHistoricoExcluidoListener;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\UseCase\GerarDocumentoDeAuditoriaUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * As rotas da casca (spec voto-excluir-historico-0912, §7, tabela "Rotas da casca"): TODA rota `voto_assembleia_*` com
 * `{id}` está em uma das listas da {@see BarreiraDoHistoricoExcluidoListener} (com o motivo), e cada rota que recusa
 * responde, contra uma casca de verdade, com o aviso "O histórico desta assembleia foi excluído." (tela) ou 409 (dados).
 * Rota nova sem decisão faz este teste falhar.
 */
#[CoversClass(BarreiraDoHistoricoExcluidoListener::class)]
#[CoversClass(GerarDocumentoDeAuditoriaUseCase::class)]
#[Group('voto')]
final class CascaDoHistoricoExcluidoTest extends JusPrimeWebTestCase
{
    use ComHistoricoExcluidoDoVoto;
    use ComPessoasDoEscritorioDoVoto;
    use Factories;

    private const AVISO = 'O histórico desta assembleia foi excluído.';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
    }

    #[TestDox('Toda rota voto_assembleia_* com {id} está em uma lista (recusa ou continua), com motivo; as listas só citam rotas que existem')]
    public function testTodaRotaComIdTemDecisao(): void
    {
        $recusam = BarreiraDoHistoricoExcluidoListener::ROTAS_QUE_RECUSAM;
        $continuam = BarreiraDoHistoricoExcluidoListener::ROTAS_QUE_CONTINUAM;
        $comId = array_keys(self::rotasComId());

        self::assertNotEmpty($comId);
        self::assertSame([], array_values(array_diff($comId, array_keys($recusam), array_keys($continuam))), 'rota com {id} sem decisão na tabela "Rotas da casca"');
        self::assertSame([], array_values(array_diff(array_keys($recusam + $continuam), $comId)), 'a lista cita rota que não existe (ou sem {id})');
        self::assertSame([], array_values(array_intersect(array_keys($recusam), array_keys($continuam))), 'rota nas duas listas');
        foreach ($recusam + $continuam as $rota => $motivo) {
            self::assertGreaterThan(10, mb_strlen(trim($motivo)), $rota . ' sem motivo');
        }
    }

    #[TestDox('Contra uma casca, cada rota que recusa responde com o aviso (tela) ou 409 (dados ao vivo), sem chegar ao controller')]
    public function testCadaRotaQueRecusaAvisa(): void
    {
        $this->prepararEscritorioDoVoto();
        $gestor = $this->primario();
        $casca = $this->encerradaComHistorico($this->escritorio, 'AGO Rotas');
        $this->excluirPeloUseCase($casca, $gestor);
        $this->logarComTenant($this->client, $gestor, $this->escritorio);
        $parametros = $this->parametros($casca);

        $rotas = self::rotasComId();
        foreach (array_keys(BarreiraDoHistoricoExcluidoListener::ROTAS_QUE_RECUSAM) as $nome) {
            $rota = $rotas[$nome];
            $metodo = $rota->getMethods()[0] ?? 'GET';
            $caminho = $this->caminho($rota, $parametros);
            $this->client->request($metodo, $caminho, ['_token' => 'qualquer']);
            $resposta = $this->client->getResponse();
            if (\in_array($nome, ['voto_assembleia_assistir_dados', 'voto_assembleia_telao_dados', 'voto_assembleia_unidades_andamento'], true)) {
                self::assertSame(409, $resposta->getStatusCode(), $nome);
                self::assertSame(self::AVISO, json_decode((string) $resposta->getContent(), true)['mensagem'] ?? null, $nome);
                continue;
            }
            self::assertTrue($resposta->isRedirect('/voto?aba=ges#assembleia-' . $casca->getId()), $nome . ' ' . $metodo . ' ' . $caminho . ': ' . $resposta->getStatusCode());
            $tela = $this->client->followRedirect();
            self::assertSame(self::AVISO, trim($tela->filter('.voto-toast')->first()->text()), $nome);
        }
        self::assertSame(1, $this->contagens((int) $casca->getId())['assembleia'], 'a casca continua lá');
    }

    #[TestDox('As gravações também recusam pelo método rico: a pauta da casca não abre, nem muda de prazo, nem é retirada')]
    public function testMetodoRicoRecusa(): void
    {
        $this->prepararEscritorioDoVoto();
        $gestor = $this->primario();
        $casca = $this->encerradaComHistorico($this->escritorio, 'AGO Rica');
        $this->excluirPeloUseCase($casca, $gestor);
        $this->em->clear();
        $recarregada = $this->em->getRepository(Assembleia::class)->find($casca->getId());
        self::assertInstanceOf(Assembleia::class, $recarregada);
        $pauta = $this->primeiraPauta($recarregada);

        foreach ([
            'abrir' => static fn () => $pauta->abrir('Mesa', 1, null),
            'retirar' => static fn () => $pauta->retirarDePauta('Teste', 'Mesa'),
            'cancelar' => static fn () => $pauta->cancelar('Teste', 'Mesa'),
        ] as $acao => $fazer) {
            try {
                $fazer();
                self::fail($acao . ' devia recusar na casca.');
            } catch (OperacaoInvalidaNaAssembleiaException $e) {
                self::assertSame(self::AVISO, $e->getMessage(), $acao);
            }
        }
    }

    #[TestDox('O documento de auditoria da pauta da casca recusa também no UseCase, com o aviso, sem passar pela rota')]
    public function testDocumentoDeAuditoriaRecusaNoUseCase(): void
    {
        $this->prepararEscritorioDoVoto();
        $gestor = $this->primario();
        $casca = $this->encerradaComHistorico($this->escritorio, 'AGO Auditoria');
        $this->excluirPeloUseCase($casca, $gestor);
        $this->em->clear();
        $recarregada = $this->em->getRepository(Assembleia::class)->find($casca->getId());
        self::assertInstanceOf(Assembleia::class, $recarregada);

        try {
            static::getContainer()->get(GerarDocumentoDeAuditoriaUseCase::class)
                ->executar($recarregada->getTenant(), (int) $casca->getId(), (int) $this->primeiraPauta($recarregada)->getId(), $gestor, 'Comissão do Teste');
            self::fail('O documento de auditoria devia recusar na casca.');
        } catch (OperacaoInvalidaNaAssembleiaException $e) {
            self::assertSame(self::AVISO, $e->getMessage());
        }
    }

    /** @return array<string, Route> as rotas voto_assembleia_* com {id} */
    private static function rotasComId(): array
    {
        $router = static::getContainer()->get(RouterInterface::class);
        $rotas = [];
        foreach ($router->getRouteCollection()->all() as $nome => $rota) {
            if (str_starts_with($nome, 'voto_assembleia_') && str_contains($rota->getPath(), '{id}')) {
                $rotas[$nome] = $rota;
            }
        }

        return $rotas;
    }

    /** @return array<string, string> valores válidos para as variáveis das rotas: a casca, a pauta que ficou e o resto fictício */
    private function parametros(Assembleia $casca): array
    {
        $this->em->clear();
        $recarregada = $this->em->getRepository(Assembleia::class)->find($casca->getId());
        self::assertInstanceOf(Assembleia::class, $recarregada);

        return [
            'id' => (string) $casca->getId(),
            'pauta' => (string) $this->primeiraPauta($recarregada)->getId(),
            'unidade' => '999999999',
            'ocorrencia' => '999999999',
            'passo' => '2',
            'formato' => 'pdf',
            'direcao' => 'cima',
            'nome' => str_repeat('a', 32),
        ];
    }

    /** @param array<string, string> $parametros */
    private function caminho(Route $rota, array $parametros): string
    {
        $caminho = $rota->getPath();
        foreach ($parametros as $variavel => $valor) {
            $caminho = str_replace('{' . $variavel . '}', $valor, $caminho);
        }
        if (str_contains($caminho, '/divulgacao/arquivo/')) {
            $caminho = str_replace('/arquivo/pdf', '/arquivo/png', $caminho);
        }
        self::assertStringNotContainsString('{', $caminho, 'variável sem valor em ' . $rota->getPath());

        return $caminho;
    }
}
