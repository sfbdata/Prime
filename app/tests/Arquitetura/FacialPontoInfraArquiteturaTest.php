<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/**
 * O arranjo do serviço facial do Ponto nos dois compose (M19.1, spec docs/specs/facial-sem-fornecedor-m19-1.md, seções
 * 3 e 8). Subir em produção é passo manual do Samuel (docs/runbooks/facial-ponto-em-producao.md); nenhum script liga o
 * profile (VotoInfraArquiteturaTest).
 *
 * Trava aqui:
 *  - o `facial` só existe com o profile `facial`, construído de facial-ponto/ no alvo `producao`, só amd64;
 *  - rede: `facial_net` interna, só com php, worker e o facial; o facial só nela (sem saída para a internet, nunca na
 *    `saas_net`) e sem porta publicada;
 *  - raiz só de leitura, /tmp em tmpfs, sem capabilities, sem volume nem secret (não grava nada), e o healthcheck é o
 *    do Dockerfile, que roda como o usuário 10001;
 *  - em produção, teto de 768m de memória e 1 CPU;
 *  - o ambiente do facial é só o que o código dele lê com padrão vazio (o token), sem o .env.prod inteiro;
 *  - php e worker na `facial_net`, com a URL e o token, e ninguém com depends_on do facial (a batida nunca espera
 *    por ele);
 *  - os pesos dos modelos baixados no build com o mesmo sha256 que o configuracao.py fixa, e o Python fixado pelo
 *    mesmo digest do validador-pdf;
 *  - no nginx de produção, no máximo 2 consultas de pose ao mesmo tempo no sistema inteiro, e só nessa rota (o PHP tem 5
 *    processos para todos os escritórios);
 *  - o CI constrói o alvo `teste` e roda o pytest sem rede e com a raiz só de leitura.
 */
#[CoversNothing]
final class FacialPontoInfraArquiteturaTest extends TestCase
{
    private const SERVICO = 'facial';
    private const DEV = 'docker-compose.yml';
    private const PRODUCAO = 'docker-compose.prod.yml';
    private const CONFIGURACAO = 'facial-ponto/facial/configuracao.py';
    private const DOCKERFILE = 'facial-ponto/Dockerfile';

    /** @return iterable<string, array{string}> */
    public static function composes(): iterable
    {
        yield 'dev' => [self::DEV];
        yield 'produção' => [self::PRODUCAO];
    }

    #[DataProvider('composes')]
    #[TestDox('$_dataName: o facial só existe com o profile facial, construído de facial-ponto no alvo producao, só amd64')]
    public function testServicoSoComProfile(string $arquivo): void
    {
        $facial = $this->facial($arquivo);

        self::assertSame(['facial'], $facial['profiles'] ?? null, 'sem o profile, o facial subiria em todo deploy');
        self::assertSame(['context' => './facial-ponto', 'target' => 'producao'], $facial['build'] ?? null);
        self::assertSame('linux/amd64', $facial['platform'] ?? null, 'os hashes dos requirements são só das wheels linux x86_64');
    }

    #[DataProvider('composes')]
    #[TestDox('$_dataName: facial_net interna só com php, worker e o facial; o facial só nela')]
    public function testRedes(string $arquivo): void
    {
        $compose = $this->compose($arquivo);

        self::assertSame(['internal' => true], $compose['networks']['facial_net'] ?? null, 'a facial_net não tem saída para a internet');
        self::assertSame(['facial_net'], $this->redesDo($this->facial($arquivo)), 'o facial nunca entra na saas_net nem sai para a internet');
        self::assertSame(['facial', 'php', 'worker'], $this->quemEstaNa('facial_net', $compose));
    }

