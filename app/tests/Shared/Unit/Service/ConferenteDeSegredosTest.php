<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Service;

use App\Shared\Service\ConferenteDeSegredos;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Conferente do `app:conferir-segredos` (auditoria 4.11): recusa APP_SECRET curto ou igual ao do modelo
 * (.env.prod.example) e chave de cifra que não decodifica para 32 bytes. Na Assinatura de documentos, o segredo do link
 * e do código e a chave da selfie, ausentes, fora do formato ou iguais aos do modelo, e o segredo do selo, que também
 * não pode repetir o da Assinatura nem o APP_SECRET. O token do validador de PDF (etapa 6): vazio é só aviso (E6-4);
 * preenchido, com as mesmas recusas, o formato do token Bearer e nenhum dos outros segredos repetido. O token do
 * serviço facial do Ponto (M19.1), com as mesmas regras do validador. Nenhum problema nem aviso traz o valor conferido.
 */
#[CoversClass(ConferenteDeSegredos::class)]
final class ConferenteDeSegredosTest extends TestCase
{
    private string $segredo;
    private string $chaveSync;
    private string $chaveContribua;
    private string $segredoDoModelo;
    private string $modelo;

    protected function setUp(): void
    {
        $this->segredo = bin2hex(random_bytes(16));
        $this->chaveSync = base64_encode(random_bytes(32));
        $this->chaveContribua = base64_encode(random_bytes(32));
        $this->segredoDoModelo = 'modelo_' . bin2hex(random_bytes(16));
        $this->modelo = "# comentário\nAPP_ENV=prod\nAPP_SECRET=\"{$this->segredoDoModelo}\"\nSYNC_CRYPTO_KEY=\n";
    }

    /** @return list<string> */
    private function conferir(?string $segredo = null, ?string $sync = null, ?string $contribua = null): array
    {
        return (new ConferenteDeSegredos())->conferir(
            $segredo ?? $this->segredo,
            $sync ?? $this->chaveSync,
            $contribua ?? $this->chaveContribua,
            $this->modelo,
        );
    }

    #[TestDox('Tudo certo: nenhum problema')]
    public function testTudoOk(): void
    {
        self::assertSame([], $this->conferir());
    }

    #[TestDox('APP_SECRET com menos de 32 caracteres é recusado, sem mostrar o valor')]
    public function testAppSecretCurto(): void
    {
        $curto = bin2hex(random_bytes(15)) . 'a';

        $problemas = $this->conferir(segredo: $curto);

        self::assertCount(1, $problemas);
        self::assertStringContainsString('APP_SECRET', $problemas[0]);
        self::assertStringContainsString('32', $problemas[0]);
        self::assertStringNotContainsString($curto, implode("\n", $problemas));
    }

    #[TestDox('APP_SECRET vazio é recusado')]
    public function testAppSecretVazio(): void
    {
        self::assertCount(1, $this->conferir(segredo: ''));
    }

    #[TestDox('APP_SECRET igual ao do modelo (.env.prod.example) é recusado, sem mostrar o valor')]
    public function testAppSecretIgualAoDoModelo(): void
    {
        $problemas = $this->conferir(segredo: $this->segredoDoModelo);

        self::assertCount(1, $problemas);
        self::assertStringContainsString('.env.prod.example', $problemas[0]);
        self::assertStringNotContainsString($this->segredoDoModelo, implode("\n", $problemas));
    }

    #[TestDox('Chave do sync que não decodifica para 32 bytes é recusada')]
    public function testChaveDoSyncInvalida(): void
    {
        $invalida = base64_encode(random_bytes(16));

        $problemas = $this->conferir(sync: $invalida);

        self::assertCount(1, $problemas);
        self::assertStringContainsString('SYNC_CRYPTO_KEY', $problemas[0]);
        self::assertStringNotContainsString($invalida, implode("\n", $problemas));
    }

    #[TestDox('Chave do Contribua que não é base64 é recusada')]
    public function testChaveDoContribuaInvalida(): void
    {
        $problemas = $this->conferir(contribua: 'isto nao e base64!');

        self::assertCount(1, $problemas);
        self::assertStringContainsString('CONTRIBUA_CRYPTO_KEY', $problemas[0]);
    }

    #[TestDox('Chave de cifra ausente é recusada')]
    public function testChaveAusente(): void
    {
        self::assertCount(2, $this->conferir(sync: '', contribua: ''));
    }

