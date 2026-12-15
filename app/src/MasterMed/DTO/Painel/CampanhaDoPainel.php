<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/**
 * Uma linha da aba Comercial e e-mails (spec master-med 9, PR 9c; desenho 21, V.com L459-469): a campanha que o Master do
 * BlueJus enviou pela Central de envios aberta para o Med. Só o resumo: nome (ou o assunto), público, data, enviados,
 * abertura e situação. Nunca o e-mail de um destinatário, o HTML da campanha nem o nome de um contato.
 */
final readonly class CampanhaDoPainel
{
    public const ENVIADA = 'enviada';
    public const PROGRAMADA = 'programada';
    public const ENVIANDO = 'enviando';
    public const CANCELADA = 'cancelada';

    public function __construct(
        /** O nome da campanha; sem nome, o assunto. */
        public string $nome,
        /** A chave do público ou o texto gravado, quando a chave não é uma das conhecidas. */
        public string $publico,
        /** `$publico` é uma das chaves da Central (a tela traduz o rótulo). */
        public bool $publicoConhecido,
        /** A data agendada ou, sem ela, a da criação (fuso do sistema). */
        public \DateTimeImmutable $envio,
        public int $enviados,
        /** De 1 a 100; nulo quando não há abertura, a leitura não é rastreada ou ninguém recebeu. */
        public ?int $abertura,
        /** Um dos selos acima. */
        public string $situacao,
    ) {
    }

    /** O selo da situação: só "Enviada" é verde. */
    public function seloDaSituacao(): string
    {
        return $this->situacao === self::ENVIADA ? 'ok' : ($this->situacao === self::CANCELADA ? 'no' : 'az');
    }
}