    #[DataProvider('composes')]
    #[TestDox('$_dataName: sem porta, raiz só de leitura, /tmp em tmpfs, sem capabilities, sem volume nem secret, healthcheck do Dockerfile')]
    public function testEndurecimento(string $arquivo): void
    {
        $facial = $this->facial($arquivo);

        foreach (['ports', 'expose', 'network_mode', 'privileged', 'volumes', 'secrets', 'healthcheck', 'user', 'env_file'] as $chave) {
            self::assertArrayNotHasKey($chave, $facial, $chave);
        }
        self::assertTrue($facial['read_only'] ?? false, 'raiz só de leitura');
        $tmpfs = array_filter((array) ($facial['tmpfs'] ?? []), static fn (mixed $m): bool => \is_string($m) && preg_match('#^/tmp(:|\z)#', $m) === 1);
        self::assertCount(1, $tmpfs, '/tmp em tmpfs');
        self::assertSame(['ALL'], $facial['cap_drop'] ?? null);
        self::assertContains('no-new-privileges:true', (array) ($facial['security_opt'] ?? []));

        $dockerfile = $this->ler(self::DOCKERFILE);
        self::assertMatchesRegularExpression('#^HEALTHCHECK [^\n]*\\\\\n[^\n]*/saude#m', $dockerfile);
        self::assertMatchesRegularExpression('#^FROM execucao AS producao\n(?:[^\n]*\n)*?USER 10001:10001\n#m', $dockerfile);
    }

    #[TestDox('produção: teto de 768m de memória e 1 CPU')]
    public function testTetoDeRecursosEmProducao(): void
    {
        $facial = $this->facial(self::PRODUCAO);

        self::assertSame('768m', $facial['mem_limit'] ?? null);
        self::assertSame(1, $facial['cpus'] ?? null);
    }

    #[DataProvider('composes')]
    #[TestDox('$_dataName: o facial recebe só as variáveis que o código lê com padrão vazio, sem :?')]
    public function testAmbienteDoFacial(string $arquivo): void
    {
        $ambiente = $this->facial($arquivo)['environment'] ?? null;
        self::assertIsArray($ambiente, 'o environment do facial é um mapa');

        ['vazias' => $vazias, 'com_padrao' => $comPadrao] = $this->variaveisLidasPeloFacial();
        self::assertSame(['PONTO_FACIAL_TOKEN'], $vazias);

        $nomes = array_keys($ambiente);
        sort($nomes);
        self::assertSame([], array_values(array_intersect($nomes, $comPadrao)), 'Vazia, esta variável derruba o contêiner (int(\'\')).');
        self::assertSame($vazias, $nomes, 'Toda variável que o facial lê com padrão vazio vai no environment dele, e só elas.');
        foreach ($ambiente as $nome => $valor) {
            self::assertSame('${' . $nome . ':-}', $valor, $nome . ' sem `:?`: o compose interpola até serviço de profile desligado.');
        }
    }

    #[DataProvider('composes')]
    #[TestDox('$_dataName: php e worker na facial_net com a URL e o token, e nenhum serviço com depends_on do facial')]
    public function testPhpEWorkerNaFacialNetSemDependerDoFacial(string $arquivo): void
    {
        $servicos = $this->compose($arquivo)['services'];
        foreach (['php', 'worker'] as $nome) {
            self::assertContains('facial_net', $this->redesDo($servicos[$nome]), $nome);
            self::assertArrayHasKey('PONTO_FACIAL_URL', $servicos[$nome]['environment'] ?? [], $nome);
            self::assertArrayHasKey('PONTO_FACIAL_TOKEN', $servicos[$nome]['environment'] ?? [], $nome);
        }

        $dependem = [];
        foreach ($servicos as $nome => $servico) {
            $dependencias = (array) ($servico['depends_on'] ?? []);
            if (\in_array(self::SERVICO, array_is_list($dependencias) ? $dependencias : array_keys($dependencias), true)) {
                $dependem[] = $nome;
            }
        }
        self::assertSame([], $dependem, 'Sem depends_on do facial: ele é opcional e a batida segue pelo sistema sem ele.');
    }

