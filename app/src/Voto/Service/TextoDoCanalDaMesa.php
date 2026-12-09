<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Voto\Entity\MensagemDaMesa;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Texto do Canal com a mesa (mensagem ou resposta): limpo, de 1 a 1000 caracteres, recusado com a frase do catálogo. */
final class TextoDoCanalDaMesa
{
    private function __construct()
    {
    }

    /** @throws OperacaoInvalidaNaAssembleiaException */
    public static function valido(string $texto, TranslatorInterface $tradutor): string
    {
        $texto = trim($texto);
        if ('' === $texto) {
            throw new OperacaoInvalidaNaAssembleiaException($tradutor->trans('voto.assembleia.canal.escreva'));
        }
        if (mb_strlen($texto) > MensagemDaMesa::MAXIMO_DO_TEXTO) {
            throw new OperacaoInvalidaNaAssembleiaException($tradutor->trans('voto.assembleia.canal.texto_longo', ['n' => MensagemDaMesa::MAXIMO_DO_TEXTO]));
        }

        return $texto;
    }
}
