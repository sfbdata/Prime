<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Termo\Entity\AceiteTermo;
use App\Termo\Enum\OrigemDoAceite;
use App\Termo\Repository\AceiteTermoRepository;
use App\Whatsapp\DTO\AceitarTermosDoWhatsappInput;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Enum\OrigemDaConexao;
use App\Whatsapp\Enum\SituacaoDaConexao;
use App\Whatsapp\Exception\AceiteDoWhatsappRecusadoException;
use App\Whatsapp\Exception\ConexaoDoWhatsappEmAndamentoException;
use App\Whatsapp\Exception\SoOPrimarioConectaOWhatsappException;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\VersaoDoAceiteDoWhatsapp;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * "Li e aceito. Conectar WhatsApp." (F13 do desenho 22, spec whatsapp-api-oficial-1812 §2.1): o primário aceita os
 * quatro termos (C02) e a conexão do escritório passa a `conectando`. O cadastro na Meta (Embedded Signup) vem depois,
 * no PR 1.2, e é ele que grava o número (`ConexaoWhatsapp::concluir()`).
 *
 * Grava o aceite (origem `whatsapp`, versão {@see VersaoDoAceiteDoWhatsapp}, que leva o escritório) e cria ou recomeça
 * a conexão, num flush só. O índice único do aceite é usuário + versão + origem: quem reconecta reaproveita o próprio
 * aceite deste escritório, e o primário de dois escritórios aceita em cada um.
 */
final class AceitarTermosDoWhatsappUseCase
{
    /** As quatro declarações do desenho (t1 a t4), na ordem da tela. */
    public const TERMOS = ['responsavel', 'servicos_oficiais', 'politicas_da_meta', 'tratamento_de_dados'];

    /** Mínimo do desenho ("10+ dígitos") e máximo do E.164. */
    public const MINIMO_DE_DIGITOS = 10;
    public const MAXIMO_DE_DIGITOS = 15;

    public function __construct(
        private readonly PrimarioDoWhatsapp $primario,
        private readonly AceiteTermoRepository $aceites,
        private readonly ConexaoWhatsappRepository $conexoes,
    ) {
    }

    /**
     * @throws SoOPrimarioConectaOWhatsappException quem pede não é primário do escritório
     * @throws AceiteDoWhatsappRecusadoException     número curto, declaração faltando, ou número já
     *                                               conectado
     * @throws ConexaoDoWhatsappEmAndamentoException outro aceite do mesmo escritório gravou antes, ao mesmo tempo
     */
    public function executar(AceitarTermosDoWhatsappInput $input): void
    {
        $this->primario->exigir($input->usuario, $input->tenant);
        self::exigirTermosENumero($input);

        $conexao = $this->conexoes->doEscritorio($input->tenant);
        if ($conexao !== null && \in_array($conexao->getSituacao(), [SituacaoDaConexao::Conectada, SituacaoDaConexao::Suspensa], true)) {
            throw AceiteDoWhatsappRecusadoException::jaConectado();
        }

        $aceite = $this->aceiteDoUsuario($input);
        if ($conexao === null) {
            $conexao = new ConexaoWhatsapp($input->tenant, OrigemDaConexao::CadastroMeta, $aceite, $input->usuario);
        } else {
            $conexao->recomecar(OrigemDaConexao::CadastroMeta, $aceite, $input->usuario);
        }

        $this->gravar($conexao);
    }

    /** O índice único por escritório decide a corrida entre dois aceites simultâneos; o perdedor não vira 500. */
    private function gravar(ConexaoWhatsapp $conexao): void
    {
        try {
            $this->conexoes->salvar($conexao, flush: true);
        } catch (UniqueConstraintViolationException $e) {
            throw new ConexaoDoWhatsappEmAndamentoException($e);
        }
    }

    private static function exigirTermosENumero(AceitarTermosDoWhatsappInput $input): void
    {
        foreach (self::TERMOS as $termo) {
            if (!\in_array($termo, $input->termosAceitos, true)) {
                throw AceiteDoWhatsappRecusadoException::termosIncompletos();
            }
        }
        $digitos = \strlen($input->digitosDoNumero());
        if ($digitos < self::MINIMO_DE_DIGITOS || $digitos > self::MAXIMO_DE_DIGITOS) {
            throw AceiteDoWhatsappRecusadoException::numeroCurto();
        }
    }

    /** O aceite novo (ainda sem flush) ou o que o usuário já deu nesta versão, neste mesmo escritório. */
    private function aceiteDoUsuario(AceitarTermosDoWhatsappInput $input): AceiteTermo
    {
        $versao = VersaoDoAceiteDoWhatsapp::vigente((int) $input->tenant->getId())->texto();
        $existente = $this->aceites->doUsuarioNaVersaoEOrigem($input->usuario, $versao, OrigemDoAceite::Whatsapp);
        if ($existente !== null) {
            return $existente;
        }

        $aceite = new AceiteTermo(
            user: $input->usuario,
            versao: $versao,
            ip: mb_substr($input->ip, 0, 45),
            userAgent: $input->userAgent,
            tenant: $input->tenant,
            origem: OrigemDoAceite::Whatsapp,
        );
        $this->aceites->salvar($aceite);

        return $aceite;
    }
}