    #[TestDox('Chave de cifra igual à do modelo é recusada mesmo com 32 bytes')]
    public function testChaveIgualADoModelo(): void
    {
        $this->modelo .= "CONTRIBUA_CRYPTO_KEY={$this->chaveContribua}\n";

        $problemas = $this->conferir();

        self::assertCount(1, $problemas);
        self::assertStringContainsString('CONTRIBUA_CRYPTO_KEY', $problemas[0]);
        self::assertStringNotContainsString($this->chaveContribua, implode("\n", $problemas));
    }

    #[TestDox('Assinatura: segredo de 32 caracteres e chave da selfie de 64 hexadecimais, nenhum problema')]
    public function testAssinaturaOk(): void
    {
        self::assertSame([], (new ConferenteDeSegredos())->conferirAssinatura(str_repeat('s', 32), str_repeat('ab', 32), $this->modelo));
        self::assertSame([], (new ConferenteDeSegredos())->conferirAssinatura(str_repeat('s', 40) . "\n", strtoupper(str_repeat('ab', 32)), $this->modelo), 'o segredo longo com quebra de linha é o que o sistema aceita');
    }

    /** @return iterable<string, array{string, string, string}> o segredo, a chave da selfie e o nome recusado */
    public static function assinaturaRecusada(): iterable
    {
        $chave = str_repeat('ab', 32);
        yield 'segredo ausente' => ['', $chave, 'ASSINATURA_SEGREDO'];
        yield 'segredo com 31 caracteres' => [str_repeat('s', 31), $chave, 'ASSINATURA_SEGREDO'];
        yield 'segredo curto com quebra de linha' => [str_repeat('s', 31) . "\n", $chave, 'ASSINATURA_SEGREDO'];
        yield 'chave da selfie ausente' => [str_repeat('s', 32), '', 'ASSINATURA_SELFIE_CHAVE'];
        yield 'chave da selfie com 63 caracteres' => [str_repeat('s', 32), substr($chave, 0, 63), 'ASSINATURA_SELFIE_CHAVE'];
        yield 'chave da selfie com quebra de linha' => [str_repeat('s', 32), $chave . "\n", 'ASSINATURA_SELFIE_CHAVE'];
        yield 'chave da selfie com espaço antes' => [str_repeat('s', 32), ' ' . $chave, 'ASSINATURA_SELFIE_CHAVE'];
        yield 'chave da selfie que não é hexadecimal' => [str_repeat('s', 32), 'g' . substr($chave, 1), 'ASSINATURA_SELFIE_CHAVE'];
    }

    #[DataProvider('assinaturaRecusada')]
    #[TestDox('Assinatura recusa: $_dataName, só com o nome e sem o valor')]
    public function testAssinaturaRecusada(string $segredo, string $chaveDaSelfie, string $nome): void
    {
        $problemas = (new ConferenteDeSegredos())->conferirAssinatura($segredo, $chaveDaSelfie, $this->modelo);

        self::assertCount(1, $problemas);
        self::assertStringContainsString($nome, $problemas[0]);
        foreach (array_filter([trim($segredo), trim($chaveDaSelfie)]) as $valor) {
            self::assertStringNotContainsString($valor, $problemas[0]);
        }
    }

    #[TestDox('Assinatura: segredo e chave da selfie iguais aos do modelo são recusados, sem mostrar os valores')]
    public function testAssinaturaIgualAoModelo(): void
    {
        $segredo = 'modelo_assinatura_' . bin2hex(random_bytes(16));
        $chave = bin2hex(random_bytes(32));
        $this->modelo .= "ASSINATURA_SEGREDO={$segredo}\nASSINATURA_SELFIE_CHAVE='{$chave}'\n";

        $problemas = (new ConferenteDeSegredos())->conferirAssinatura($segredo, $chave, $this->modelo);

        self::assertCount(2, $problemas);
        self::assertStringContainsString('ASSINATURA_SEGREDO', $problemas[0]);
        self::assertStringContainsString('ASSINATURA_SELFIE_CHAVE', $problemas[1]);
        self::assertStringNotContainsString($segredo, implode("\n", $problemas));
        self::assertStringNotContainsString($chave, implode("\n", $problemas));
    }

