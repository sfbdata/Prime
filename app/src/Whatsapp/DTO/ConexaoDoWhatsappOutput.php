<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Whatsapp\Entity\ConexaoWhatsapp;

/**
 * O estado da conexão para a tela, sem o token nem o blob cifrado (spec whatsapp-api-oficial-1812, §3.3). Duas vistas:
 * a do escritório ({@see paraOEscritorio()}) e a do Master ({@see paraOMaster()}), que fica só com estado, origem,
 * número, identificadores da Meta e datas (B5: o Master não vê conteúdo). A foto do perfil não está aqui: ela mora só
 * na Meta e a tela a lê na hora (`whatsapp_conexao_perfil`, decisão A20).
 */
final readonly class ConexaoDoWhatsappOutput
{
    public function __construct(
        public string $situacao,
        public string $origem,
        public ?string $numero,
        public ?string $phoneNumberId,
        public ?string $wabaId,
        public ?string $nomeExibido,
        public ?string $nomeEmAnalise,
        public bool $contaVerificada,
        public ?string $qualidade,
        public string $conectadaEm,
        public ?string $desconectadaEm,
        public string $atualizadaEm,
    ) {
    }

    public static function de(ConexaoWhatsapp $conexao): self
    {
        return new self(
            $conexao->getSituacao()->value,
            $conexao->getOrigem()->value,
            $conexao->getNumeroE164(),
            $conexao->getPhoneNumberId(),
            $conexao->getWabaId(),
            $conexao->getNomeExibido(),
            $conexao->getNomeEmAnalise(),
            $conexao->isContaVerificada(),
            $conexao->getQualidade(),
            $conexao->getConectadaEm()->format(\DATE_ATOM),
            $conexao->getDesconectadaEm()?->format(\DATE_ATOM),
            $conexao->getAtualizadaEm()->format(\DATE_ATOM),
        );
    }

    /**
     * @return array{situacao: string, origem: string, numero: ?string, phoneNumberId: ?string, wabaId: ?string, nomeExibido: ?string, nomeEmAnalise: ?string, contaVerificada: bool, qualidade: ?string, conectadaEm: string, desconectadaEm: ?string, atualizadaEm: string}
     */
    public function paraOEscritorio(): array
    {
        return [
            'situacao' => $this->situacao,
            'origem' => $this->origem,
            'numero' => $this->numero,
            'phoneNumberId' => $this->phoneNumberId,
            'wabaId' => $this->wabaId,
            'nomeExibido' => $this->nomeExibido,
            'nomeEmAnalise' => $this->nomeEmAnalise,
            'contaVerificada' => $this->contaVerificada,
            'qualidade' => $this->qualidade,
            'conectadaEm' => $this->conectadaEm,
            'desconectadaEm' => $this->desconectadaEm,
            'atualizadaEm' => $this->atualizadaEm,
        ];
    }

    /**
     * @return array{situacao: string, origem: string, numero: ?string, phoneNumberId: ?string, wabaId: ?string, conectadaEm: string, desconectadaEm: ?string, atualizadaEm: string}
     */
    public function paraOMaster(): array
    {
        return [
            'situacao' => $this->situacao,
            'origem' => $this->origem,
            'numero' => $this->numero,
            'phoneNumberId' => $this->phoneNumberId,
            'wabaId' => $this->wabaId,
            'conectadaEm' => $this->conectadaEm,
            'desconectadaEm' => $this->desconectadaEm,
            'atualizadaEm' => $this->atualizadaEm,
        ];
    }
}
