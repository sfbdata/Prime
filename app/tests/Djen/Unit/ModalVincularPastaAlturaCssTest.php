<?php

declare(strict_types=1);

namespace App\Tests\Djen\Unit;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Pedido do Samuel (11/12): no "Vincular a uma pasta" do Push, um processo com muitas partes empurrava o
 * "+ Abrir nova pasta" para fora da tela. A caixa fica no máximo da altura da janela, as partes rolam em 3 linhas e
 * a lista encolhe; o rodapé fica à vista. Só o modal da pasta muda: o do apelido da OAB usa a mesma caixa e fica igual.
 * Que aparece certo na tela é do smoke do dono.
 */
final class ModalVincularPastaAlturaCssTest extends TestCase
{
    private const CSS = __DIR__ . '/../../../public/css/push-processual.css';

    #[TestDox('A caixa do Vincular a uma pasta cabe na janela e as partes longas rolam, sem esconder o rodapé')]
    public function testRodapeSempreVisivel(): void
    {
        $css = (string) file_get_contents(self::CSS);

        self::assertStringContainsString('[data-pp-modal-pasta] .pp-modal__caixa { max-height: calc(100vh - 24px); display: flex; flex-direction: column; }', $css);
        self::assertStringContainsString('[data-pp-modal-pasta] .pp-modal__caixa > .pp-modal__corpo { flex: 1 1 auto; min-height: 0; overflow-y: auto; }', $css);
        self::assertStringContainsString('[data-pp-modal-pasta] .pp-modal__caixa { max-height: calc(100dvh - 24px); }', $css);
        self::assertStringContainsString('[data-pp-modal-pasta] .pp-modal__corpo > .pp-modal__proc > span { display: block; max-height: 4.5em; line-height: 1.5; overflow-y: auto;', $css);
        self::assertStringContainsString('[data-pp-modal-pasta] .pp-modal__corpo > .pp-modal__lista { flex: 1 1 auto; min-height: 96px; }', $css);
        self::assertStringContainsString('[data-pp-modal-pasta] .pp-modal__corpo > .pp-modal__rodape { flex: none; }', $css);
    }

    #[TestDox('A caixa geral do modal (usada também no apelido da OAB) continua sem limite de altura')]
    public function testCaixaGeralIgual(): void
    {
        $css = (string) file_get_contents(self::CSS);

        self::assertStringContainsString('.pp-modal__caixa { pointer-events: auto; width: min(480px, 100%); background: #fff;', $css);
        self::assertStringNotContainsString("\n.pp-modal__caixa { max-height", $css);
    }
}