    #[TestDox('Selo da Assinatura (etapa 3): segredo próprio com 32 caracteres, nenhum problema')]
    public function testSeloOk(): void
    {
        self::assertSame([], (new ConferenteDeSegredos())->conferirSelo(str_repeat('z', 32), str_repeat('s', 32), $this->segredo, $this->modelo));
        self::assertSame([], (new ConferenteDeSegredos())->conferirSelo(str_repeat('z', 40) . "\n", str_repeat('s', 32), $this->segredo, $this->modelo), 'o segredo longo com quebra de linha é o que o sistema aceita');
    }

    /** @return iterable<string, array{string}> o segredo do selo recusado */
    public static function seloRecusado(): iterable
    {
        yield 'ausente' => [''];
        yield 'com 31 caracteres' => [str_repeat('z', 31)];
        yield 'curto com quebra de linha' => [str_repeat('z', 31) . "\n"];
        yield 'igual ao ASSINATURA_SEGREDO' => [str_repeat('s', 32)];
        yield 'igual ao APP_SECRET' => ['app-secret-de-teste-com-32-bytes-ou-mais'];
        yield 'igual ao do modelo' => ['selo-do-modelo-publico-com-32-bytes-ou-mais'];
    }

    #[DataProvider('seloRecusado')]
    #[TestDox('Selo recusa: $_dataName, só com o nome e sem o valor')]
    public function testSeloRecusado(string $selo): void
    {
        $this->modelo .= "ASSINATURA_SELO_SEGREDO='selo-do-modelo-publico-com-32-bytes-ou-mais'\n";

        $problemas = (new ConferenteDeSegredos())->conferirSelo($selo, str_repeat('s', 32), 'app-secret-de-teste-com-32-bytes-ou-mais', $this->modelo);

        self::assertCount(1, $problemas);
        self::assertStringContainsString('ASSINATURA_SELO_SEGREDO', $problemas[0]);
        if (trim($selo) !== '') {
            self::assertStringNotContainsString(trim($selo), $problemas[0]);
        }
    }

    /** @return array<string, string> os outros segredos que o comando passa, NOME => valor, todos distintos */
    private static function outrosSegredos(): array
    {
        return [
            'APP_SECRET' => 'app-secret-de-teste-com-32-bytes-ou-mais',
            'SYNC_CRYPTO_KEY' => 'c3luYy1kZS10ZXN0ZS1jb20tMzItYnl0ZXMtLS0tLS0=',
            'CONTRIBUA_CRYPTO_KEY' => 'Y29udHJpYnVhLWRlLXRlc3RlLTMyLWJ5dGVzLS0tLS0=',
            'ASSINATURA_SEGREDO' => str_repeat('s', 32),
            'ASSINATURA_SELFIE_CHAVE' => str_repeat('ab', 32),
            'ASSINATURA_SELO_SEGREDO' => str_repeat('z', 32),
        ];
    }

    /** @return list<string> */
    private function conferirValidador(string $token): array
    {
        return (new ConferenteDeSegredos())->conferirValidador($token, self::outrosSegredos(), $this->modelo);
    }

    #[TestDox('Validador de PDF (etapa 6): token próprio de 32 caracteres ou mais, como o do runbook, nenhum problema nem aviso')]
    public function testValidadorOk(): void
    {
        self::assertSame([], $this->conferirValidador(bin2hex(random_bytes(32))));
        self::assertSame([], $this->conferirValidador(str_repeat('t', 32)));
        self::assertSame([], $this->conferirValidador('Ab0-._~+/' . str_repeat('t', 23) . '=='), 'os caracteres do token Bearer (RFC 6750)');
        self::assertSame([], (new ConferenteDeSegredos())->avisosDoValidador(bin2hex(random_bytes(32))));
    }

    /** @return iterable<string, array{string}> o token vazio: estado válido (E6-4) */
    public static function validadorVazio(): iterable
    {
        yield 'ausente' => [''];
        yield 'só espaços' => ['   '];
    }

    #[DataProvider('validadorVazio')]
    #[TestDox('Validador: token $_dataName não é problema (E6-4), é aviso que aponta o runbook do validador')]
    public function testValidadorVazioEhAvisoENaoProblema(string $token): void
    {
        $conferente = new ConferenteDeSegredos();

        self::assertSame([], $this->conferirValidador($token));
        $avisos = $conferente->avisosDoValidador($token);
        self::assertCount(1, $avisos);
        self::assertStringContainsString('ASSINATURA_VALIDADOR_TOKEN não está definido', $avisos[0]);
        self::assertStringContainsString('docs/runbooks/assinatura-validador-em-producao.md', $avisos[0]);
    }

