<?php

declare(strict_types=1);

namespace App\Integracao\DTO;

/**
 * O que a seção INTEGRAÇÕES do modal mostra (desenho bj-config.js, `fbUi`). Datas e frases já vêm prontas, no idioma
 * da pessoa; o JS só põe na tela. O `codigo` (`XXXX-XXXX`) só vem na resposta de quem acabou de gerá-lo: o servidor
 * guarda apenas o resumo e não consegue mostrá-lo de novo.
 */
final class IntegracaoFinblueOutput
{
    /**
     * @param list<array{em: string, texto: string}> $historico
     * @param array{contrato: bool, identificacao: bool, modo: string} $documentos as chaves dos "Documentos da pasta enviados ao FinBlue"
     */
    public function __construct(
        public readonly string $estado,
        public readonly ?string $codigo,
        public readonly ?int $restam,
        public readonly ?string $organizacao,
        public readonly ?string $vinculadoEm,
        public readonly ?string $por,
        public readonly string $ultimaConsulta,
        public readonly array $historico,
        public readonly array $documentos = ['contrato' => false, 'identificacao' => false, 'modo' => 'referencia'],
    ) {
    }

    /** @return array<string, mixed> */
    public function paraResposta(): array
    {
        return [
            'estado' => $this->estado,
            'codigo' => $this->codigo,
            'restam' => $this->restam,
            'organizacao' => $this->organizacao,
            'vinculadoEm' => $this->vinculadoEm,
            'por' => $this->por,
            'ultimaConsulta' => $this->ultimaConsulta,
            'historico' => $this->historico,
            'documentos' => $this->documentos,
        ];
    }
}
