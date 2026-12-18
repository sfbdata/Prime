<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\RespostaRapidaDoWhatsapp;
use App\Whatsapp\Repository\RespostaRapidaDoWhatsappRepository;
use Psr\Clock\ClockInterface;

/**
 * As cinco respostas rápidas com que o escritório começa (C22 do desenho, `RAP0`; spec whatsapp-api-oficial-1812, §4.3).
 * Semeadas só quando a configuração do WhatsApp do escritório NASCE ({@see \App\Whatsapp\UseCase\AlterarLiberacaoDoWhatsappUseCase}):
 * se o escritório apagar alguma depois, ela não volta. Os escritórios que já tinham configuração ganharam as cinco pela
 * migration Version20261218130000, com os mesmos textos.
 *
 * Na `/bemvindo`, a razão social fixa do desenho virou a variável `{escritorio}`, trocada pelo nome do escritório quando a
 * resposta é usada.
 */
final readonly class RespostasRapidasPadrao
{
    /** @var list<array{0: string, 1: string, 2: string}> atalho, título e texto, na ordem do desenho */
    public const RESPOSTAS = [
        ['/documentos', 'Solicitação de documentos', 'Para dar andamento, preciso dos seguintes documentos: documento de identidade, comprovante de endereço e o contrato assinado. Pode enviar por aqui mesmo.'],
        ['/recebido', 'Confirmação de recebimento', 'Recebi o material, obrigado. Vou analisar e retorno com o posicionamento.'],
        ['/andamento', 'Atualização processual', 'Passando para atualizar: houve movimentação no processo e estou preparando a manifestação. Assim que protocolar, aviso por aqui.'],
        ['/reuniao', 'Agendamento de reunião', 'Podemos conversar melhor em uma reunião. Tenho disponibilidade nos próximos dias. Qual período fica melhor para você?'],
        ['/bemvindo', 'Boas-vindas', 'Olá! Aqui é do escritório {escritorio}. Recebemos o seu contato e já estamos verificando. Em que posso ajudar?'],
    ];

    public function __construct(
        private RespostaRapidaDoWhatsappRepository $respostas,
        private ClockInterface $relogio,
    ) {
    }

    /** Persiste as cinco para o escritório; quem chama faz o flush, junto com a configuração nova. */
    public function semear(Tenant $tenant): void
    {
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        foreach (self::RESPOSTAS as [$atalho, $titulo, $texto]) {
            $this->respostas->salvar(new RespostaRapidaDoWhatsapp($tenant, $atalho, $titulo, $texto, null, $agora));
        }
    }
}
