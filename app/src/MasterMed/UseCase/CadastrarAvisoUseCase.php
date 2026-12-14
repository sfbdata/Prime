<?php

declare(strict_types=1);

namespace App\MasterMed\UseCase;

use App\MasterMed\DTO\CadastroDeAvisoInput;
use App\MasterMed\DTO\PedidoDeOrdemInput;
use App\MasterMed\Entity\MedAviso;
use App\MasterMed\Exception\CadastroDeAvisoRecusado;
use App\MasterMed\Repository\MedAvisoRepository;
use App\MasterMed\Service\ConexaoComOMed;
use App\MasterMed\Service\InstanteDoMed;
use App\MasterMed\Service\LeitorDosDadosDoAviso;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

/**
 * O Master cria um aviso na Central de Notificações (spec master-med 4 regra 13 e 7.3 `aviso.publicar`; desenho 21,
 * `#novoAviso`), e o BlueJus PEDE ao Med que o publique para todas as contas (a ordem não tem conta).
 *
 * Quem dispara: o Master do BlueJus ou o Master Med, pelo POST da janela "Novo aviso". Objetivo: o aviso gravado e a ordem
 * no Med, no MESMO flush ({@see PedirOrdemAoMedUseCase}), sem duplicar.
 * Pré-condições: o Med está conectado; título, texto e "Some em" conferidos pelo {@see LeitorDosDadosDoAviso}; não há
 * aviso com o mesmo título e texto esperando o Med nem criado nos últimos 5 minutos (o recusado pelo Med não conta).
 * Fluxo principal: pega a trava do aviso (pelo conteúdo), confere a repetição já dentro dela e entrega o aviso novo e o
 * pedido ao {@see PedirOrdemAoMedUseCase}, que grava os dois no mesmo flush e tenta mandar na hora.
 * Fluxos alternativos: qualquer pré-condição falsa é {@see CadastroDeAvisoRecusado} e nada é gravado. Duplo clique ou
 * recarregar a página: o segundo não pega a trava (ou a pega depois e vê o aviso igual) e é recusado como `repetido`.
 * Pós-condições: o aviso e uma ordem aberta ligada a ele; `publicadoEm` fica vazio até o Med confirmar
 * ({@see \App\MasterMed\Service\ConfirmadorDaOrdemDoMed}). O texto do aviso nunca vai para log.
 * Auditoria: a entidade é Auditável e grava como "Plataforma (sem conta)".
 */
final class CadastrarAvisoUseCase
{
    public const TRAVA = 'master-med-aviso-';

    /** Folga sobre o envio na hora (teto de 15 s do envio); a trava é solta no fim. */
    public const VIDA_DA_TRAVA = 60.0;

    /** O mesmo título e texto recusados por tanto tempo depois de criados (e enquanto o Med não responder). */
    public const JANELA_DA_REPETICAO = '-5 minutes';

    public function __construct(
        private readonly ConexaoComOMed $conexao,
        private readonly LeitorDosDadosDoAviso $leitor,
        private readonly MedAvisoRepository $avisos,
        private readonly PedirOrdemAoMedUseCase $pedirOrdem,
        #[Autowire(service: 'lock.med_ordens.factory')]
        private readonly LockFactory $travas,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(CadastroDeAvisoInput $input): MedAviso
    {
        if (!$this->conexao->configurada()) {
            throw new CadastroDeAvisoRecusado(CadastroDeAvisoRecusado::MED_NAO_CONECTADO);
        }
        $agora = $this->agoraSemFracao();
        $dados = $this->leitor->ler($input, $agora->setTime(0, 0));
        $trava = $this->travas->createLock(self::TRAVA . substr(hash('sha256', $dados['titulo'] . "\0" . $dados['texto']), 0, 32), self::VIDA_DA_TRAVA);
        if (!$trava->acquire(false)) {
            throw new CadastroDeAvisoRecusado(CadastroDeAvisoRecusado::REPETIDO);
        }
        try {
            if ($this->avisos->existeIgualDesde($dados['titulo'], $dados['texto'], $agora->modify(self::JANELA_DA_REPETICAO))) {
                throw new CadastroDeAvisoRecusado(CadastroDeAvisoRecusado::REPETIDO);
            }
            $aviso = new MedAviso($dados['titulo'], $dados['texto'], $dados['expiraEm'], $agora, $input->cadastradoPor, $this->nomeDe($input));
            $this->pedirOrdem->executar(new PedidoDeOrdemInput('aviso.publicar', null, self::dadosDaOrdem($aviso), $input->cadastradoPor, aviso: $aviso));

            return $aviso;
        } finally {
            $trava->release();
        }
    }

    /**
     * Os `dados` da ordem: título, texto e o fim da vida do aviso em UTC (nulo = sem prazo).
     *
     * @return array<string, mixed>
     */
    private static function dadosDaOrdem(MedAviso $aviso): array
    {
        return [
            'titulo' => $aviso->getTitulo(),
            'texto' => $aviso->getTexto(),
            'expiraEm' => $aviso->getExpiraEm()?->setTimezone(new \DateTimeZone('UTC'))->format(InstanteDoMed::FORMATO_DO_INSTANTE),
        ];
    }

    private function nomeDe(CadastroDeAvisoInput $input): string
    {
        $nome = trim(mb_scrub((string) $input->cadastradoPor->getFullName(), 'UTF-8'));

        return mb_substr($nome !== '' ? $nome : 'Master', 0, 120);
    }

    /** Agora no fuso do sistema e sem fração de segundo (a coluna é TIMESTAMP(0)). */
    private function agoraSemFracao(): \DateTimeImmutable
    {
        $agora = InstanteDoMed::noFusoDoSistema(\DateTimeImmutable::createFromInterface($this->relogio->now()));

        return $agora->setTime((int) $agora->format('H'), (int) $agora->format('i'), (int) $agora->format('s'));
    }
}