    /** @return iterable<string, array{string}> o token do validador recusado */
    public static function validadorRecusado(): iterable
    {
        yield 'com 31 caracteres' => [str_repeat('t', 31)];
        yield 'com quebra de linha no fim' => [str_repeat('t', 40) . "\n"];
        yield 'com espaço antes' => [' ' . str_repeat('t', 40)];
        yield 'com espaço no meio' => [str_repeat('t', 20) . ' ' . str_repeat('t', 20)];
        yield 'com caractere fora do token Bearer' => [str_repeat('t', 40) . '"'];
        yield 'igual ao do modelo' => ['token-do-modelo-publico-com-32-bytes-ou-mais'];
    }

    #[DataProvider('validadorRecusado')]
    #[TestDox('Validador recusa o token: $_dataName, só com o nome e sem o valor')]
    public function testValidadorRecusado(string $token): void
    {
        $this->modelo .= "ASSINATURA_VALIDADOR_TOKEN='token-do-modelo-publico-com-32-bytes-ou-mais'\n";

        $problemas = $this->conferirValidador($token);

        self::assertCount(1, $problemas);
        self::assertStringContainsString('ASSINATURA_VALIDADOR_TOKEN', $problemas[0]);
        self::assertStringNotContainsString(trim($token), $problemas[0]);
    }

    /** @return iterable<string, array{string}> o nome de cada segredo que o comando confere */
    public static function outroSegredoRepetido(): iterable
    {
        foreach (array_keys(self::outrosSegredos()) as $nome) {
            yield $nome => [$nome];
        }
    }

    #[DataProvider('outroSegredoRepetido')]
    #[TestDox('Validador recusa o token igual ao $_dataName, com o nome do repetido e sem o valor')]
    public function testValidadorRecusaTokenIgualAOutroSegredo(string $nome): void
    {
        $token = self::outrosSegredos()[$nome];

        $problemas = $this->conferirValidador($token);

        self::assertCount(1, $problemas);
        self::assertStringContainsString('ASSINATURA_VALIDADOR_TOKEN repete o valor de ' . $nome . ':', $problemas[0]);
        self::assertStringNotContainsString($token, $problemas[0]);
    }

    #[TestDox('Facial do Ponto (M19.1): token próprio de 32 caracteres ou mais, nenhum problema nem aviso')]
    public function testFacialOk(): void
    {
        $conferente = new ConferenteDeSegredos();
        $token = bin2hex(random_bytes(32));

        self::assertSame([], $conferente->conferirFacial($token, self::outrosSegredos(), $this->modelo));
        self::assertSame([], $conferente->avisosDoFacial($token));
    }

    #[DataProvider('validadorVazio')]
    #[TestDox('Facial: token $_dataName não é problema, é aviso que aponta o runbook do facial')]
    public function testFacialVazioEhAvisoENaoProblema(string $token): void
    {
        $conferente = new ConferenteDeSegredos();

        self::assertSame([], $conferente->conferirFacial($token, self::outrosSegredos(), $this->modelo));
        $avisos = $conferente->avisosDoFacial($token);
        self::assertCount(1, $avisos);
        self::assertStringContainsString('PONTO_FACIAL_TOKEN não está definido', $avisos[0]);
        self::assertStringContainsString('docs/runbooks/facial-ponto-em-producao.md', $avisos[0]);
    }

    #[DataProvider('validadorRecusado')]
    #[TestDox('Facial recusa o token pelas mesmas regras do validador: $_dataName, só com o nome e sem o valor')]
    public function testFacialRecusado(string $token): void
    {
        $this->modelo .= "PONTO_FACIAL_TOKEN='token-do-modelo-publico-com-32-bytes-ou-mais'\n";

        $problemas = (new ConferenteDeSegredos())->conferirFacial($token, self::outrosSegredos(), $this->modelo);

        self::assertCount(1, $problemas);
        self::assertStringContainsString('PONTO_FACIAL_TOKEN', $problemas[0]);
        self::assertStringNotContainsString('ASSINATURA_VALIDADOR_TOKEN', $problemas[0]);
        self::assertStringNotContainsString(trim($token), $problemas[0]);
    }

