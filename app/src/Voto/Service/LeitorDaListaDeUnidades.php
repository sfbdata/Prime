<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Shared\Service\DigitoVerificador;
use App\Voto\DTO\LinhaDeUnidade;
use App\Voto\Enum\CenarioDaAssembleia;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;

use function Symfony\Component\String\u;

/**
 * Lê a lista de unidades colada pelo gestor (spec voto-assembleia-condominio, seção 1.4): uma por linha,
 * `unidade; bloco; situação; fração; responsável; e-mail; telefone; ocorrência; CPF` (ponto e vírgula, ou tabulação quando vem colada de uma
 * planilha). Uma primeira linha de cabeçalho (unidade, identificacao...) é pulada.
 *
 * Regras do desenho (importação, N97): linha sem unidade ou com fração menor ou igual a zero é inválida; a mesma
 * unidade no mesmo bloco repetida é duplicada; fração com vírgula ou ponto decimal. Na assembleia por fração ideal
 * a fração é obrigatória. E-mail e CPF, se houver, precisam ser válidos (o e-mail é para onde vai o link). Na IMPORTAÇÃO,
 * CPF ou e-mail inválido não derruba a linha: ela entra com a marca "Corrigir" (o valor inválido fica só na marca, nunca
 * no CPF nem no e-mail da linha). Ao editar uma linha ({@see lerUmaLinha()}) o valor inválido continua recusado.
 */
final class LeitorDaListaDeUnidades
{
    public const LIMITE_DE_LINHAS = 3000;

    /** Tamanho máximo do valor inválido guardado na marca "Corrigir". */
    private const TAMANHO_DA_MARCA = ['cpf' => 30, 'email' => 180];

    // "cpf": modelos antigos da associação abriam a primeira coluna com esse rótulo.
    private const CABECALHOS = ['unidade', 'identificacao', 'identificador', 'numero', 'cpf'];

    /**
     * @return array{validas: list<LinhaDeUnidade>, invalidas: list<array{linha: int, motivo: string}>, duplicadas: list<int>}
     */
    public function ler(string $texto, PesoDoVoto $peso): array
    {
        $linhas = preg_split('/\R/u', $texto) ?: [];
        if (\count($linhas) > self::LIMITE_DE_LINHAS) {
            throw new OperacaoInvalidaNaAssembleiaException(sprintf('Cole no máximo %d linhas por vez.', self::LIMITE_DE_LINHAS));
        }
        $tabela = [];
        foreach ($linhas as $bruta) {
            if ('' === trim($bruta)) {
                $tabela[] = [];
                continue;
            }
            $separador = str_contains($bruta, ';') ? ';' : "\t";
            $tabela[] = array_map(static fn (string $coluna): string => trim($coluna), str_getcsv($bruta, $separador));
        }

        return $this->lerTabela($tabela, $peso);
    }

    /**
     * @param list<list<string>> $linhas
     * @param bool               $pularCabecalho false na tabela da tela (sem cabeçalho): a unidade chamada "Unidade" ou "Número" não é descartada
     */
    public function lerTabela(array $linhas, PesoDoVoto $peso, bool $pularCabecalho = true): array
    {
        if (\count($linhas) > self::LIMITE_DE_LINHAS) {
            throw new OperacaoInvalidaNaAssembleiaException(sprintf('Envie no máximo %d linhas por vez.', self::LIMITE_DE_LINHAS));
        }
        $lidas = ['validas' => [], 'invalidas' => [], 'duplicadas' => []];
        $vistas = [];
        foreach ($linhas as $indice => $colunas) {
            if ([] === array_filter($colunas, static fn (string $coluna): bool => '' !== trim($coluna))) {
                continue;
            }
            if (isset($colunas[0])) {
                $colunas[0] = preg_replace('/^\xEF\xBB\xBF/', '', $colunas[0]) ?? $colunas[0];
            }
            if ([] === $colunas || ($pularCabecalho && 0 === \count($lidas['validas']) + \count($lidas['invalidas']) && self::ehCabecalho($colunas))) {
                continue;
            }
            $colunas = array_map(static fn (string $coluna): string => trim($coluna), array_pad($colunas, 9, ''));
            if ($pularCabecalho && 0 === \count($lidas['validas']) + \count($lidas['invalidas']) && self::pareceCabecalho($colunas)) {
                $lidas['invalidas'][] = ['linha' => $indice + 1, 'motivo' => 'Parece o cabeçalho da planilha.'];

                continue;
            }
            $this->classificar($indice + 1, $colunas, $peso, $lidas, $vistas);
        }
        self::recusarColunasTrocadas($lidas['validas']);

        return $lidas;
    }

