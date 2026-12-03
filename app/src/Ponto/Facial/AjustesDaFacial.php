<?php

declare(strict_types=1);

namespace App\Ponto\Facial;

use App\Shared\Contract\ConfiguracaoDaPlataforma;

/**
 * Os dois ajustes da facial que o Master muda em Configurações globais (M19.1, spec facial-sem-fornecedor-m19-1, seção
 * 7; PR 5): o limiar de similaridade, que a conferência da batida compara ({@see ComparacaoFacial}), e o número de
 * quadros que a câmera captura, que vai para a tela junto com o desafio. Valem para todos os escritórios, na requisição
 * seguinte à gravação.
 *
 * As faixas moram aqui e o catálogo do Master valida por elas. Valor ilegível ou fora da faixa (gravado por outro
 * caminho) cai no padrão: um limiar perdido nunca abre a conferência para qualquer rosto.
 *
 * O protocolo do serviço facial não muda: o servidor segue aceitando de 6 a 12 quadros ({@see QuadrosDaCaptura}).
 */
final readonly class AjustesDaFacial
{
    public const CAMPO_LIMIAR = 'facialLimiar';
    public const CAMPO_QUADROS = 'facialQuadros';

    /**
     * O piso é o limiar de "mesma pessoa" do SFace, o mesmo que o serviço facial exige entre os quadros de frente
     * (SIMILARIDADE_MESMA_PESSOA). Abaixo dele, a batida aceitaria um rosto que o modelo não considera o da pessoa.
     */
    public const LIMIAR_MINIMO = ComparacaoFacial::LIMIAR_PADRAO;
    public const LIMIAR_MAXIMO = 0.7;

    /**
     * A prova de vida pede quadros de frente, virados e de frente de novo. Com menos de 10 no mesmo tempo de captura,
     * sobram poucos em cada trecho e ela recusa muito mais gente.
     */
    public const QUADROS_MINIMOS = 10;
    public const QUADROS_MAXIMOS = MotorFacial::QUADROS_MAXIMOS;
    public const QUADROS_PADRAO = MotorFacial::QUADROS_MAXIMOS;

    public function __construct(
        private ConfiguracaoDaPlataforma $configuracao,
    ) {
    }

    public function limiar(): float
    {
        $valor = $this->configuracao->valor(self::CAMPO_LIMIAR);
        if (!is_numeric($valor) || (float) $valor < self::LIMIAR_MINIMO || (float) $valor > self::LIMIAR_MAXIMO) {
            return ComparacaoFacial::LIMIAR_PADRAO;
        }

        return (float) $valor;
    }

    public function quadros(): int
    {
        $valor = $this->configuracao->valor(self::CAMPO_QUADROS);
        if (!ctype_digit($valor) || (int) $valor < self::QUADROS_MINIMOS || (int) $valor > self::QUADROS_MAXIMOS) {
            return self::QUADROS_PADRAO;
        }

        return (int) $valor;
    }
}
