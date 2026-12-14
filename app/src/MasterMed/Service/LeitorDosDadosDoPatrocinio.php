<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\CadastroDePatrocinioInput;
use App\MasterMed\Enum\SegmentoDoPatrocinio;
use App\MasterMed\Exception\CadastroDePatrocinioRecusado;

/**
 * Confere e normaliza o que o Master digitou em "Novo patrocínio" (spec master-med 4 regra 17; 7.3, `patrocinio.publicar`).
 * Tudo o que a ordem do Med exige é conferido aqui, para que a ordem nunca seja recusada pelo formato depois:
 * - patrocinador 1 a 80 caracteres, peça 1 a 160, segmento um da lista fechada (Farmácia, Hospital, Laboratório), sem
 *   caractere de controle e em UTF-8 válido;
 * - valor mensal maior que 0 e até R$ 1.000.000,00, até duas casas, vírgula ou ponto;
 * - início `AAAA-MM-DD`; fim opcional, não antes do início e não no passado (de hoje em diante);
 * - UFs opcionais, separadas por vírgula, espaço ou ponto e vírgula: só as 27 UFs reais, sem repetir; vazio é todas.
 */
final class LeitorDosDadosDoPatrocinio
{
    public const MAXIMO_DO_VALOR_EM_CENTAVOS = 100_000_000;

    public const UFS = [
        'AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR',
        'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO',
    ];

    /**
     * @return array{patrocinador: string, segmento: string, peca: string, valorMensalCentavos: int, inicio: \DateTimeImmutable, fim: ?\DateTimeImmutable, ufs: ?list<string>}
     */
    public function ler(CadastroDePatrocinioInput $input, \DateTimeImmutable $hoje): array
    {
        $inicio = InstanteDoMed::data(trim($input->inicio)) ?? throw new CadastroDePatrocinioRecusado(CadastroDePatrocinioRecusado::INICIO_INVALIDO);

        return [
            'patrocinador' => self::texto($input->patrocinador, 80, CadastroDePatrocinioRecusado::PATROCINADOR_INVALIDO),
            'segmento' => (SegmentoDoPatrocinio::tryFrom(trim($input->segmento)) ?? throw new CadastroDePatrocinioRecusado(CadastroDePatrocinioRecusado::SEGMENTO_INVALIDO))->value,
            'peca' => self::texto($input->peca, 160, CadastroDePatrocinioRecusado::PECA_INVALIDA),
            'valorMensalCentavos' => $this->valor($input->valor),
            'inicio' => $inicio,
            'fim' => $this->fim($input->fim, $inicio, $hoje),
            'ufs' => $this->ufs($input->ufs),
        ];
    }

    private static function texto(string $texto, int $maximo, string $codigo): string
    {
        $limpo = trim($texto);
        if ($limpo === '' || !mb_check_encoding($limpo, 'UTF-8') || mb_strlen($limpo) > $maximo || preg_match('/\p{Cc}/u', $limpo) === 1) {
            throw new CadastroDePatrocinioRecusado($codigo);
        }

        return $limpo;
    }

    private function valor(string $texto): int
    {
        $centavos = LeitorDoOrcamentoDoChamado::emCentesimos(preg_replace('/^R\$/iu', '', trim($texto)) ?? $texto);
        if ($centavos === null || $centavos < 1 || $centavos > self::MAXIMO_DO_VALOR_EM_CENTAVOS) {
            throw new CadastroDePatrocinioRecusado(CadastroDePatrocinioRecusado::VALOR_INVALIDO);
        }

        return $centavos;
    }

    private function fim(string $texto, \DateTimeImmutable $inicio, \DateTimeImmutable $hoje): ?\DateTimeImmutable
    {
        if (trim($texto) === '') {
            return null;
        }
        $fim = InstanteDoMed::data(trim($texto)) ?? throw new CadastroDePatrocinioRecusado(CadastroDePatrocinioRecusado::FIM_INVALIDO);
        if ($fim < $inicio) {
            throw new CadastroDePatrocinioRecusado(CadastroDePatrocinioRecusado::FIM_ANTES_DO_INICIO);
        }
        if ($fim->format('Y-m-d') < $hoje->format('Y-m-d')) {
            throw new CadastroDePatrocinioRecusado(CadastroDePatrocinioRecusado::FIM_NO_PASSADO);
        }

        return $fim;
    }

    /** @return list<string>|null nulo = todas as contas */
    private function ufs(string $texto): ?array
    {
        if (trim($texto) === '') {
            return null;
        }
        $lidas = preg_split('/[\s,;]+/u', mb_strtoupper(trim($texto)), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        if ($lidas === [] || \count($lidas) !== \count(array_unique($lidas)) || array_diff($lidas, self::UFS) !== []) {
            throw new CadastroDePatrocinioRecusado(CadastroDePatrocinioRecusado::UFS_INVALIDAS);
        }

        return $lidas;
    }
}
