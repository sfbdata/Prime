<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use App\Shared\DepositoDeBackup\ChaveNoDeposito;
use App\Shared\EspelhoRemoto\EspelhoRemoto;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * As regras da P2 que o código tem de carregar, não só a spec (spec P2 §0, §4, §9).
 *
 *  - **Exclusão remota só pelo worker, um objeto por vez** (frente D6, que substituiu a regra 0): o
 *    contrato tem `excluir`, o adaptador só conhece o `deleteObject` de UMA chave, só o worker da
 *    réplica chama `excluir` no espelho, e nenhum arquivo de `src/` chama exclusão em lote, expiração,
 *    cópia ou retenção do S3.
 *  - **O SDK fica no adaptador**: só `src/Shared/EspelhoRemoto/R2/` conhece o `async-aws`.
 *  - **Ligado só pela configuração, e desligado por padrão (P2.3)**: nenhum arquivo de `src/` fora
 *    do diretório do espelho o usa; a única ligação é o `services.yaml` (o decorador por cima do
 *    disco) e o `doctrine.yaml` (a tabela da outbox). Credencial só como NOME de variável de
 *    ambiente, dentro de `%env(...)%`, nunca valor.
 */
#[CoversNothing]
final class EspelhoRemotoArquiteturaTest extends TestCase
{
    private const DIRETORIO_DO_ESPELHO = 'src/Shared/EspelhoRemoto/';
    private const DIRETORIO_DO_ADAPTADOR = 'src/Shared/EspelhoRemoto/R2/';

    #[TestDox('o contrato do espelho só tem enviar, consultar, existe, baixar e excluir (um objeto, frente D6)')]
    public function testContratoSoComExclusaoDeUmObjeto(): void
    {
        $metodos = array_map(
            static fn (\ReflectionMethod $m): string => $m->getName(),
            (new \ReflectionClass(EspelhoRemoto::class))->getMethods(),
        );
        sort($metodos);

        self::assertSame(['baixar', 'consultar', 'enviar', 'excluir', 'existe'], $metodos);
    }

    #[TestDox('só o worker da réplica chama excluir no espelho remoto (frente D6)')]
    public function testSoOWorkerApagaNoEspelho(): void
    {
        // Toda variável ou propriedade tipada como EspelhoRemoto, com qualquer nome, em qualquer arquivo.
        $quemApaga = [];
        foreach ($this->arquivosQueCasam('/\bEspelhoRemoto\s+\$\w+/') as $arquivo) {
            $codigo = $this->semComentarios((string) file_get_contents(\dirname(__DIR__, 2) . '/' . $arquivo));
            preg_match_all('/\bEspelhoRemoto\s+\$(\w+)/', $codigo, $nomes);
            foreach (array_unique($nomes[1]) as $nome) {
                if (preg_match('/\$(?:this->)?' . $nome . '->excluir\s*\(/', $codigo) === 1) {
                    $quemApaga[] = $arquivo;
                }
            }
        }

        self::assertSame(['src/Shared/EspelhoRemoto/Replica/ReplicadorDeArquivos.php'], array_values(array_unique($quemApaga)));
        self::assertSame([self::DEPOSITO, self::ADAPTADOR], $this->arquivosQueCasam('/\bdeleteObject\s*\(/'));
    }

    #[TestDox('nenhum arquivo de src/ chama exclusão em lote, expiração, cópia ou retenção do S3')]
    public function testNinguemChamaOperacaoDestrutivaRemota(): void
    {
        self::assertSame([], $this->arquivosQueCasam('/\b(?:deleteObjects|deleteBucket\w*|putBucketLifecycle\w*|copyObject|putObjectRetention|putObjectLegalHold|putBucket\w*)\s*\(|\bDeleteObjects?(?:Request|Input)\b/i'));
        // Desistir de um envio em partes só existe no depósito de backups, que é o único que envia em partes.
        self::assertSame([self::DEPOSITO], $this->arquivosQueCasam('/\w*MultipartUpload\s*\(|\buploadPart\w*\s*\(/i'));
    }