    #[TestDox('produção: php e worker leem a URL e o token do .env.prod, sem :?; dev: só repassam do shell (sem valor)')]
    public function testAmbienteDoPhpEWorker(): void
    {
        $producao = $this->compose(self::PRODUCAO)['services'];
        $dev = $this->compose(self::DEV)['services'];
        foreach (['php', 'worker'] as $nome) {
            foreach (['PONTO_FACIAL_URL', 'PONTO_FACIAL_TOKEN'] as $variavel) {
                self::assertSame('${' . $variavel . ':-}', $producao[$nome]['environment'][$variavel] ?? null, $nome . ': ' . $variavel);
                self::assertArrayHasKey($variavel, $dev[$nome]['environment'] ?? [], $nome);
                self::assertNull($dev[$nome]['environment'][$variavel], $nome . ': ' . $variavel . ' com valor (até vazio) passa por cima do app/.env.local e chega à suíte PHP');
            }
        }
    }

    #[TestDox('os modelos entram no build com o sha256 que o configuracao.py fixa, e o Python é o mesmo digest do validador-pdf')]
    public function testModelosEPythonFixados(): void
    {
        $dockerfile = $this->ler(self::DOCKERFILE);
        $configuracao = $this->ler(self::CONFIGURACAO);

        foreach (['MODELO_DETECTOR', 'MODELO_RECONHECEDOR'] as $constante) {
            self::assertSame(1, preg_match("#^{$constante} = '([^']+)'$#m", $configuracao, $nome), $constante);
            self::assertSame(1, preg_match("#^{$constante}_SHA256 = '([0-9a-f]{64})'$#m", $configuracao, $sha), $constante . '_SHA256');
            self::assertMatchesRegularExpression(
                '#^ADD --checksum=sha256:' . $sha[1] . ' [^\n]*\\\\\n\s+https://media\.githubusercontent\.com/media/opencv/opencv_zoo/[0-9a-f]{40}/models/[a-z_]+/' . preg_quote($nome[1], '#') . ' \\\\\n\s+/opt/modelos/' . preg_quote($nome[1], '#') . '$#m',
                $dockerfile,
                $constante . ': o ADD baixa o arquivo do commit fixado e confere o sha256 do configuracao.py',
            );
        }
        self::assertStringContainsString("DIRETORIO_DOS_MODELOS = '/opt/modelos'", $configuracao);

        self::assertSame(1, preg_match('#^FROM (python:[^ ]+@sha256:[0-9a-f]{64}) AS base$#m', $this->ler('validador-pdf/Dockerfile'), $base));
        self::assertStringContainsString('FROM ' . $base[1] . ' AS base', $dockerfile);
    }

    #[TestDox('nginx de produção: teto global de 2 consultas de pose, só nessa rota, com os mesmos fastcgi_param do PHP')]
    public function testTetoDePosesNoNginx(): void
    {
        $conf = $this->ler('nginx/conf.d/nginx.prod.conf');
        self::assertSame(1, preg_match('#^    location = /ponto/facial/pose \{\n(.+?)^    \}#ms', $conf, $pose));
        self::assertSame(1, preg_match('#^    location ~ \\\\\.php\$ \{\n(.+?)^    \}#ms', $conf, $php));

        self::assertStringContainsString('limit_conn_zone "pose" zone=ponto_facial_pose:', $conf, 'uma chave só: o teto é do sistema inteiro');
        self::assertStringContainsString('limit_conn ponto_facial_pose 2;', $pose[1]);
        self::assertSame(1, preg_match_all('#^\s*limit_(?:conn|req) #m', $conf), 'nenhuma outra rota tem teto');
        self::assertStringContainsString('error_page 503 @pose_ocupada;', $pose[1], 'o 503 do server é a página de manutenção, que devolve 405 ao POST');
        self::assertStringContainsString('client_body_buffer_size 128k;', $pose[1]);
        self::assertStringContainsString('fastcgi_ignore_client_abort on;', $pose[1], 'quem desiste soltaria o lugar com o PHP ainda ocupado');

        $doFastcgi = static function (string $bloco): array {
            preg_match_all('#^\s*((?:include|fastcgi_pass|fastcgi_param) [^;]+;)#m', $bloco, $linhas);

            return $linhas[1];
        };
        self::assertNotSame([], $doFastcgi($php[1]));
        self::assertSame($doFastcgi($php[1]), $doFastcgi($pose[1]));
    }

