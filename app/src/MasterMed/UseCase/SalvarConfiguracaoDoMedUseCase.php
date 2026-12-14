<?php

declare(strict_types=1);

namespace App\MasterMed\UseCase;

use App\MasterMed\DTO\ConfiguracaoDoMed;
use App\MasterMed\DTO\SalvarConfiguracaoInput;
use App\MasterMed\Entity\MedConfiguracao;
use App\MasterMed\Enum\ModeloDeFabrica;
use App\MasterMed\Enum\SituacaoDaAgenda;
use App\MasterMed\Exception\ConfiguracaoRecusada;
use App\MasterMed\Repository\MedConfiguracaoRepository;
use App\MasterMed\Service\DominioDosSites;
use App\MasterMed\Service\EnvioDaConfiguracaoAoMed;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

/**
 * O Master salva as Configurações globais do Med (spec master-med 4, regra 8; desenho 21, V.config e L695-703).
 *
 * Quem dispara: o Master do BlueJus ou o Master Med, pelo POST da aba. Objetivo: guardar uma linha nova no histórico
 * (`MedConfiguracao`) com quem e quando salvou. Pré-condições: cada valor está na lista fechada (modelo de fábrica ou
 * neutro; 1, 2 ou 5 GB; 2, 3 ou 5 usuários; agenda fechada ou aberta; as duas travas) e o domínio, se veio, é um nome de
 * domínio válido; domínio vazio mantém o vigente.
 * Fluxos alternativos: valor fora da lista, trava ausente no pedido (nunca lida como desligada) ou domínio inválido é
 * {@see ConfiguracaoRecusada} e nada é gravado; nada mudou em relação à linha vigente não cria linha e devolve falso. Sem
 * linha, salvar o padrão sugerido grava: é o Master confirmando o padrão. Dois salvamentos juntos:
 * o segundo espera a trava e compara com a linha do primeiro.
 * Pós-condições: a linha vigente é a nova; depois do flush, {@see EnvioDaConfiguracaoAoMed} (desligado até o Med aceitar o
 * tipo de ordem) pode pedir a ordem ao Med. O espelho e o indicador de sites NÃO mudam aqui (regra 8: só depois da confirmação).
 * Auditoria: a entidade é Auditável e grava como "Plataforma (sem conta)".
 */
final class SalvarConfiguracaoDoMedUseCase
{
    public const TRAVA = 'master-med-configuracao';
    public const VIDA_DA_TRAVA = 30.0;

    public function __construct(
        private readonly MedConfiguracaoRepository $configuracoes,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
        private readonly EntityManagerInterface $em,
        #[Autowire(service: 'lock.med_ordens.factory')]
        private readonly LockFactory $travas,
        private readonly ClockInterface $relogio,
        private readonly EnvioDaConfiguracaoAoMed $envio,
    ) {
    }

    /** Verdadeiro quando gravou uma linha nova; falso quando nada mudou. */
    public function executar(SalvarConfiguracaoInput $input): bool
    {
        $trava = $this->travas->createLock(self::TRAVA, self::VIDA_DA_TRAVA);
        $trava->acquire(true);
        try {
            $nova = $this->gravar($input);
        } finally {
            $trava->release();
        }
        if ($nova === null) {
            return false;
        }
        $this->envio->enviar(ConfiguracaoDoMed::daEntidade($nova), $input->salvaPor);

        return true;
    }

    private function gravar(SalvarConfiguracaoInput $input): ?MedConfiguracao
    {
        $vigente = $this->configuracoes->vigente();
        $atual = $vigente === null ? ConfiguracaoDoMed::padrao() : ConfiguracaoDoMed::daEntidade($vigente);
        $pedida = $this->conferir($input, $atual);
        if ($vigente !== null && $pedida->igualA($atual)) {
            return null;
        }
        $nome = trim(mb_scrub((string) $input->salvaPor->getFullName(), 'UTF-8'));
        $nova = new MedConfiguracao(
            $pedida->dominio,
            $pedida->modelo,
            $pedida->armazenamentoEmGb * ConfiguracaoDoMed::BYTES_POR_GB,
            $pedida->usuariosPorConta,
            $pedida->agenda,
            $pedida->exigeQuestionario,
            $pedida->exigeConferenciaDeCrm,
            $this->agoraSemFracao(),
            $input->salvaPor,
            mb_substr($nome !== '' ? $nome : 'Master', 0, 120),
        );
        $this->escopoDePlataforma->executar(function () use ($nova): void {
            $this->em->persist($nova);
            $this->em->flush();
        });

        return $nova;
    }

    private function conferir(SalvarConfiguracaoInput $input, ConfiguracaoDoMed $atual): ConfiguracaoDoMed
    {
        $dominio = $atual->dominio;
        if (trim($input->dominio) !== '') {
            $dominio = DominioDosSites::normalizar($input->dominio) ?? throw new ConfiguracaoRecusada(ConfiguracaoRecusada::DOMINIO);
        }

        return new ConfiguracaoDoMed(
            $dominio,
            ModeloDeFabrica::tryFrom($input->modelo) ?? throw new ConfiguracaoRecusada(ConfiguracaoRecusada::MODELO),
            self::daLista($input->armazenamentoEmGb, ConfiguracaoDoMed::ARMAZENAMENTOS_EM_GB, ConfiguracaoRecusada::ARMAZENAMENTO),
            self::daLista($input->usuariosPorConta, ConfiguracaoDoMed::USUARIOS_POR_CONTA, ConfiguracaoRecusada::USUARIOS),
            SituacaoDaAgenda::tryFrom($input->agenda) ?? throw new ConfiguracaoRecusada(ConfiguracaoRecusada::AGENDA),
            $input->exigeQuestionario ?? throw new ConfiguracaoRecusada(ConfiguracaoRecusada::TRAVAS),
            $input->exigeConferenciaDeCrm ?? throw new ConfiguracaoRecusada(ConfiguracaoRecusada::TRAVAS),
        );
    }

    /**
     * @param list<int> $permitidos
     */
    private static function daLista(string $texto, array $permitidos, string $codigo): int
    {
        if (preg_match('/^\d{1,3}$/D', $texto) !== 1 || !\in_array((int) $texto, $permitidos, true)) {
            throw new ConfiguracaoRecusada($codigo);
        }

        return (int) $texto;
    }

    /** Agora no fuso do sistema e sem fração de segundo (a coluna é TIMESTAMP(0)). */
    private function agoraSemFracao(): \DateTimeImmutable
    {
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());

        return $agora->setTime((int) $agora->format('H'), (int) $agora->format('i'), (int) $agora->format('s'));
    }
}
