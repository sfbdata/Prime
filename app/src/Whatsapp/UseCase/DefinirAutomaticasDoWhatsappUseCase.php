<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Whatsapp\DTO\ConfiguracaoDoWhatsappOutput;
use App\Whatsapp\DTO\DefinirAutomaticasDoWhatsappInput;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Exception\PedidoDaConexaoInvalido;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\Service\PrimarioNaConexaoDoWhatsapp;

/**
 * O primário liga, desliga e escreve as mensagens automáticas (C09 a C12 do desenho): boas-vindas no primeiro contato e
 * aviso de ausência fora do horário. Cada texto tem até 1000 caracteres; mensagem ligada precisa de texto (a Meta
 * recusa mensagem vazia).
 */
final class DefinirAutomaticasDoWhatsappUseCase
{
    public const LIMITE_DO_TEXTO = 1000;

    public function __construct(
        private readonly PrimarioNaConexaoDoWhatsapp $primario,
        private readonly ConfiguracaoDoWhatsappRepository $configuracoes,
    ) {
    }

    /**
     * @throws SoOPrimarioConfiguraOWhatsapp
     * @throws PedidoDaConexaoInvalido
     */
    public function executar(DefinirAutomaticasDoWhatsappInput $input): ConfiguracaoDoWhatsappOutput
    {
        $this->primario->exigir($input->usuario, $input->tenant);
        if (null === $input->boasVindasLigada || null === $input->ausenciaLigada || null === $input->boasVindasTexto || null === $input->ausenciaTexto) {
            throw new PedidoDaConexaoInvalido('whatsapp.conexao.recusa.automaticas_invalidas');
        }
        $boasVindas = self::textoValido($input->boasVindasTexto, $input->boasVindasLigada);
        $ausencia = self::textoValido($input->ausenciaTexto, $input->ausenciaLigada);

        $configuracao = $this->configuracoes->doEscritorio($input->tenant) ?? new ConfiguracaoDoWhatsapp($input->tenant);
        $configuracao->definirAutomaticas($input->boasVindasLigada, $boasVindas, $input->ausenciaLigada, $ausencia, $input->usuario);
        $this->configuracoes->salvar($configuracao, flush: true);

        return ConfiguracaoDoWhatsappOutput::de($configuracao);
    }

    private static function textoValido(string $texto, bool $ligada): string
    {
        $limpo = trim($texto);
        if (mb_strlen($limpo) > self::LIMITE_DO_TEXTO) {
            throw new PedidoDaConexaoInvalido('whatsapp.conexao.recusa.texto_longo');
        }
        if ($ligada && '' === $limpo) {
            throw new PedidoDaConexaoInvalido('whatsapp.conexao.recusa.texto_vazio');
        }

        return $limpo;
    }
}
