<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * O .dockerignore repete as regras de chaves e credenciais do .gitignore: arquivo de chave que aparecer dentro de
 * `app/` não vai para uma camada da imagem.
 */
#[CoversNothing]
final class DockerignoreSemChavesArquiteturaTest extends TestCase
{
    #[TestDox('o .dockerignore exclui chaves, certificados e credenciais de serviço')]
    public function testDockerignoreExcluiChaves(): void
    {
        $arquivo = \dirname(__DIR__, 3) . '/.dockerignore';
        self::assertFileExists($arquivo);
        $linhas = array_map('trim', file($arquivo, \FILE_IGNORE_NEW_LINES) ?: []);

        foreach (['**/*.pem', '**/*.key', '**/*.p12', '**/*.pfx', '**/id_rsa*', '**/client_secret*.json', '**/*service-account*.json', 'certs'] as $regra) {
            self::assertContains($regra, $linhas, 'Falta no .dockerignore: ' . $regra);
        }
    }
}
