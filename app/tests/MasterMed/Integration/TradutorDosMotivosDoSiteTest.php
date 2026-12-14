<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Integration;

use App\MasterMed\Service\TradutorDosMotivosDoSite;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Cada código que o Med manda em `motivosDoSite` tem o seu texto nos dois idiomas. Código novo no Med
 * (`MontadorDeConta::site()`) entra aqui e no tradutor juntos: sem isso o Master lê só "outro motivo".
 */
#[CoversClass(TradutorDosMotivosDoSite::class)]
final class TradutorDosMotivosDoSiteTest extends KernelTestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function codigos(): iterable
    {
        // O que o Med envia hoje.
        yield 'CRM vazio' => ['sem_registro_profissional', 'CRM não informado', 'CRM not provided'];
        yield 'retido pelo Master' => ['master', 'retido pelo Master', 'held by the Master'];
        yield 'conta suspensa' => ['conta_suspensa', 'conta suspensa', 'account suspended'];
        yield 'conta excluída' => ['conta_excluida', 'conta excluída', 'account deleted'];
        // Previstos no contrato, que o Med ainda não envia.
        yield 'questionário' => ['questionario_incompleto', 'questionário incompleto', 'questionnaire incomplete'];
        yield 'RQE' => ['rqe_nao_conferido', 'RQE não conferido', 'RQE not checked'];
    }

    #[DataProvider('codigos')]
    #[TestDox('o código do Med vira o texto próprio, em pt_BR e em en')]
    public function testCodigoConhecido(string $codigo, string $emPortugues, string $emIngles): void
    {
        self::assertSame([$emPortugues], $this->tradutor('pt_BR')->traduzir([$codigo], null));
        self::assertSame([$emIngles], $this->tradutor('en')->traduzir([$codigo], null));
    }

    #[TestDox('código desconhecido continua "outro motivo", sem mostrar o código cru')]
    public function testCodigoDesconhecido(): void
    {
        self::assertSame(['outro motivo'], $this->tradutor('pt_BR')->traduzir(['codigo_que_nao_existe', 42], null));
    }

    private function tradutor(string $idioma): TradutorDosMotivosDoSite
    {
        $textos = self::getContainer()->get(TranslatorInterface::class);
        $textos->setLocale($idioma);

        return new TradutorDosMotivosDoSite($textos);
    }
}
