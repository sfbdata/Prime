<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/**
 * O que a conferência de um código do dia respondeu (F120 e F64, C27). O valor vira o sufixo das chaves de tradução
 * `whatsapp.codigo_do_dia.resultado.<valor>.*` (título, descrição e texto pronto do desenho).
 */
enum ResultadoDoCodigo: string
{
    /** É o código de hoje do escritório. */
    case Confere = 'confere';
    /** Era o código de ontem: venceu à meia-noite. */
    case Vencido = 'vencido';
    /** Tem o formato certo, mas não é de hoje nem de ontem: trate como golpe. */
    case NaoConfere = 'nao_confere';
    /** Não tem duas letras e três números. */
    case FormatoInvalido = 'formato_invalido';

    /** Vencido e não confere abrem o caminho do aviso aos clientes (`segGolpe` do desenho). */
    public function pedeAviso(): bool
    {
        return self::Vencido === $this || self::NaoConfere === $this;
    }
}