    /**
     * Cabeçalho que {@see ehCabecalho()} não reconheceu ("Apartamento;Bloco;;;Nome;E-mail;..."): o e-mail é texto sem "@"
     * nem dígito, ou o CPF é texto sem nenhum dígito. Dado errado de verdade (com "@" ou dígito) continua entrando com a marca.
     *
     * @param list<string> $colunas
     */
    private static function pareceCabecalho(array $colunas): bool
    {
        $email = $colunas[5];
        $cpf = $colunas[8];

        return ('' !== $email && !str_contains($email, '@') && 1 !== preg_match('/\d/', $email))
            || ('' !== $cpf && 1 !== preg_match('/\d/', $cpf));
    }

    /**
     * Coluna trocada na planilha: com 5 ou mais linhas aproveitáveis e mais da metade com a marca "Corrigir", a importação
     * inteira é recusada (nada é gravado). Exatamente a metade passa.
     *
     * @param list<LinhaDeUnidade> $validas
     */
    private static function recusarColunasTrocadas(array $validas): void
    {
        $marcadas = \count(array_filter($validas, static fn (LinhaDeUnidade $l): bool => [] !== $l->corrigir));
        if (\count($validas) >= 5 && $marcadas * 2 > \count($validas)) {
            throw new OperacaoInvalidaNaAssembleiaException('Mais da metade das linhas veio com CPF ou e-mail inválido. Confira a ordem das colunas da planilha e envie de novo.');
        }
    }

    /**
     * Uma linha só (editar a unidade pela tela): sem a heurística de cabeçalho, para a unidade chamada "Unidade" ou
     * "Matrícula" não ser pulada. Mesmas regras da importação.
     *
     * @param list<string> $colunas
     *
     * @throws OperacaoInvalidaNaAssembleiaException com o motivo da recusa
     */
    public function lerUmaLinha(array $colunas, PesoDoVoto $peso): LinhaDeUnidade
    {
        return self::linha(1, array_map(static fn (string $coluna): string => trim($coluna), array_pad($colunas, 9, '')), $peso, false);
    }

    /**
     * @param list<string>                                                                                                  $colunas
     * @param array{validas: list<LinhaDeUnidade>, invalidas: list<array{linha: int, motivo: string}>, duplicadas: list<int>} $lidas
     * @param array<string, true>                                                                                           $vistas
     */
    private function classificar(int $numero, array $colunas, PesoDoVoto $peso, array &$lidas, array &$vistas): void
    {
        try {
            $linha = self::linha($numero, $colunas, $peso, true);
        } catch (OperacaoInvalidaNaAssembleiaException $motivo) {
            $lidas['invalidas'][] = ['linha' => $numero, 'motivo' => $motivo->getMessage()];

            return;
        }
        if (isset($vistas[$linha->chave()])) {
            $lidas['duplicadas'][] = $numero;

            return;
        }
        $vistas[$linha->chave()] = true;
        $lidas['validas'][] = $linha;
    }

