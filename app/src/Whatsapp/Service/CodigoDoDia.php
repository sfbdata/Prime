<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Enum\ResultadoDoCodigo;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * O código do dia do escritório (F09, C27): duas letras sem I e O e três números, como "KP 482".
 *
 * Sai de um HMAC-SHA256 com o segredo do servidor (`kernel.secret`) sobre `escritorio|data`, com a data no fuso do
 * escritório: troca à meia-noite de lá, e cada escritório tem o seu. Não fica no banco nem no navegador: é refeito a
 * cada pedido. Trocar o `kernel.secret` troca o código do dia de todos os escritórios na hora.
 *
 * A conferência (F120, F64) aceita o código com espaço, hífen ou minúsculas, e compara com o de hoje e o de ontem do
 * dia em que o código foi informado.
 */
final readonly class CodigoDoDia
{
    /** As 24 letras do código: sem I e O, que se confundem com 1 e 0. */
    private const LETRAS = 'ABCDEFGHJKLMNPQRSTUVWXYZ';

    /** O código já normalizado: duas letras e três números (validarCod do desenho). */
    private const FORMATO = '/^[A-Z]{2}[0-9]{3}$/';

    /** Um código no meio de um texto, com espaço ou hífen no meio (achaCod do desenho). */
    private const NO_TEXTO = '/\b([A-Z]{2})[\s\-]?([0-9]{3})\b/u';

    /** O fuso de quem ainda não tem configuração do WhatsApp (o mesmo padrão da configuração). */
    private const FUSO_PADRAO = 'America/Sao_Paulo';

    /** O formato exato do código gerado no meio de um texto: maiúsculas coladas nos números, como "KP482". */
    private const EXATO_NO_TEXTO = '/\b[A-Z]{2}[0-9]{3}\b/u';

    /** Separa este uso do segredo dos outros HMAC do sistema. */
    private const FINALIDADE = 'whatsapp-codigo-do-dia';

    public function __construct(
        #[Autowire('%kernel.secret%')]
        private string $segredo,
        private ConfiguracaoDoWhatsappRepository $configuracoes,
        private ClockInterface $relogio,
    ) {
    }

    /** O código de hoje para mostrar, com o espaço do desenho: "KP 482". */
    public function deHoje(Tenant $tenant): string
    {
        return self::paraMostrar($this->doDia($tenant, $this->hoje($tenant)));
    }

    /** O código de um dia (só a data conta), sem espaço: "KP482". */
    public function doDia(Tenant $tenant, \DateTimeImmutable $dia): string
    {
        $chave = hash_hmac('sha256', self::FINALIDADE, $this->segredo, true);
        $hash = hash_hmac('sha256', $tenant->getId() . '|' . $dia->format('Y-m-d'), $chave, true);
        $n = array_values((array) unpack('n2letras/Nnumero', $hash));

        return self::LETRAS[$n[0] % 24] . self::LETRAS[$n[1] % 24] . (100 + $n[2] % 900);
    }

    /**
     * Confere um código informado. `$em` é o momento em que ele foi informado (a hora da mensagem, no F64); sem ele,
     * agora. O "ontem" é o dia anterior a esse, no fuso do escritório.
     */
    public function conferir(Tenant $tenant, string $informado, ?\DateTimeImmutable $em = null): ResultadoDoCodigo
    {
        $codigo = self::normalizar($informado);
        if (1 !== preg_match(self::FORMATO, $codigo)) {
            return ResultadoDoCodigo::FormatoInvalido;
        }

        $dia = $this->hoje($tenant, $em);
        if (hash_equals($this->doDia($tenant, $dia), $codigo)) {
            return ResultadoDoCodigo::Confere;
        }
        if (hash_equals($this->doDia($tenant, $dia->modify('-1 day')), $codigo)) {
            return ResultadoDoCodigo::Vencido;
        }

        return ResultadoDoCodigo::NaoConfere;
    }

    /**
     * A mensagem traz um código do dia (F64)? Sim em dois casos:
     * - um trecho com cara de código, mesmo em minúsculas ou com espaço ou hífen ("kp-482"), confere ou venceu no dia
     *   da mensagem;
     * - um trecho tem o formato exato do código gerado, letras maiúsculas coladas nos números ("XY123"), mesmo que não
     *   confira: é o código falso que o golpista passou.
     * O achaCod do desenho marcava qualquer "duas letras e três números", e "valor de 500" virava o código "DE 500".
     * Correção de defeito do desenho, aprovada no PR 5.1. Código falso escrito de outro jeito continua sendo pego na
     * conferência do F120.
     */
    public function estaNoTexto(Tenant $tenant, string $texto, \DateTimeImmutable $momento): bool
    {
        if (1 === preg_match(self::EXATO_NO_TEXTO, $texto)) {
            return true;
        }
        foreach (self::trechosNoTexto($texto) as $codigo) {
            if (ResultadoDoCodigo::NaoConfere !== $this->conferir($tenant, $codigo, $momento)) {
                return true;
            }
        }

        return false;
    }

    /**
     * O selo do balão do cliente (F64, `CODR` do desenho): o resultado do código que a mensagem traz, conferido no dia
     * da mensagem, ou nulo quando ela não traz código pelo critério de {@see self::estaNoTexto()}. Com mais de um
     * trecho, vale o que confere; depois, o vencido; sobrando só o formato exato, é o código falso.
     */
    public function resultadoNoTexto(Tenant $tenant, string $texto, \DateTimeImmutable $momento): ?ResultadoDoCodigo
    {
        $vencido = false;
        foreach (self::trechosNoTexto($texto) as $codigo) {
            $resultado = $this->conferir($tenant, $codigo, $momento);
            if (ResultadoDoCodigo::Confere === $resultado) {
                return $resultado;
            }
            $vencido = $vencido || ResultadoDoCodigo::Vencido === $resultado;
        }
        if ($vencido) {
            return ResultadoDoCodigo::Vencido;
        }

        return 1 === preg_match(self::EXATO_NO_TEXTO, $texto) ? ResultadoDoCodigo::NaoConfere : null;
    }

    /**
     * Os trechos com cara de código num texto (achaCod do desenho), já sem espaço: "kp-482" vira "KP482".
     *
     * @return list<string>
     */
    public static function trechosNoTexto(string $texto): array
    {
        preg_match_all(self::NO_TEXTO, mb_strtoupper($texto), $achados, \PREG_SET_ORDER);

        return array_map(static fn (array $a): string => $a[1] . $a[2], $achados);
    }

    /** Maiúsculas e só letras e números: "kp-482" vira "KP482". */
    public static function normalizar(string $informado): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($informado));
    }

    public static function paraMostrar(string $codigo): string
    {
        return substr($codigo, 0, 2) . ' ' . substr($codigo, 2);
    }

    /** A data de hoje (ou do momento dado) no fuso do escritório, à meia-noite. */
    private function hoje(Tenant $tenant, ?\DateTimeImmutable $em = null): \DateTimeImmutable
    {
        $fuso = new \DateTimeZone($this->configuracoes->doEscritorio($tenant)?->getFuso() ?? self::FUSO_PADRAO);
        $momento = $em ?? \DateTimeImmutable::createFromInterface($this->relogio->now());

        return $momento->setTimezone($fuso)->setTime(0, 0);
    }
}