    #[TestDox('Facial recusa o token igual ao do validador de PDF, com o nome do repetido e sem o valor')]
    public function testFacialRecusaTokenIgualAoDoValidador(): void
    {
        $token = bin2hex(random_bytes(32));

        $problemas = (new ConferenteDeSegredos())->conferirFacial($token, ['ASSINATURA_VALIDADOR_TOKEN' => $token], $this->modelo);

        self::assertSame(['PONTO_FACIAL_TOKEN repete o valor de ASSINATURA_VALIDADOR_TOKEN: precisa ser próprio. Gere outro com: openssl rand -hex 32'], $problemas);
    }

    #[TestDox('Chave do template facial (M19.1): 64 hexadecimais próprios, nenhum problema nem aviso; vazia é só aviso que aponta o runbook')]
    public function testChaveDoFacialOkEVazia(): void
    {
        $conferente = new ConferenteDeSegredos();
        $chave = bin2hex(random_bytes(32));

        self::assertSame([], $conferente->conferirChaveDoFacial($chave, self::outrosSegredos(), $this->modelo));
        self::assertSame([], $conferente->conferirChaveDoFacial(strtoupper($chave), self::outrosSegredos(), $this->modelo));
        self::assertSame([], $conferente->avisosDaChaveDoFacial($chave));
        self::assertSame([], $conferente->conferirChaveDoFacial('', self::outrosSegredos(), $this->modelo));
        $avisos = $conferente->avisosDaChaveDoFacial('');
        self::assertCount(1, $avisos);
        self::assertStringContainsString('PONTO_FACIAL_CHAVE não está definida', $avisos[0]);
        self::assertStringContainsString('docs/runbooks/facial-ponto-em-producao.md', $avisos[0]);
    }

    /** @return iterable<string, array{string}> */
    public static function chaveDoFacialRecusada(): iterable
    {
        yield 'curta' => [bin2hex(random_bytes(31))];
        yield 'longa' => [bin2hex(random_bytes(33))];
        yield 'fora do hexadecimal' => [str_repeat('g', 64)];
        yield 'com quebra de linha no fim' => [bin2hex(random_bytes(32)) . "\n"];
        yield 'com espaço' => [' ' . bin2hex(random_bytes(32))];
    }

    #[DataProvider('chaveDoFacialRecusada')]
    #[TestDox('Chave do template facial recusada: $_dataName, só com o nome e sem o valor')]
    public function testChaveDoFacialRecusada(string $chave): void
    {
        $problemas = (new ConferenteDeSegredos())->conferirChaveDoFacial($chave, self::outrosSegredos(), $this->modelo);

        self::assertCount(1, $problemas);
        self::assertStringContainsString('PONTO_FACIAL_CHAVE fora do formato', $problemas[0]);
        self::assertStringNotContainsString(trim($chave), $problemas[0]);
    }

    #[TestDox('Chave do template facial igual à do modelo (mesmo em maiúsculas) ou repetindo outro segredo (a chave da selfie, o token do facial): recusada com o nome do repetido')]
    public function testChaveDoFacialRepetida(): void
    {
        $doModelo = bin2hex(random_bytes(32));
        $this->modelo .= "PONTO_FACIAL_CHAVE={$doModelo}\n";
        $conferente = new ConferenteDeSegredos();

        self::assertSame(['PONTO_FACIAL_CHAVE é a mesma do .env.prod.example (pública no repositório). Gere outra.'], $conferente->conferirChaveDoFacial(strtoupper($doModelo), self::outrosSegredos(), $this->modelo));

        $repetida = bin2hex(random_bytes(32));
        foreach (['ASSINATURA_SELFIE_CHAVE', 'PONTO_FACIAL_TOKEN'] as $nome) {
            $problemas = $conferente->conferirChaveDoFacial($repetida, [$nome => strtoupper($repetida)], $this->modelo);
            self::assertSame([sprintf('PONTO_FACIAL_CHAVE repete o valor de %s: precisa ser própria. Gere outra com: openssl rand -hex 32', $nome)], $problemas);
        }
    }

