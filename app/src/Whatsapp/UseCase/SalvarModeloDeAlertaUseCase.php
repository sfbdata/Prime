<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\DTO\ModeloDeAlertaOutput;
use App\Whatsapp\DTO\ModeloDeAlertaSalvoOutput;
use App\Whatsapp\Entity\ModeloDeAlerta;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\AlertaRecusado;
use App\Whatsapp\Repository\ModeloDeAlertaRepository;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * "Salvar este texto como modelo" (menu Modelos da aba Alerta, C28), só do primário (§5).
 *
 * 1. Nome de 1 a 80 caracteres e texto de 1 a 1.024 (o corpo de um modelo na Meta), sem espaço nas pontas.
 * 2. Com o mesmo nome de um modelo do escritório, troca o texto no lugar (como o desenho). Senão, cria; se o escritório
 *    já tem 30, o mais antigo sai para dar lugar ao novo (o `slice(0, 30)` do desenho) e a resposta diz qual saiu.
 * 3. Tudo numa transação travada por escritório (dois cliques não passam do teto) e com o registro na trilha (nome,
 *    nunca o texto), inclusive do modelo que saiu.
 */
final readonly class SalvarModeloDeAlertaUseCase
{
    public function __construct(
        private PrimarioDoWhatsapp $primario,
        private ModeloDeAlertaRepository $modelos,
        private TrilhaDoWhatsapp $trilha,
        private EntityManagerInterface $em,
        private ClockInterface $relogio,
    ) {
    }

    public function executar(User $usuario, Tenant $tenant, string $nome, string $texto): ModeloDeAlertaSalvoOutput
    {
        if (!$this->primario->ehPrimario($usuario, $tenant)) {
            throw AlertaRecusado::soPrimario();
        }
        $nome = trim((string) preg_replace('/\s+/u', ' ', $nome));
        $texto = trim($texto);
        self::validar($nome, $texto);

        return $this->em->wrapInTransaction(function () use ($usuario, $tenant, $nome, $texto): ModeloDeAlertaSalvoOutput {
            $this->modelos->travarDoEscritorio($tenant);
            $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());

            $modelo = $this->modelos->doEscritorioPorNome($tenant, $nome);
            $substituido = null !== $modelo;
            $saiu = null;
            if (null !== $modelo) {
                $modelo->substituirTexto($texto, $usuario, $agora);
            } else {
                if ($this->modelos->contar($tenant) >= ModeloDeAlerta::MAXIMO_POR_ESCRITORIO) {
                    $saiu = $this->tirarOMaisAntigo($usuario, $tenant);
                }
                $modelo = new ModeloDeAlerta($tenant, $nome, $texto, $usuario, $agora);
            }
            $this->modelos->salvar($modelo);
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Configuracao, 'modelo_de_alerta_salvo', [
                'modelo_id' => $modelo->getId(),
                'nome' => $nome,
                'substituido' => $substituido,
            ], $usuario);

            return new ModeloDeAlertaSalvoOutput(ModeloDeAlertaOutput::de($modelo), $saiu);
        });
    }

    /** Apaga o primeiro modelo criado do escritório e registra na trilha. Devolve o nome dele. */
    private function tirarOMaisAntigo(User $usuario, Tenant $tenant): ?string
    {
        $maisAntigo = $this->modelos->maisAntigo($tenant);
        if (null === $maisAntigo) {
            return null;
        }
        $id = $maisAntigo->getId();
        $nome = $maisAntigo->getNome();
        $this->modelos->remover($maisAntigo);
        $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Configuracao, 'modelo_de_alerta_removido', [
            'modelo_id' => $id,
            'nome' => $nome,
            'motivo' => 'limite',
        ], $usuario);

        return $nome;
    }

    private static function validar(string $nome, string $texto): void
    {
        if ('' === $nome) {
            throw AlertaRecusado::nomeVazio();
        }
        if (mb_strlen($nome) > ModeloDeAlerta::NOME_MAXIMO) {
            throw AlertaRecusado::nomeLongo();
        }
        if ('' === $texto) {
            throw AlertaRecusado::textoVazio();
        }
        if (mb_strlen($texto) > ModeloDeAlerta::TEXTO_MAXIMO) {
            throw AlertaRecusado::textoLongo();
        }
    }
}