    #[TestDox('o CI constrói o facial no alvo teste e roda os testes Python sem rede e com a raiz só de leitura')]
    public function testCiRodaOsTestesPython(): void
    {
        $workflow = $this->ler('.github/workflows/facial-ponto.yml');

        self::assertStringContainsString('- facial-ponto/**', $workflow);
        self::assertStringContainsString('docker build --target teste', $workflow);
        self::assertMatchesRegularExpression('#docker run --rm --network none --read-only --tmpfs /tmp\b#', $workflow);
        self::assertStringContainsString('docker build --target producao', $workflow);
    }

    /**
     * As variáveis de ambiente que o código do facial lê, separadas pelo padrão: vazio (vazia = "não configurado") ou
     * não vazio (porta: vazia, quebra).
     *
     * @return array{vazias: list<string>, com_padrao: list<string>}
     */
    private function variaveisLidasPeloFacial(): array
    {
        $vazias = [];
        $comPadrao = [];
        foreach ((new Finder())->files()->in($this->raiz() . '/facial-ponto/facial')->name('*.py') as $arquivo) {
            preg_match_all("#(?:\\benv|os\\.environ)\\.get\\(\\s*'([A-Z0-9_]+)'\\s*,\\s*([^,)]+)#", $arquivo->getContents(), $m, \PREG_SET_ORDER);
            foreach ($m as [, $nome, $padrao]) {
                if (trim($padrao) === "''") {
                    $vazias[] = $nome;
                } else {
                    $comPadrao[] = $nome;
                }
            }
        }
        $vazias = array_values(array_unique($vazias));
        $comPadrao = array_values(array_unique($comPadrao));
        sort($vazias);
        sort($comPadrao);
        self::assertNotSame([], $comPadrao, 'a varredura precisa achar ao menos a porta');

        return ['vazias' => $vazias, 'com_padrao' => $comPadrao];
    }

    /**
     * @param array<string, mixed> $compose
     *
     * @return list<string>
     */
    private function quemEstaNa(string $rede, array $compose): array
    {
        $quem = [];
        foreach ($compose['services'] as $nome => $servico) {
            if (\in_array($rede, $this->redesDo($servico), true)) {
                $quem[] = (string) $nome;
            }
        }
        sort($quem);

        return $quem;
    }

    /**
     * @param array<string, mixed> $servico
     *
     * @return list<string>
     */
    private function redesDo(array $servico): array
    {
        $redes = (array) ($servico['networks'] ?? []);

        return array_values(array_map('strval', array_is_list($redes) ? $redes : array_keys($redes)));
    }

    /** @return array<string, mixed> */
    private function facial(string $arquivo): array
    {
        $facial = $this->compose($arquivo)['services'][self::SERVICO] ?? null;
        self::assertIsArray($facial, $arquivo . ' sem o serviço ' . self::SERVICO);

        return $facial;
    }

    /** @return array<string, mixed> */
    private function compose(string $arquivo): array
    {
        $compose = Yaml::parse($this->ler($arquivo));
        self::assertIsArray($compose);
        self::assertIsArray($compose['services'] ?? null);

        return $compose;
    }

    private function ler(string $relativo): string
    {
        $caminho = $this->raiz() . '/' . $relativo;
        self::assertFileExists($caminho);

        return (string) file_get_contents($caminho);
    }

    private function raiz(): string
    {
        return \dirname(__DIR__, 3);
    }
}
