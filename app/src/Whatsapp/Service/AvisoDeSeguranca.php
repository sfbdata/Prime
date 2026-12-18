<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

/**
 * O aviso de segurança que o escritório manda ao cliente ("Enviar aviso ao cliente" do F120, e a base do Alerta):
 * explica que o número é o único canal e como conferir uma cobrança pelo código do dia.
 *
 * Leva a frase única da decisão B11, a mesma da boas-vindas ({@see \App\Whatsapp\Entity\ConfiguracaoDoWhatsapp::BOAS_VINDAS_PADRAO}).
 * O texto do protótipo dizia que o escritório não pede código, o que contradiz o código do dia: saiu.
 */
final class AvisoDeSeguranca
{
    /** A frase da B11, em todo texto ao cliente que fala de senha ou de código. */
    public const FRASE_B11 = 'Nunca pedimos senha ou código de banco. O código do dia serve só para você conferir que é o escritório.';

    public const TEXTO = 'Aviso de segurança do escritório {escritorio}. Este é o nosso único canal de WhatsApp: {numero}. Não pedimos pagamento ou PIX por outro número, e não mudamos de número sem avisar por aqui. ' . self::FRASE_B11 . ' Por causa dos golpes aplicados em nome de escritórios, adotamos uma conferência simples: se alguém falar com o senhor ou a senhora em nome do escritório pedindo qualquer pagamento, peça a essa pessoa o código de verificação do dia e escreva esse código aqui nesta conversa. Respondemos na hora se é verdadeiro ou falso. Até essa resposta, não faça nenhum pagamento e não clique em links.';

    /** O aviso com o nome do escritório e o número conectado. */
    public static function montar(string $escritorio, string $numero): string
    {
        return strtr(self::TEXTO, ['{escritorio}' => $escritorio, '{numero}' => $numero]);
    }
}
