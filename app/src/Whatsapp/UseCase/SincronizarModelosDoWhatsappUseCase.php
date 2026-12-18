<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\CategoriaDoModelo;
use App\Whatsapp\Enum\SituacaoDoModelo;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Meta\ModeloNaMeta;
use App\Whatsapp\Repository\ModeloDoWhatsappRepository;
use App\Whatsapp\Service\ConexaoAtivaDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Traz da Meta os modelos da conta do escritório (spec whatsapp-api-oficial-1812, §4.4, PR 2.5).
 *
 * 1. A lista da Meta é a verdade: cada modelo é achado pelo id da Meta, ou pelo nome e idioma (o criado no BlueJus
 *    cujo id não chegou), e atualizado; o que só existe na Meta entra.
 * 2. O que o BlueJus tem com id da Meta e a Meta não tem mais (excluído no WhatsApp Manager) sai. O modelo sem id da
 *    Meta não é tocado.
 * 3. A trilha registra as contagens, nunca os textos.
 *
 * Qualquer pessoa com o módulo sincroniza: só lê da Meta. Devolve [novos, atualizados, removidos].
 */
final readonly class SincronizarModelosDoWhatsappUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private ModeloDoWhatsappRepository $modelos,
        private ConexaoAtivaDoWhatsapp $conexao,
        private ClienteDaMeta $meta,
        private TrilhaDoWhatsapp $trilha,
        private ClockInterface $relogio,
    ) {
    }

    /** @return array{novos: int, atualizados: int, removidos: int} */
    public function executar(Tenant $tenant, ?User $usuario): array
    {
        $acesso = $this->conexao->acessoDe($tenant);
        try {
            $daMeta = $this->meta->listarModelos($acesso);
        } catch (FalhaNaMeta $e) {
            throw new PedidoRecusadoNoWhatsapp('Não foi possível ler os modelos da Meta agora. Tente de novo em alguns minutos.', 0, $e);
        }

        return $this->em->wrapInTransaction(function () use ($tenant, $usuario, $daMeta): array {
            $contagem = $this->aplicar($tenant, $daMeta, \DateTimeImmutable::createFromInterface($this->relogio->now()));
            $this->em->flush();
            $this->trilha->acrescentar($tenant, CategoriaDaTrilha::Configuracao, 'modelos_sincronizados', $contagem, $usuario);
            $this->em->flush();

            return $contagem;
        });
    }

    /**
     * Casa cada modelo da Meta com o local (pelo id dela, depois por nome e idioma) e apaga o local que a Meta não tem mais.
     *
     * @param list<ModeloNaMeta> $daMeta
     *
     * @return array{novos: int, atualizados: int, removidos: int}
     */
    private function aplicar(Tenant $tenant, array $daMeta, \DateTimeImmutable $agora): array
    {
        $contagem = ['novos' => 0, 'atualizados' => 0, 'removidos' => 0];
        $vistos = [];
        foreach ($daMeta as $remoto) {
            $vistos[$remoto->metaId] = true;
            $local = $this->modelos->porMetaId($tenant, $remoto->metaId)
                ?? $this->modelos->porNomeEIdioma($tenant, $remoto->nome, $remoto->idioma);
            if (null === $local) {
                $this->em->persist(self::novo($tenant, $remoto, $agora));
                ++$contagem['novos'];
                continue;
            }
            self::atualizar($local, $remoto, $agora);
            ++$contagem['atualizados'];
        }
        foreach ($this->modelos->doEscritorio($tenant) as $local) {
            $metaId = $local->getMetaId();
            if (null !== $metaId && !isset($vistos[$metaId])) {
                $this->em->remove($local);
                ++$contagem['removidos'];
            }
        }

        return $contagem;
    }

    private static function atualizar(ModeloDoWhatsapp $local, ModeloNaMeta $remoto, \DateTimeImmutable $agora): void
    {
        if ($local->getMetaId() !== $remoto->metaId) {
            $local->registrarNaMeta($remoto->metaId, SituacaoDoModelo::daMeta($remoto->situacao), $agora);
        }
        $local->sincronizar(
            CategoriaDoModelo::daMeta($remoto->categoria),
            SituacaoDoModelo::daMeta($remoto->situacao),
            $remoto->qualidade,
            $remoto->corpo,
            $remoto->componentes,
            $remoto->motivoDaRejeicao,
            $agora,
        );
    }

    private static function novo(Tenant $tenant, ModeloNaMeta $remoto, \DateTimeImmutable $agora): ModeloDoWhatsapp
    {
        $modelo = ModeloDoWhatsapp::daMeta(
            $tenant,
            $remoto->metaId,
            $remoto->nome,
            $remoto->idioma,
            CategoriaDoModelo::daMeta($remoto->categoria),
            SituacaoDoModelo::daMeta($remoto->situacao),
            $remoto->corpo,
            $remoto->componentes,
            $agora,
        );
        $modelo->sincronizar(
            CategoriaDoModelo::daMeta($remoto->categoria),
            SituacaoDoModelo::daMeta($remoto->situacao),
            $remoto->qualidade,
            $remoto->corpo,
            $remoto->componentes,
            $remoto->motivoDaRejeicao,
            $agora,
        );

        return $modelo;
    }
}