    /** @param list<string> $colunas */
    private static function ehCabecalho(array $colunas): bool
    {
        $primeira = u($colunas[0])->ascii()->lower()->toString();
        if (\in_array($primeira, self::CABECALHOS, true)) {
            return true;
        }

        // O modelo de cada cenário abre com o rótulo dele ("Matrícula", "CPF"...): a linha de cabeçalho também é pulada.
        foreach (CenarioDaAssembleia::cases() as $cenario) {
            if (u($cenario->identificacao())->ascii()->lower()->toString() === $primeira) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $colunas */
    private static function linha(int $numero, array $colunas, PesoDoVoto $peso, bool $marcarInvalidos): LinhaDeUnidade
    {
        [$identificacao, $bloco, $situacao, $fracao, $responsavel, $email, $telefone, $ocorrencia, $cpf] = $colunas;
        if ('' === $identificacao) {
            throw new OperacaoInvalidaNaAssembleiaException('Linha sem a unidade.');
        }
        $fracaoLida = self::fracao($fracao, $peso);
        $corrigir = [];
        $cpfLido = self::ouMarca('cpf', $cpf, $marcarInvalidos, $corrigir);
        $emailLido = self::ouMarca('email', $email, $marcarInvalidos, $corrigir);

        return new LinhaDeUnidade(
            linha: $numero,
            identificacao: mb_substr($identificacao, 0, 80),
            bloco: mb_substr($bloco, 0, 40),
            situacao: '' === $situacao ? null : mb_substr($situacao, 0, 40),
            fracao: $fracaoLida,
            responsavel: '' === $responsavel ? null : mb_substr($responsavel, 0, 160),
            email: $emailLido,
            telefone: self::telefone($telefone),
            ocorrencia: '' === $ocorrencia ? null : mb_substr($ocorrencia, 0, 80),
            cpf: $cpfLido,
            corrigir: $corrigir,
        );
    }

    /**
     * O CPF ou o e-mail lido; inválido, na importação, vira null e o valor da planilha vai para a marca ($corrigir); ao
     * editar uma linha, a recusa segue.
     *
     * @param array<string, string> $corrigir
     */
    private static function ouMarca(string $campo, string $valor, bool $marcarInvalidos, array &$corrigir): ?string
    {
        try {
            return 'cpf' === $campo ? self::cpf($valor) : self::email($valor);
        } catch (OperacaoInvalidaNaAssembleiaException $recusa) {
            if (!$marcarInvalidos) {
                throw $recusa;
            }
            $corrigir[$campo] = self::valorDaMarca($valor, $campo);

            return null;
        }
    }

    /** O valor inválido para a marca: sem caracteres de controle e cortado (a tela o escapa ao mostrar). */
    private static function valorDaMarca(string $valor, string $campo): string
    {
        $limpo = trim(preg_replace('/[\p{C}]+/u', ' ', $valor) ?? '');

        $cortado = mb_substr($limpo, 0, self::TAMANHO_DA_MARCA[$campo]);

        // Valor só de caracteres invisíveis: a marca precisa existir mesmo assim, ou a linha entraria sem aviso.
        return '' === $cortado ? '?' : $cortado;
    }

    private static function fracao(string $fracao, PesoDoVoto $peso): ?string
    {
        if ('' === $fracao) {
            if (PesoDoVoto::Fracao === $peso) {
                throw new OperacaoInvalidaNaAssembleiaException('Informe a fração ideal.');
            }

            return null;
        }
        if (1 !== preg_match('/^\d{1,6}([.,]\d{1,6})?$/', $fracao)) {
            throw new OperacaoInvalidaNaAssembleiaException('Fração inválida.');
        }
        $valor = bcadd(str_replace(',', '.', $fracao), '0', 6);
        if (bccomp($valor, '0', 6) <= 0) {
            throw new OperacaoInvalidaNaAssembleiaException('A fração precisa ser maior que zero.');
        }

        return $valor;
    }

    /** Só os dígitos, como o desenho; sem dígito nenhum fica vazio. */
    private static function telefone(string $telefone): ?string
    {
        $digitos = mb_substr(preg_replace('/\D/', '', $telefone) ?? '', 0, 20);

        return '' === $digitos ? null : $digitos;
    }

    /** Com ou sem pontuação; guarda só os dígitos. Vazio fica sem CPF; com dígito verificador errado a linha é inválida. */
    private static function cpf(string $cpf): ?string
    {
        if ('' === $cpf) {
            return null;
        }
        if (!DigitoVerificador::cpfValido($cpf)) {
            throw new OperacaoInvalidaNaAssembleiaException('CPF inválido.');
        }

        return DigitoVerificador::digitos($cpf);
    }

    private static function email(string $email): ?string
    {
        if ('' === $email) {
            return null;
        }
        if (mb_strlen($email) > 180 || false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            throw new OperacaoInvalidaNaAssembleiaException('E-mail inválido.');
        }

        return $email;
    }
}
