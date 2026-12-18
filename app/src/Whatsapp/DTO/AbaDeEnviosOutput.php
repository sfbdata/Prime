<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

/**
 * O que a aba Envios (desenho 22, F105 a F115) recebe ao abrir: os modelos aprovados que já estão na Meta (o select
 * "Modelo aprovado", com o texto, a quantidade de variáveis e os exemplos para os campos das variáveis), a prévia do
 * primeiro deles com os KPIs e o "Fora da lista", o envio em andamento (a barra da fila, ou nulo), as campanhas
 * agendadas (cada uma na barra da fila, com Cancelar) e o ritmo da fila em segundos (o "próxima em Ns").
 */
final readonly class AbaDeEnviosOutput
{
    /**
     * @param list<array{id: int, nome: string, categoria: string, texto: string, variaveis: int, exemplos: list<string>}>                                                 $modelos
     * @param array{elegiveis: int, fora: int, fora_por_motivo: list<array{motivo: string, rotulo: string, quantos: int}>, limite: ?int, previa: ?string, contato_da_previa: ?string} $previa
     * @param list<AndamentoDaCampanhaOutput>                                                                                                                              $agendadas
     */
    public function __construct(
        public array $modelos,
        public array $previa,
        public ?AndamentoDaCampanhaOutput $andamento,
        public array $agendadas,
        public int $ritmoEmSegundos,
    ) {
    }
}