    /**
     * Exceção NOMINAL (aprovada em 14/12/2026): o depósito dos ZIPs de backup apaga e envia em partes, mas só em
     * `core/backups/`. Que ele recusa chave de fora do prefixo se prova em `DepositoDeBackupR2Test`; aqui se trava a lista
     * de operações e que nenhum método público toca o cliente antes de conferir a chave.
     */
    #[TestDox('o depósito de backups só chama as operações da lista, e confere o prefixo antes de qualquer uma')]
    public function testDepositoDeBackupSoNoPrefixoDele(): void
    {
        $codigo = $this->semComentarios((string) file_get_contents(\dirname(__DIR__, 2) . '/' . self::DEPOSITO));
        preg_match_all('/->cliente\(\)->(\w+)\s*\(/', $codigo, $chamadas);
        $operacoes = array_values(array_unique($chamadas[1]));
        sort($operacoes);

        self::assertSame(['abortMultipartUpload', 'completeMultipartUpload', 'createMultipartUpload', 'deleteObject', 'getObject', 'headObject', 'uploadPart'], $operacoes);
        self::assertSame(1, substr_count($codigo, '->deleteObject('), 'um único ponto de exclusão');
        self::assertSame(\count($chamadas[0]), preg_match_all('/\'Key\'\s*=>\s*\$chave\b/', $codigo), 'toda operação usa a chave recebida, sem montar outra');

        foreach (['enviar', 'tamanhoDe', 'ler', 'excluir'] as $metodo) {
            self::assertMatchesRegularExpression('/public function ' . $metodo . '\([^{]*\{\s*ChaveNoDeposito::exigir\(\$chave\);/', $codigo, $metodo . ' confere a chave antes de tudo');
        }
        self::assertSame('core/backups/', ChaveNoDeposito::PREFIXO);
    }

    /** Lista PERMITIDA, não proibida: o adaptador só pode chamar estas quatro operações no cliente. */
    #[TestDox('o adaptador R2 só chama putObject, headObject, getObject e deleteObject no cliente S3')]
    public function testAdaptadorSoChamaPutEHead(): void
    {
        $codigo = $this->semComentarios((string) file_get_contents(\dirname(__DIR__, 2) . '/src/Shared/EspelhoRemoto/R2/EspelhoRemotoR2.php'));
        preg_match_all('/->cliente->(\w+)\s*\(/', $codigo, $chamadas);
        $operacoes = array_values(array_unique($chamadas[1]));
        sort($operacoes);

        self::assertSame(['deleteObject', 'getObject', 'headObject', 'putObject'], $operacoes);
        self::assertSame(1, substr_count($codigo, '->cliente->deleteObject('), 'um único ponto de exclusão remota');
        self::assertSame(0, preg_match('/\$cliente\b(?!->)|->cliente\b(?!->)/', str_replace(['private readonly S3Client $cliente', 'S3Client $cliente'], '', $codigo)), 'o cliente não pode ser repassado para fora');
    }

    /**
     * As duas exceções: a retenção da outbox (decisão do dono de 23/10, I4), que apaga LINHAS LOCAIS da
     * tabela `armazenamento_replicacao`, e o `deleteObject` do adaptador (frente D6), um objeto por vez.
     */
    private const OUTBOX = 'src/Shared/EspelhoRemoto/Outbox/OutboxDeReplicacao.php';
    private const ADAPTADOR = 'src/Shared/EspelhoRemoto/R2/EspelhoRemotoR2.php';
    /** Não é espelho: guarda os ZIPs de backup em `core/backups/`, e só lá (ver testDepositoDeBackupSoNoPrefixoDele). */
    private const DEPOSITO = 'src/Shared/EspelhoRemoto/R2/DepositoDeBackupR2.php';

    #[TestDox('dentro do espelho não existe a palavra delete fora de comentário (só o DELETE da retenção da outbox e o deleteObject do adaptador e do depósito de backups)')]
    public function testAdaptadorNaoConheceDelete(): void
    {
        $achados = array_filter(
            $this->arquivosQueCasam('/delete/i'),
            static fn (string $arquivo): bool => str_starts_with($arquivo, self::DIRETORIO_DO_ESPELHO) && $arquivo !== self::OUTBOX && $arquivo !== self::ADAPTADOR && $arquivo !== self::DEPOSITO,
        );

        self::assertSame([], array_values($achados));

        $outbox = $this->semComentarios((string) file_get_contents(\dirname(__DIR__, 2) . '/' . self::OUTBOX));
        self::assertSame(1, preg_match_all('/delete/i', $outbox), 'a outbox só conhece um delete');
        self::assertStringContainsString("'DELETE FROM ' . self::TABELA . ' WHERE ' . self::CONCLUIDAS_ANTES_DE", $outbox);

        $adaptador = $this->semComentarios((string) file_get_contents(\dirname(__DIR__, 2) . '/' . self::ADAPTADOR));
        self::assertSame(1, preg_match_all('/delete/i', $adaptador), 'o adaptador só conhece o deleteObject');

        $deposito = $this->semComentarios((string) file_get_contents(\dirname(__DIR__, 2) . '/' . self::DEPOSITO));
        self::assertSame(1, preg_match_all('/delete/i', $deposito), 'o depósito só conhece o deleteObject');
    }

