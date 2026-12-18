<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\ConfiguracaoDoWhatsappOutput;
use App\Whatsapp\DTO\DefinirHorarioDoWhatsappInput;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Enum\DiasDeAtendimento;
use App\Whatsapp\Exception\PedidoDaConexaoInvalido;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\Service\PrimarioNaConexaoDoWhatsapp;

/**
 * O primário escolhe os dias e o horário de atendimento (C07 do desenho): cada mudança grava na hora. O aviso de
 * ausência usa este horário. O fim precisa ser depois do início (sem virada de meia-noite); a regra é da entidade.
 */
final class DefinirHorarioDoWhatsappUseCase
{
    private const HORA = '/^(?:[01]\d|2[0-3]):[0-5]\d\z/';

    public function __construct(
        private readonly PrimarioNaConexaoDoWhatsapp $primario,
        private readonly ConfiguracaoDoWhatsappRepository $configuracoes,
    ) {
    }

    /**
     * @throws SoOPrimarioConfiguraOWhatsapp
     * @throws PedidoDaConexaoInvalido
     */
    public function executar(DefinirHorarioDoWhatsappInput $input): ConfiguracaoDoWhatsappOutput
    {
        $this->primario->exigir($input->usuario, $input->tenant);
        $dias = DiasDeAtendimento::tryFrom($input->dias) ?? throw new PedidoDaConexaoInvalido('whatsapp.conexao.recusa.dias_invalidos');
        if (1 !== preg_match(self::HORA, $input->inicio) || 1 !== preg_match(self::HORA, $input->fim)) {
            throw new PedidoDaConexaoInvalido('whatsapp.conexao.recusa.horario_invalido');
        }

        $configuracao = $this->configuracaoDo($input->tenant);
        try {
            $configuracao->definirHorario($dias, new \DateTimeImmutable($input->inicio), new \DateTimeImmutable($input->fim), $input->usuario);
        } catch (\DomainException) {
            throw new PedidoDaConexaoInvalido('whatsapp.conexao.recusa.horario_fim_antes');
        }
        $this->configuracoes->salvar($configuracao, flush: true);

        return ConfiguracaoDoWhatsappOutput::de($configuracao);
    }

    private function configuracaoDo(Tenant $tenant): ConfiguracaoDoWhatsapp
    {
        return $this->configuracoes->doEscritorio($tenant) ?? new ConfiguracaoDoWhatsapp($tenant);
    }
}
