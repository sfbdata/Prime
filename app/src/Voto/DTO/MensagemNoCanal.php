<?php

declare(strict_types=1);

namespace App\Voto\DTO;

use App\Voto\Entity\MensagemDaMesa;

/**
 * Uma mensagem do Canal com a mesa como a tela mostra (desenho 18 de 09/12/26): autor, quando, votação, texto, a resposta
 * da mesa e o selo de estado ("Respondida", "Com {nome}", "Aguardando a mesa"). `podeResponder`/`podeEncaminhar` e os
 * `destinos` (id da conta => "nome · papel") só valem na tela da equipe; na do morador vêm falsos e vazios.
 */
final class MensagemNoCanal
{
    public const RESPONDIDA = 'respondida';
    public const ENCAMINHADA = 'encaminhada';
    public const AGUARDANDO = 'aguardando';

    /** @param array<int, string> $destinos */
    public function __construct(
        public readonly int $id,
        public readonly string $autor,
        public readonly ?string $unidade,
        public readonly \DateTimeImmutable $quando,
        public readonly ?string $votacao,
        public readonly string $texto,
        public readonly ?string $resposta,
        public readonly string $estado,
        public readonly ?string $encaminhadaPara,
        public readonly bool $podeResponder = false,
        public readonly bool $podeEncaminhar = false,
        public readonly array $destinos = [],
    ) {
    }

    /** @param array<int, string> $destinos */
    public static function daMensagem(MensagemDaMesa $mensagem, bool $podeResponder = false, bool $podeEncaminhar = false, array $destinos = []): self
    {
        return new self(
            (int) $mensagem->getId(),
            $mensagem->getNomeDoAutor(),
            $mensagem->getRotuloDaUnidade(),
            $mensagem->getCriadaEm(),
            $mensagem->getPauta()?->getTitulo(),
            $mensagem->getTexto(),
            $mensagem->getResposta(),
            self::estadoDe($mensagem),
            $mensagem->getEncaminhadaParaNome(),
            $podeResponder,
            $podeEncaminhar,
            $destinos,
        );
    }

    private static function estadoDe(MensagemDaMesa $mensagem): string
    {
        if ($mensagem->respondida()) {
            return self::RESPONDIDA;
        }

        return null !== $mensagem->getEncaminhadaParaNome() ? self::ENCAMINHADA : self::AGUARDANDO;
    }
}
