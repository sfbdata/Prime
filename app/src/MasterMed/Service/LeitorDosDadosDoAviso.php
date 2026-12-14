<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\CadastroDeAvisoInput;
use App\MasterMed\Exception\CadastroDeAvisoRecusado;

/**
 * Confere e normaliza o que o Master digitou em "Novo aviso" (spec master-med 4 regra 13; 7.3, `aviso.publicar`). Tudo o
 * que a ordem do Med exige é conferido aqui, para que ela nunca seja recusada pelo formato depois:
 * - título de 1 a 80 caracteres e texto de 1 a 500, contados depois do trim, em UTF-8 válido e sem caractere de controle;
 *   só o texto aceita quebra de linha (`\r\n` e `\r` viram `\n`);
 * - "Some em" opcional: a partir de AMANHÃ (hoje e o passado são recusados) e até {@see ANOS_DE_PRAZO} anos à frente. Vale
 *   até o fim do dia escolhido, no fuso do sistema.
 */
final class LeitorDosDadosDoAviso
{
    public const MAXIMO_DO_TITULO = 80;
    public const MAXIMO_DO_TEXTO = 500;
    public const ANOS_DE_PRAZO = 5;

    /**
     * `$hoje` é o dia de hoje no fuso do sistema, à meia-noite.
     *
     * @return array{titulo: string, texto: string, expiraEm: ?\DateTimeImmutable}
     */
    public function ler(CadastroDeAvisoInput $input, \DateTimeImmutable $hoje): array
    {
        return [
            'titulo' => self::texto($input->titulo, self::MAXIMO_DO_TITULO, false, CadastroDeAvisoRecusado::TITULO_INVALIDO),
            'texto' => self::texto($input->texto, self::MAXIMO_DO_TEXTO, true, CadastroDeAvisoRecusado::TEXTO_INVALIDO),
            'expiraEm' => $this->expiraEm($input->expira, $hoje),
        ];
    }

    private static function texto(string $texto, int $maximo, bool $aceitaQuebra, string $codigo): string
    {
        if (!mb_check_encoding($texto, 'UTF-8')) {
            throw new CadastroDeAvisoRecusado($codigo);
        }
        $limpo = trim($aceitaQuebra ? str_replace(["\r\n", "\r"], "\n", $texto) : $texto);
        $semQuebra = $aceitaQuebra ? str_replace("\n", '', $limpo) : $limpo;
        if ($limpo === '' || mb_strlen($limpo) > $maximo || preg_match('/\p{Cc}/u', $semQuebra) === 1) {
            throw new CadastroDeAvisoRecusado($codigo);
        }

        return $limpo;
    }

    private function expiraEm(string $texto, \DateTimeImmutable $hoje): ?\DateTimeImmutable
    {
        $texto = trim($texto);
        if ($texto === '') {
            return null;
        }
        $dia = InstanteDoMed::data($texto) ?? throw new CadastroDeAvisoRecusado(CadastroDeAvisoRecusado::EXPIRA_INVALIDA);
        $inicioDeHoje = $hoje->format('Y-m-d');
        if ($dia->format('Y-m-d') <= $inicioDeHoje) {
            throw new CadastroDeAvisoRecusado(CadastroDeAvisoRecusado::EXPIRA_ATE_HOJE);
        }
        if ($dia->format('Y-m-d') > $hoje->modify('+' . self::ANOS_DE_PRAZO . ' years')->format('Y-m-d')) {
            throw new CadastroDeAvisoRecusado(CadastroDeAvisoRecusado::EXPIRA_INVALIDA);
        }

        return new \DateTimeImmutable($dia->format('Y-m-d') . ' 23:59:59', $hoje->getTimezone());
    }
}
