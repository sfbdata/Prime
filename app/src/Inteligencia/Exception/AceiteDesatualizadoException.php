<?php

declare(strict_types=1);

namespace App\Inteligencia\Exception;

/**
 * O escritório deu o aceite da BlueJus IA numa versão do texto que não cita os documentos ({@see \App\Inteligencia\Enum\VersaoDoAceiteDaIa}):
 * a IA segue valendo para o resto, mas o "Ler N documentos" não sai. O controller responde 409 com a mensagem;
 * nada é persistido nem conta no limitador.
 */
final class AceiteDesatualizadoException extends \DomainException
{
    public const MOTIVO = 'aceite_desatualizado';

    public function __construct(string $mensagem = 'A leitura de documentos espera o aceite novo do escritório: o administrador renova o aceite na configuração da BlueJus IA.')
    {
        parent::__construct($mensagem);
    }

    /** O aceite ainda não cita as conversas do WhatsApp ({@see \App\Inteligencia\Enum\VersaoDoAceiteDaIa::ComConversasDoWhatsapp}). */
    public static function semConversasDoWhatsapp(): self
    {
        return new self('A IA nas conversas do WhatsApp espera o aceite novo do escritório: o administrador renova o aceite na configuração da BlueJus IA.');
    }

    public function motivo(): string
    {
        return self::MOTIVO;
    }
}
