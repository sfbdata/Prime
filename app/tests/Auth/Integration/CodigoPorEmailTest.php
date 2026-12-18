<?php

declare(strict_types=1);

namespace App\Tests\Auth\Integration;

use App\Auth\DoisFatores\CodigoPorEmail;
use App\Auth\DoisFatores\EnvioDoCodigoRecusado;
use App\Entity\Auth\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Mailer\Event\MessageEvents;
use Symfony\Component\Mailer\EventListener\MessageLoggerListener;
use Symfony\Component\Mime\Email;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * O código por e-mail com o container de verdade (spec entrada-google-apple-codigo-por-email, "Regras do código"):
 * vale uma vez, só para o usuário e a finalidade de quem pediu, e a sessão guarda só o resumo.
 */
#[CoversClass(CodigoPorEmail::class)]
#[CoversClass(EnvioDoCodigoRecusado::class)]
final class CodigoPorEmailTest extends KernelTestCase
{
    private Session $sessao;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $container->set('limiter.storage.dois_fatores_envio_por_hora', new InMemoryStorage());
        $container->set('limiter.storage.dois_fatores_envio_por_dia', new InMemoryStorage());
        $this->sessao = new Session(new MockArraySessionStorage());
        $pedido = new Request();
        $pedido->setSession($this->sessao);
        $container->get(RequestStack::class)->push($pedido);
    }

    #[TestDox('Certo vale uma vez; outro usuário, outra finalidade e formato errado não valem')]
    public function testValeUmaVezParaQuemPediu(): void
    {
        $servico = static::getContainer()->get(CodigoPorEmail::class);
        $ana = self::usuario(10, 'ana@adv.com');

        $servico->enviar($ana, CodigoPorEmail::CONFIRMACAO);
        $codigo = $this->ultimoCodigo();
        self::assertStringNotContainsString($codigo, (string) json_encode($this->sessao->all()), 'só o resumo fica na sessão');

        self::assertFalse($servico->conferir(self::usuario(11, 'bia@adv.com'), $codigo, CodigoPorEmail::CONFIRMACAO), 'outro usuário');
        self::assertFalse($servico->conferir($ana, $codigo, CodigoPorEmail::ATIVACAO), 'outra finalidade');
        self::assertFalse($servico->conferir($ana, substr($codigo, 0, 5), CodigoPorEmail::CONFIRMACAO), 'formato errado');
        self::assertTrue($servico->conferir($ana, ' ' . substr($codigo, 0, 3) . ' ' . substr($codigo, 3), CodigoPorEmail::CONFIRMACAO), 'espaços não atrapalham');
        self::assertFalse($servico->conferir($ana, $codigo, CodigoPorEmail::CONFIRMACAO), 'reusado');
    }

    #[TestDox('Na entrada, o código vale até o fim da pendência, e o quarto envio é recusado')]
    public function testEntradaLimitadaPelaPendencia(): void
    {
        $servico = static::getContainer()->get(CodigoPorEmail::class);
        $ana = self::usuario(12, 'ana@adv.com');
        $fim = time() + 300;

        for ($i = 0; $i < CodigoPorEmail::ENVIOS_POR_ENTRADA; ++$i) {
            $servico->enviar($ana, CodigoPorEmail::ENTRADA, $fim);
            $guardado = $this->sessao->get(CodigoPorEmail::SESSAO);
            self::assertSame($fim, $guardado['validoAte'], 'o reenvio não renova o prazo');
            $guardado['enviadoEm'] -= 61;
            $this->sessao->set(CodigoPorEmail::SESSAO, $guardado);
        }

        try {
            $servico->enviar($ana, CodigoPorEmail::ENTRADA, $fim);
            self::fail('o quarto envio da mesma entrada é recusado');
        } catch (EnvioDoCodigoRecusado $e) {
            self::assertSame(EnvioDoCodigoRecusado::LIMITE, $e->motivo);
        }
        self::assertFalse(CodigoPorEmail::situacao($this->sessao, 12, CodigoPorEmail::ENTRADA)['podeReenviar']);

        $servico->enviar($ana, CodigoPorEmail::ENTRADA, $fim + 1);
        self::assertTrue(CodigoPorEmail::situacao($this->sessao, 12, CodigoPorEmail::ENTRADA)['podeReenviar'], 'outra entrada recomeça a contagem');
    }

    #[TestDox('O endereço mascarado mostra a primeira letra e o domínio')]
    public function testMascarar(): void
    {
        self::assertSame('f•••@gmail.com', CodigoPorEmail::mascarar('farlei.rocha@gmail.com'));
        self::assertSame('•••', CodigoPorEmail::mascarar('sem-arroba'));
    }

    private function ultimoCodigo(): string
    {
        $logger = static::getContainer()->get('mailer.message_logger_listener');
        \assert($logger instanceof MessageLoggerListener);
        $eventos = $logger->getEvents();
        \assert($eventos instanceof MessageEvents);
        $mensagens = $eventos->getMessages();
        $ultima = end($mensagens);
        \assert($ultima instanceof Email);
        preg_match('/^(\d{6})$/m', (string) $ultima->getTextBody(), $achado);

        return $achado[1] ?? '';
    }

    private static function usuario(int $id, string $email): User
    {
        $user = (new User())->setEmail($email)->setFullName('Ana Souza');
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }
}
