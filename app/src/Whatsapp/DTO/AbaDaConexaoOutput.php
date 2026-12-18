<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;

/**
 * O que a aba Conexão mostra (desenho 22, aba "Conexão e conformidade", C01 a C12; spec whatsapp-api-oficial-1812,
 * PR 1.2): a conexão na vista do escritório, o horário e as mensagens automáticas, o aceite dos termos (quem, quando,
 * versão) e os dados do escritório que a prévia e as iniciais usam. Nunca o token. A foto do perfil não está aqui: a
 * tela a lê na Meta na hora (`whatsapp_conexao_perfil`, decisão A20).
 *
 * Valor ausente fica nulo; a tela escreve "Não informado" (A15).
 */
final readonly class AbaDaConexaoOutput
{
    /** A versão gravada pelo aceite do PR 1.1: `whatsapp-v1.0-17-12-2026-e{id}`. */
    private const VERSAO = '/^whatsapp-v(\d+\.\d+)-(\d{2})-(\d{2})-(\d{4})(?:-e\d+)?\z/';

    public function __construct(
        public ?ConexaoDoWhatsappOutput $conexao,
        public ConfiguracaoDoWhatsappOutput $configuracao,
        public ?string $numeroParaExibir,
        public ?string $aceitoPor,
        public ?\DateTimeImmutable $aceitoEm,
        public ?string $versaoGravada,
        public ?string $versaoNumero,
        public ?string $versaoData,
        public string $escritorio,
        public string $iniciais,
        public string $usuario,
        public string $fuso,
        public bool $abertoAgora,
    ) {
    }

    public static function de(?ConexaoWhatsapp $conexao, ConfiguracaoDoWhatsapp $configuracao, Tenant $tenant, User $usuario, \DateTimeImmutable $agora): self
    {
        $aceite = $conexao?->getAceite();
        $versao = $aceite?->getVersao();
        $partes = null !== $versao && 1 === preg_match(self::VERSAO, $versao, $m) ? $m : null;
        $escritorio = trim((string) $tenant->getName());

        return new self(
            null === $conexao ? null : ConexaoDoWhatsappOutput::de($conexao),
            ConfiguracaoDoWhatsappOutput::de($configuracao),
            self::numeroParaExibir($conexao?->getNumeroE164()),
            self::textoOuNulo($aceite?->getUser()->getFullName()),
            $aceite?->getAceitoEm(),
            $versao,
            $partes[1] ?? null,
            null === $partes ? null : $partes[2] . '/' . $partes[3] . '/' . $partes[4],
            $escritorio,
            self::iniciais($escritorio),
            trim((string) $usuario->getFullName()),
            $configuracao->getFuso(),
            $configuracao->estaNoHorario($agora),
        );
    }

    /** "+5561982569322" vira "+55 61 98256-9322", como no desenho; outro formato fica como veio. */
    public static function numeroParaExibir(?string $e164): ?string
    {
        if (null === $e164 || '' === $e164) {
            return null;
        }
        if (1 !== preg_match('/^\+55(\d{2})(\d{4,5})(\d{4})\z/', $e164, $m)) {
            return $e164;
        }

        return '+55 ' . $m[1] . ' ' . $m[2] . '-' . $m[3];
    }

    /** As iniciais do escritório, pela regra do desenho (`ini()`): a primeira letra das duas primeiras palavras. */
    public static function iniciais(string $nome): string
    {
        $palavras = preg_split('/\s+/u', trim((string) preg_replace('/·.*/u', '', $nome)), -1, \PREG_SPLIT_NO_EMPTY) ?: [];

        return mb_substr($palavras[0] ?? '', 0, 1) . mb_substr($palavras[1] ?? '', 0, 1);
    }

    private static function textoOuNulo(?string $texto): ?string
    {
        $texto = trim((string) $texto);

        return '' === $texto ? null : $texto;
    }
}