    #[TestDox('Ambiente: senha do banco, chave da Datajud e DSN do e-mail iguais aos do modelo são recusados, sem mostrar o valor')]
    public function testAmbienteComPlaceholderDoModelo(): void
    {
        $modelo = "POSTGRES_PASSWORD=troque_para_senha_forte\nDATABASE_URL=pgsql://symfony:troque_para_senha_forte@db:5432/saas\nDATAJUD_API_KEY=sua_chave_aqui\nMAILER_DSN=smtp://usuario:senha@smtp.seuservidor.com:587\nPONTO_HMAC_SECRET=\nVOTO_APP_SECRET=\n";
        $problemas = (new ConferenteDeSegredos())->conferirAmbiente([
            'POSTGRES_PASSWORD' => 'troque_para_senha_forte',
            'DATABASE_URL' => 'pgsql://symfony:troque_para_senha_forte@db:5432/saas',
            'DATAJUD_API_KEY' => 'sua_chave_aqui',
            'MAILER_DSN' => 'smtp://usuario:senha@smtp.seuservidor.com:587',
        ], $modelo);

        self::assertCount(4, $problemas);
        $texto = implode("\n", $problemas);
        foreach (['POSTGRES_PASSWORD', 'DATABASE_URL', 'DATAJUD_API_KEY', 'MAILER_DSN'] as $nome) {
            self::assertStringContainsString($nome, $texto);
        }
        foreach (['troque_para_senha_forte', 'sua_chave_aqui', 'usuario:senha'] as $valor) {
            self::assertStringNotContainsString($valor, $texto);
        }
    }

    #[TestDox('Ambiente: valores próprios e variáveis vazias (recurso desligado) passam')]
    public function testAmbienteBomEVazio(): void
    {
        $modelo = "POSTGRES_PASSWORD=troque_para_senha_forte\nDATABASE_URL=pgsql://symfony:troque_para_senha_forte@db:5432/saas\nDATAJUD_API_KEY=sua_chave_aqui\n";
        $conferente = new ConferenteDeSegredos();

        self::assertSame([], $conferente->conferirAmbiente([
            'POSTGRES_PASSWORD' => bin2hex(random_bytes(16)),
            'DATABASE_URL' => 'pgsql://symfony:' . rawurlencode('Sen@ha/forte') . '@db:5432/saas',
            'DATAJUD_API_KEY' => 'chave-real',
            'PONTO_HMAC_SECRET' => bin2hex(random_bytes(32)),
            'VOTO_APP_SECRET' => bin2hex(random_bytes(32)),
        ], $modelo));
        self::assertSame([], $conferente->conferirAmbiente([], $modelo));
    }

    #[TestDox('Ambiente: PONTO_HMAC_SECRET e VOTO_APP_SECRET curtos são recusados; vazios continuam valendo (recurso desligado)')]
    public function testAmbienteSegredosCurtos(): void
    {
        $problemas = (new ConferenteDeSegredos())->conferirAmbiente([
            'PONTO_HMAC_SECRET' => 'curto123',
            'VOTO_APP_SECRET' => 'outro-curto',
        ], '');

        self::assertCount(2, $problemas);
        self::assertStringContainsString('PONTO_HMAC_SECRET com menos de 32 caracteres', $problemas[0]);
        self::assertStringContainsString('VOTO_APP_SECRET com menos de 32 caracteres', $problemas[1]);
        self::assertStringNotContainsString('curto123', implode('', $problemas));
    }

    #[TestDox('Ambiente: senha do modelo dentro da URL do banco do Voto também é recusada')]
    public function testAmbienteSenhaDoModeloNaUrlDoVoto(): void
    {
        $modelo = "DATABASE_URL=pgsql://symfony:troque_para_senha_forte@db:5432/saas\n";
        $problemas = (new ConferenteDeSegredos())->conferirAmbiente(['VOTO_DATABASE_URL' => 'pgsql://voto:troque_para_senha_forte@db:5432/voto'], $modelo);

        self::assertCount(1, $problemas);
        self::assertStringContainsString('VOTO_DATABASE_URL', $problemas[0]);
    }

    /** @return array<string, string> as cinco variáveis do WhatsApp, válidas e próprias */
    private static function whatsappValido(): array
    {
        return [
            'WHATSAPP_CRYPTO_KEY' => str_repeat('c7', 32),
            'META_APP_ID' => '1234567890123456',
            'META_APP_SECRET' => str_repeat('d8', 16),
            'META_CONFIG_ID' => '9876543210987654',
            'WHATSAPP_VERIFY_TOKEN' => str_repeat('v', 40),
        ];
    }

