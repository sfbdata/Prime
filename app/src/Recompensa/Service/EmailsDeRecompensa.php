<?php

declare(strict_types=1);

namespace App\Recompensa\Service;

use App\Comercial\Envio\CarteiroInterface;
use App\Comercial\Envio\MensagemDeEmail;
use App\Comercial\Envio\TipoDeEnvio;
use App\Recompensa\DTO\LancamentoDoExtratoOutput;
use App\Recompensa\Entity\LancamentoDeRecompensa;
use App\Recompensa\Enum\TipoDeAvisoDeRecompensa;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * Os e-mails que a plataforma manda ao INDICADOR das recompensas (extrato do Master, F7; desenho 05 Perfis 1.2 VS 03.11.26,
 * L432 e L1040-1080): o pagamento, os dois avisos do mês e o extrato. Todos saem pelo {@see CarteiroInterface} do Comercial,
 * ou seja, vão para a fila `comercial` e o worker os manda respeitando a COTA diária e a vazão por minuto
 * ({@see \App\Comercial\Envio\CotaDeEnvio}); nada é enviado dentro da requisição.
 *
 * Pagamento e extrato são `transacional` (é a conta da pessoa). Os dois avisos do mês são da lista `recompensas`: quem se
 * descadastrou dela não recebe (o Carteiro consulta). O assunto é montado aqui, em português (o idioma do destinatário
 * ainda não existe no sistema), como nos outros e-mails da plataforma.
 */
class EmailsDeRecompensa
{
    public const ORIGEM_PAGAMENTO = 'recompensa_pagamento';
    public const ORIGEM_AVISO = 'recompensa_aviso';
    public const ORIGEM_EXTRATO = 'recompensa_extrato';
    public const LISTA_DOS_AVISOS = 'recompensas';

    public function __construct(
        private readonly CarteiroInterface $carteiro,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    /** O pagamento registrado na baixa. Falso se a pessoa não tem e-mail. */
    public function pagamento(LancamentoDeRecompensa $pagamento): bool
    {
        $usuario = $pagamento->getUser();
        $email = trim((string) $usuario?->getEmail());
        if ($usuario === null || $email === '') {
            return false;
        }
        $valor = self::reais($pagamento->getValorCentavos());
        $corpo = $this->twig->render('email/recompensa/pagamento.html.twig', [
            'nome' => self::primeiroNome($usuario->getFullName()),
            'valor' => $valor,
            'forma' => (string) $pagamento->getForma()?->value,
            'link' => $this->enderecoDoContribua(),
        ]);

        return $this->entregar($email, $usuario->getFullName(), 'Pagamento da sua recompensa BlueJus: ' . $valor, $corpo, self::ORIGEM_PAGAMENTO, TipoDeEnvio::Transacional, null);
    }

    /** Um dos avisos do mês. Falso se o e-mail é inválido ou se a pessoa se descadastrou da lista. */
    public function aviso(TipoDeAvisoDeRecompensa $tipo, string $nome, string $email, int $saldoCentavos): bool
    {
        $saldo = self::reais($saldoCentavos);
        $corpo = $this->twig->render('email/recompensa/aviso.html.twig', [
            'tipo' => $tipo->value, 'nome' => self::primeiroNome($nome), 'saldo' => $saldo, 'link' => $this->enderecoDoContribua(),
        ]);
        $assunto = $tipo === TipoDeAvisoDeRecompensa::Aumentou
            ? 'Seu saldo aumentou: ' . $saldo . ' · entre no BlueJus para consultar'
            : 'Que pena: sem indicação este mês · seu saldo é ' . $saldo;

        return $this->entregar($email, $nome, $assunto, $corpo, self::ORIGEM_AVISO, TipoDeEnvio::Lista, self::LISTA_DOS_AVISOS);
    }

    /**
     * O extrato do indicador no corpo do e-mail.
     *
     * @param list<LancamentoDoExtratoOutput> $lancamentos
     */
    public function extrato(string $nome, string $email, int $saldoCentavos, array $lancamentos): bool
    {
        $saldo = self::reais($saldoCentavos);
        $corpo = $this->twig->render('email/recompensa/extrato.html.twig', [
            'nome' => self::primeiroNome($nome), 'saldo' => $saldo, 'link' => $this->enderecoDoContribua(),
            'linhas' => array_map(static fn (LancamentoDoExtratoOutput $l): array => [
                'data' => $l->em->format('d/m/Y'),
                'tipo' => $l->tipo === LancamentoDeRecompensa::TIPO_PAGO ? 'Pagamento' : ($l->valorCentavos < 0 ? 'Estorno' : 'Crédito'),
                'valor' => self::reais($l->valorCentavos),
            ], $lancamentos),
        ]);

        return $this->entregar($email, $nome, 'Seu extrato de recompensas BlueJus · saldo ' . $saldo, $corpo, self::ORIGEM_EXTRATO, TipoDeEnvio::Transacional, null);
    }

    /** @return bool verdadeiro quando o e-mail entrou na fila de envio */
    private function entregar(string $email, string $nome, string $assunto, string $corpo, string $origem, TipoDeEnvio $tipo, ?string $lista): bool
    {
        try {
            $mensagem = new MensagemDeEmail(
                para: $email,
                assunto: $assunto,
                corpoHtml: $corpo,
                tipo: $tipo,
                origem: $origem,
                lista: $lista,
                nome: $nome,
                nomeDoRemetente: 'BlueJus',
                motivoDoEnvio: 'Você recebeu este e-mail porque participa do programa Indique e ganhe do BlueJus.',
            );
        } catch (\InvalidArgumentException) {
            return false;
        }

        return $this->carteiro->enviar($mensagem)->foiEnfileirado();
    }

    private function enderecoDoContribua(): string
    {
        return $this->urls->generate('contribua_index', [], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /** "R$ 1.234,56"; o estorno sai com o sinal na frente ("-R$ 10,00"). */
    public static function reais(int $centavos): string
    {
        return ($centavos < 0 ? '-' : '') . 'R$ ' . number_format(abs($centavos) / 100, 2, ',', '.');
    }

    private static function primeiroNome(?string $nomeCompleto): string
    {
        $partes = preg_split('/\s+/', trim((string) $nomeCompleto)) ?: [];

        return $partes[0];
    }
}
