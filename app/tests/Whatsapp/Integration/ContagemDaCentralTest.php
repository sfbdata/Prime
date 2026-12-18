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
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\ApresentacaoDaCentral;
use App\Whatsapp\Service\FiltrosDaCentral;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Os KPIs e os contadores da central são contados no banco (`ConversaDoWhatsappRepository::contagemDaCentral`), sem
 * teto; a lista da tela e o `central.js` usam a regra de {@see FiltrosDaCentral::passa()}. Os dois lados têm de bater
 * em toda chave, em cada situação que muda a contagem: aberta ou finalizada, com ou sem responsável, a última mensagem
 * do cliente, nossa, nota ou reação, lida ou não.
 */
#[CoversClass(ConversaDoWhatsappRepository::class)]
#[CoversClass(FiltrosDaCentral::class)]
final class ContagemDaCentralTest extends KernelTestCase
{
    use CenarioDoWhatsapp;
    use Factories;

    private EntityManagerInterface $em;
    private Tenant $tenant;
    private User $eu;
    private User $outro;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        [$this->tenant] = $this->escritorioConectado('PN-CONTA-' . uniqid(), 'WABA-CONTA-' . uniqid());
        $this->eu = UserFactory::createOne(['roles' => ['ROLE_USER']])->_real();
        $this->outro = UserFactory::createOne(['roles' => ['ROLE_USER']])->_real();
    }

    #[TestDox('A contagem no banco bate com a regra dos filtros em todas as chaves dos KPIs e dos chips')]
    public function testContagemDoBancoBateComAsRegrasDosFiltros(): void
    {
        $this->conversa('5561910000001');                                   // aberta, sem responsável, cliente por último, não lida
        $minha = $this->conversa('5561910000002', responsavel: $this->eu);  // minha, respondida por nós
        $this->responder($minha);
        $this->conversa('5561910000003', responsavel: $this->outro);       // de outro, cliente por último
        $comNota = $this->conversa('5561910000004', responsavel: $this->outro);
        $this->responder($comNota);
        $this->anotar($comNota);                                            // nota por último: não é "do cliente"
        $comReacao = $this->conversa('5561910000005', responsavel: $this->eu);
        $this->responder($comReacao);
        $this->reagir($comReacao);                                          // a reação não conta como última mensagem
        $finalizada = $this->conversa('5561910000006', responsavel: $this->outro);
        $lida = $this->conversa('5561910000007');
        $lida->marcarLida();
        $this->em->flush();
        $this->em->getConnection()->executeStatement("UPDATE whatsapp_conversa SET situacao = 'finalizada' WHERE id = ?", [$finalizada->getId()]);
        $this->em->clear();

        $repositorio = static::getContainer()->get(ConversaDoWhatsappRepository::class);
        /** @var list<ConversaDoWhatsapp> $conversas */
        $conversas = $repositorio->consultaDaCentral($this->em->getReference(Tenant::class, $this->tenant->getId()))->getQuery()->getResult();
        $ids = array_map(static fn (ConversaDoWhatsapp $c): int => (int) $c->getId(), $conversas);
        self::assertCount(7, $ids);
        $tenant = $this->em->getReference(Tenant::class, $this->tenant->getId());
        $eu = $this->em->getReference(User::class, $this->eu->getId());
        $mensagens = static::getContainer()->get(MensagemDoWhatsappRepository::class);
        $direcoes = $mensagens->direcaoDaUltima($tenant, $ids);
        $naoLidas = $mensagens->naoLidasPorConversa($tenant, $ids);
        $apresentacao = static::getContainer()->get(ApresentacaoDaCentral::class);
        $itens = array_map(static fn (ConversaDoWhatsapp $c): array => $apresentacao->item($c, $eu, $direcoes[(int) $c->getId()] ?? null, $naoLidas[(int) $c->getId()] ?? 0), $conversas);

        $chaves = array_values(array_unique([...FiltrosDaCentral::KPIS, ...FiltrosDaCentral::CHIPS]));
        $doBanco = $repositorio->contagemDaCentral($tenant, $ids, $eu);
        $dosFiltros = FiltrosDaCentral::contar($itens, $chaves);
        foreach ($chaves as $chave) {
            self::assertSame($dosFiltros[$chave], $doBanco[$chave], $chave);
        }
        self::assertSame(['todas' => 7, 'abertas' => 6, 'fim' => 1, 'sem' => 2, 'minhas' => 2, 'atend' => 4, 'aguard' => 3, 'naoresp' => 3, 'nlidas' => 3], $doBanco);
    }

    #[TestDox('Sem conversa visível, tudo zero, sem consulta')]
    public function testSemConversas(): void
    {
        $contagem = static::getContainer()->get(ConversaDoWhatsappRepository::class)->contagemDaCentral($this->tenant, [], $this->eu);

        self::assertSame(0, array_sum($contagem));
    }

    private function conversa(string $telefone, ?User $responsavel = null): ConversaDoWhatsapp
    {
        $momento = new \DateTimeImmutable('-10 minutes');
        $contato = new ContatoDoWhatsapp($this->tenant, TelefoneE164::deDigitos($telefone), null, $momento);
        $contato->atualizarDoWhatsapp('Cliente ' . $telefone, null, null);
        $conversa = new ConversaDoWhatsapp($this->tenant, $contato);
        $atendimento = new AtendimentoDoWhatsapp($this->tenant, $conversa, (int) $momento->format('Y'), random_int(1, 999999), $momento);
        $conversa->comecarAtendimento($atendimento);
        $conversa->receberDoCliente($momento, 'Bom dia');
        $mensagem = MensagemDoWhatsapp::recebida($conversa, $atendimento, 'wamid.' . uniqid(), TipoDeMensagem::Texto, 'Bom dia', $momento, $momento);
        foreach ([$contato, $conversa, $atendimento, $mensagem] as $entidade) {
            $this->em->persist($entidade);
        }
        if (null !== $responsavel) {
            $conversa->assumirSeLivre($responsavel, $momento);
        }
        $this->em->flush();

        return $conversa;
    }

    private function responder(ConversaDoWhatsapp $conversa): void
    {
        $agora = new \DateTimeImmutable('-5 minutes');
        $this->em->persist(MensagemDoWhatsapp::enviada($conversa, $conversa->getAtendimentoAtual(), 'Olá', $this->eu, $agora));
        $conversa->responder($agora, 'Olá');
        $this->em->flush();
    }

    private function anotar(ConversaDoWhatsapp $conversa): void
    {
        $this->em->persist(MensagemDoWhatsapp::nota($conversa, $conversa->getAtendimentoAtual(), 'Ligar amanhã', $this->eu, new \DateTimeImmutable('-2 minutes')));
        $this->em->flush();
    }

    private function reagir(ConversaDoWhatsapp $conversa): void
    {
        $agora = new \DateTimeImmutable('-1 minute');
        $this->em->persist(MensagemDoWhatsapp::recebida($conversa, $conversa->getAtendimentoAtual(), 'wamid.' . uniqid(), TipoDeMensagem::Reacao, '👍', $agora, $agora, null, null, null, 'wamid.qualquer'));
        $this->em->flush();
    }
}