    #[TestDox('WhatsApp: as cinco variáveis válidas e próprias, nenhum problema nem aviso; as cinco vazias, só o aviso de desligado')]
    public function testWhatsappOkEDesligado(): void
    {
        $conferente = new ConferenteDeSegredos();
        self::assertSame([], $conferente->conferirWhatsapp(self::whatsappValido(), self::outrosSegredos(), $this->modelo));
        self::assertSame([], $conferente->avisosDoWhatsapp(self::whatsappValido()));

        $vazias = array_fill_keys(ConferenteDeSegredos::VARIAVEIS_DO_WHATSAPP, '');
        self::assertSame([], $conferente->conferirWhatsapp($vazias, self::outrosSegredos(), $this->modelo));
        self::assertCount(1, $conferente->avisosDoWhatsapp($vazias));
        self::assertStringContainsString('desligado', $conferente->avisosDoWhatsapp($vazias)[0]);
    }

    #[TestDox('WhatsApp pela metade: o aviso diz o que falta')]
    public function testWhatsappPelaMetade(): void
    {
        $avisos = (new ConferenteDeSegredos())->avisosDoWhatsapp(['META_CONFIG_ID' => ''] + self::whatsappValido());

        self::assertCount(1, $avisos);
        self::assertStringContainsString('falta META_CONFIG_ID', $avisos[0]);
    }

    /** @return iterable<string, array{string, string, string}> variável, valor ruim, nome que o problema cita */
    public static function whatsappRecusado(): iterable
    {
        yield 'chave de cifra curta' => ['WHATSAPP_CRYPTO_KEY', str_repeat('a', 63), 'WHATSAPP_CRYPTO_KEY'];
        yield 'chave de cifra que não é hexadecimal' => ['WHATSAPP_CRYPTO_KEY', str_repeat('zz', 32), 'WHATSAPP_CRYPTO_KEY'];
        yield 'chave de cifra igual a outro segredo' => ['WHATSAPP_CRYPTO_KEY', strtoupper(str_repeat('ab', 32)), 'WHATSAPP_CRYPTO_KEY'];
        yield 'App Secret fora do formato' => ['META_APP_SECRET', 'segredo-da-meta', 'META_APP_SECRET'];
        yield 'App Secret igual à chave de cifra' => ['META_APP_SECRET', str_repeat('c7', 16) . str_repeat('c7', 16), 'WHATSAPP_CRYPTO_KEY'];
        yield 'App ID com letras' => ['META_APP_ID', 'app-123', 'META_APP_ID'];
        yield 'ID da configuração com letras' => ['META_CONFIG_ID', 'config-123', 'META_CONFIG_ID'];
        yield 'token do webhook curto' => ['WHATSAPP_VERIFY_TOKEN', 'curto-demais', 'WHATSAPP_VERIFY_TOKEN'];
    }

    #[DataProvider('whatsappRecusado')]
    #[TestDox('WhatsApp: $_dataName é recusado sem mostrar o valor')]
    public function testWhatsappRecusado(string $variavel, string $valor, string $citado): void
    {
        $problemas = (new ConferenteDeSegredos())->conferirWhatsapp([$variavel => $valor] + self::whatsappValido(), self::outrosSegredos(), $this->modelo);

        self::assertNotSame([], $problemas);
        self::assertStringContainsString($citado, implode(' ', $problemas));
        self::assertStringNotContainsString($valor, implode(' ', $problemas));
    }

    #[TestDox('WhatsApp: valor igual ao do .env.prod.example é recusado')]
    public function testWhatsappIgualAoModelo(): void
    {
        $chave = str_repeat('e1', 32);
        $modelo = "WHATSAPP_CRYPTO_KEY={$chave}\nMETA_APP_ID=1111111111111111\n";
        $problemas = (new ConferenteDeSegredos())->conferirWhatsapp(
            ['WHATSAPP_CRYPTO_KEY' => strtoupper($chave), 'META_APP_ID' => '1111111111111111'] + self::whatsappValido(),
            self::outrosSegredos(),
            $modelo,
        );

        self::assertCount(2, $problemas);
        self::assertStringContainsString('WHATSAPP_CRYPTO_KEY', $problemas[0]);
        self::assertStringContainsString('META_APP_ID', $problemas[1]);
    }
}
