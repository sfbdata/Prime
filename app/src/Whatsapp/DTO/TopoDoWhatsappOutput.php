<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;

/**
 * Os três selos do topo da tela com o número conectado (desenho 22, linhas 271 e 272): "Conectado · {número}", a conta
 * verificada ou pendente e o expediente aberto ou fora do horário, com os dias e as horas na dica. Todos do escritório
 * veem; nada aqui é do primário.
 */
final readonly class TopoDoWhatsappOutput
{
    public function __construct(
        public ?string $numero,
        public bool $verificada,
        public bool $abertoAgora,
        public string $dias,
        public string $inicio,
        public string $fim,
    ) {
    }

    public static function de(ConexaoWhatsapp $conexao, ConfiguracaoDoWhatsapp $configuracao, \DateTimeImmutable $agora): self
    {
        return new self(
            AbaDaConexaoOutput::numeroParaExibir($conexao->getNumeroE164()),
            $conexao->isContaVerificada(),
            $configuracao->estaNoHorario($agora),
            $configuracao->getDias()->value,
            $configuracao->getHoraInicio()->format('H:i'),
            $configuracao->getHoraFim()->format('H:i'),
        );
    }
}