    #[TestDox('o async-aws só é conhecido pelo adaptador R2')]
    public function testSdkSoNoAdaptador(): void
    {
        $fora = array_filter(
            $this->arquivosQueCasam('/\bAsyncAws\\\\/'),
            static fn (string $arquivo): bool => !str_starts_with($arquivo, self::DIRETORIO_DO_ADAPTADOR),
        );

        self::assertSame([], array_values($fora));
    }

    #[TestDox('o layout de chaves é puro: sem framework, sem SDK, sem ambiente, sem banco')]
    public function testLayoutEhPuro(): void
    {
        $codigo = $this->semComentarios((string) file_get_contents(\dirname(__DIR__, 2) . '/src/Shared/EspelhoRemoto/LayoutDeChaveRemota.php'));

        self::assertDoesNotMatchRegularExpression('/\b(?:Symfony|Doctrine|AsyncAws|getenv|\$_(?:ENV|SERVER)|EntityManager|Connection)\b/', $codigo);
    }

    #[TestDox('o espelho não tem consumidor em src/ fora do próprio diretório — a ligação é só de configuração')]
    public function testEspelhoNaoEstaLigado(): void
    {
        $fora = array_filter(
            $this->arquivosQueCasam('/\bApp\\\\Shared\\\\EspelhoRemoto\b|\bEspelhoRemoto(?:R2)?\b|\bClienteR2\b/'),
            static fn (string $arquivo): bool => !str_starts_with($arquivo, self::DIRETORIO_DO_ESPELHO)
                // A regra de Tarefa oferecida à reconciliação (Shared não importa domínio).
                && $arquivo !== 'src/Tarefa/Armazenamento/TradutorDeAnexoDeTarefaPelaFabrica.php',
        );

        self::assertSame([], array_values($fora), 'a ligação do espelho é só pela configuração (services.yaml)');
    }

    #[TestDox('configuração: o espelho só aparece no services.yaml e no doctrine.yaml, e nenhum valor de R2 fica no repositório')]
    public function testConfiguracaoSoNosLugaresCertos(): void
    {
        $raiz    = \dirname(__DIR__, 2);
        $achados = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz . '/config', \FilesystemIterator::SKIP_DOTS)) as $arquivo) {
            /** @var \SplFileInfo $arquivo */
            $conteudo = (string) file_get_contents($arquivo->getPathname());
            if (preg_match('/EspelhoRemoto|ClienteR2|AsyncAws|ESPELHO_R2_|r2\.cloudflarestorage/i', $conteudo) === 1) {
                $achados[] = substr($arquivo->getPathname(), \strlen($raiz) + 1);
            }
            self::assertDoesNotMatchRegularExpression('/r2\.cloudflarestorage\.com|bluejus-(?:arquivos|backup-uploads)/i', $conteudo, 'endpoint e bucket reais são de variável de ambiente');
        }
        sort($achados);

        self::assertSame(['config/packages/doctrine.yaml', 'config/services.yaml'], $achados);
    }

    #[TestDox('as variáveis ESPELHO_R2_* só aparecem como nome dentro de %env(...)%, com padrão vazio')]
    public function testCredencialSoComoVariavelDeAmbiente(): void
    {
        $servicos = (string) file_get_contents(\dirname(__DIR__, 2) . '/config/services.yaml');
        preg_match_all('/ESPELHO_R2_[A-Z_]+/', $servicos, $todas);
        preg_match_all('/%env\(string:default::(ESPELHO_R2_[A-Z_]+)\)%/', $servicos, $comoEnv);

        self::assertCount(4, $comoEnv[1], 'endpoint, bucket, chave e segredo');
        self::assertSame(\count($todas[0]), \count($comoEnv[1]), 'toda menção é leitura de variável de ambiente');
        self::assertMatchesRegularExpression('/%env\(string:default::ARMAZENAMENTO_ESPELHO_CATEGORIAS\)%/', $servicos, 'a política vem de variável vazia por padrão');
    }

    /** @return list<string> */
    private function arquivosQueCasam(string $padrao): array
    {
        $raiz    = \dirname(__DIR__, 2);
        $achados = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz . '/src', \FilesystemIterator::SKIP_DOTS)) as $arquivo) {
            /** @var \SplFileInfo $arquivo */
            if ($arquivo->getExtension() !== 'php') {
                continue;
            }

            if (preg_match($padrao, $this->semComentarios((string) file_get_contents($arquivo->getPathname()))) === 1) {
                $achados[] = substr($arquivo->getPathname(), \strlen($raiz) + 1);
            }
        }

        sort($achados);

        return $achados;
    }

    private function semComentarios(string $codigo): string
    {
        $limpo = '';
        foreach (token_get_all($codigo) as $token) {
            if (\is_array($token) && \in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true)) {
                continue;
            }
            $limpo .= \is_array($token) ? $token[1] : $token;
        }

        return $limpo;
    }
}
