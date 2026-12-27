<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Telefone\TelefoneE164;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EtiquetaDoWhatsapp;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Service\BuscaDaCentral;
use App\Whatsapp\Service\FiltrosDaCentral;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use App\Whatsapp\UseCase\ListarConversasDaCentralUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * A consulta da central junta as etiquetas (PR 2.3), e a conversa com duas etiquetas vem em duas linhas. Cada conversa
 * conta uma vez só: nos ids visíveis (a base da lista de 300 e dos KPIs), na busca (o total e as primeiras) e nos
 * contadores.
 */
#[CoversClass(VisibilidadeDasConversas::class)]
#[CoversClass(ConversaDoWhatsappRepository::class)]
final class EtiquetasNaoDuplicamNaCentralTest extends KernelTestCase
{
    use CenarioDoWhatsapp;
    use Factories;

    /** Uma a mais que o grupo da busca: o corte por linha devolveria a metade. */
    private const CONVERSAS = BuscaDaCentral::POR_GRUPO + 1;

    private EntityManagerInterface $em;
    private Tenant $tenant;
    private User $eu;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        [$this->tenant] = $this->escritorioConectado('PN-ETQ-' . uniqid(), 'WABA-ETQ-' . uniqid());
        $this->eu = UserFactory::createOne(['roles' => ['ROLE_USER']])->_real();
        $urgente = new EtiquetaDoWhatsapp($this->tenant, 'Urgente', null, new \DateTimeImmutable());
        $retorno = new EtiquetaDoWhatsapp($this->tenant, 'Retorno', null, new \DateTimeImmutable());
        $this->em->persist($urgente);
        $this->em->persist($retorno);
        for ($i = 1; $i <= self::CONVERSAS; ++$i) {
            $conversa = $this->conversa(sprintf('55619200%05d', $i));
            $conversa->aplicarEtiqueta($urgente);
            $conversa->aplicarEtiqueta($retorno);
        }
        $this->em->flush();
        $this->em->clear();
    }

    #[TestDox('Conversa com duas etiquetas sai uma vez só nos ids visíveis da central')]
    public function testIdsVisiveisSemRepeticao(): void
    {
        $tenant = $this->escritorio();
        $repositorio = static::getContainer()->get(ConversaDoWhatsappRepository::class);

        $ids = static::getContainer()->get(VisibilidadeDasConversas::class)
            ->idsVisiveis($repositorio->consultaDaCentral($tenant), 'c', $this->usuario(), $tenant);

        self::assertCount(self::CONVERSAS, $ids);
        self::assertSame($ids, array_values(array_unique($ids)));
    }

    #[TestDox('Na lista, na busca e na contagem, cada conversa com duas etiquetas conta uma vez')]
    public function testListaBuscaEContagem(): void
    {
        $tenant = $this->escritorio();

        $central = static::getContainer()->get(ListarConversasDaCentralUseCase::class)->executar($this->usuario(), $tenant, 'Cliente');

        $idsDaLista = array_map(static fn (array $c): int => (int) $c['id'], $central['conversas']);
        self::assertCount(self::CONVERSAS, $idsDaLista, 'a lista');
        self::assertSame($idsDaLista, array_values(array_unique($idsDaLista)));
        self::assertSame(self::CONVERSAS, $central['contadores']['todas'], 'a contagem');
        self::assertSame(self::CONVERSAS, $central['kpis']['abertas'], 'o KPI');
        $porEtiqueta = array_filter($central['contadores'], static fn (string $chave): bool => str_starts_with($chave, FiltrosDaCentral::PREFIXO_ETIQUETA), \ARRAY_FILTER_USE_KEY);
        self::assertSame([self::CONVERSAS, self::CONVERSAS], array_values($porEtiqueta), 'os chips das etiquetas');
        self::assertSame(self::CONVERSAS, $central['busca']['conversas']['total'], 'o total da busca');
        $daBusca = array_map(static fn (array $c): int => (int) $c['conversaId'], $central['busca']['conversas']['itens']);
        self::assertCount(BuscaDaCentral::POR_GRUPO, $daBusca, 'as primeiras da busca: o grupo cheio');
        self::assertSame($daBusca, array_values(array_unique($daBusca)));
    }

    private function escritorio(): Tenant
    {
        return $this->em->getReference(Tenant::class, $this->tenant->getId());
    }

    private function usuario(): User
    {
        $usuario = $this->em->find(User::class, $this->eu->getId());
        \assert($usuario instanceof User);

        return $usuario;
    }

    /** Aberta e sem responsável: qualquer pessoa do escritório a vê. */
    private function conversa(string $telefone): ConversaDoWhatsapp
    {
        $momento = new \DateTimeImmutable('-10 minutes');
        $contato = new ContatoDoWhatsapp($this->tenant, TelefoneE164::deDigitos($telefone), null, $momento);
        $contato->atualizarDoWhatsapp('Cliente ' . $telefone, null, null);
        $conversa = new ConversaDoWhatsapp($this->tenant, $contato);
        $atendimento = new AtendimentoDoWhatsapp($this->tenant, $conversa, (int) $momento->format('Y'), random_int(1, 999999), $momento);
        $conversa->comecarAtendimento($atendimento);
        $conversa->receberDoCliente($momento, 'Bom dia');
        foreach ([$contato, $conversa, $atendimento] as $entidade) {
            $this->em->persist($entidade);
        }

        return $conversa;
    }
}
