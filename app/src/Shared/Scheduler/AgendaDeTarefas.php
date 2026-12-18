<?php

declare(strict_types=1);

namespace App\Shared\Scheduler;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * As tarefas agendadas de produção, que antes moravam no crontab do host da VPS
 * (spec `docs/specs/scheduler-tarefas-agendadas.md`). Quem as executa é o contêiner `scheduler`
 * (`messenger:consume scheduler_default`): cada tarefa vira um {@see RunCommandMessage}, que roda o
 * comando no próprio processo do consumidor.
 *
 * Os horários estão no fuso de Brasília ({@see self::FUSO}), não em UTC como no crontab antigo: o
 * gatilho cron recebe o fuso, então "9h" é 9h de Brasília qualquer que seja o relógio da máquina.
 *
 * - `stateful`: a última execução de cada tarefa fica no banco (pool `cache.agendador`). Depois de
 *   uma parada (o deploy recria o contêiner), a execução que passou da hora roda ao voltar, só a
 *   última de cada tarefa (`processOnlyLastMissedRun`), em vez de se perder.
 * - `lock`: a trava (tabela `lock_keys`) garante que dois consumidores nunca gerem a mesma tarefa.
 *
 * Falha (código de saída diferente de 0 ou exceção): {@see AvisoDeFalhaDoAgendador}.
 *
 * A lista é um contrato: `AgendaDeTarefasTest` confere comando, expressão e fuso de cada tarefa.
 */
#[AsSchedule]
final class AgendaDeTarefas implements ScheduleProviderInterface
{
    public const FUSO = 'America/Sao_Paulo';

    /** Nome da trava na tabela lock_keys (um por schedule). */
    public const TRAVA = 'agendador-de-tarefas-default';

    /**
     * As tarefas, na ordem em que rodam quando duas caem no mesmo minuto (o consumidor é um só e
     * as executa em sequência). A sincronização com o Drive, de hora em hora, vai por último: é a
     * mais demorada e não pode atrasar as diárias. Chave = nome do comando.
     *
     * O que já rodava no crontab real da VPS (conferido em 23/10/2026), mais a foto do Dashboard e os
     * índices monetários (ligados por decisão do dono). Resumo diário e cobrança do checklist nunca
     * rodaram em produção: ficam desligados até o dono decidir (spec, "Desligadas, aguardando o dono").
     */
    private const TAREFAS = [
        // 0h: purga de cadastros expirados e de escritórios em quarentena vencida. Depois do
        // backup das 23h e do backup do banco das 23h30 (os dois seguem no crontab do host).
        'app:purgar-dados-expirados' => [
            'comando' => 'app:purgar-dados-expirados --force --no-interaction',
            'cron'    => '0 0 * * *',
        ],
        // 0h20: retenção da BlueJus IA. O conteúdo das análises com mais de 12 meses é apagado (decisão de
        // 24/10/2026, docs/specs/ia-anthropic-ligar.md §10, Q5); ficam modelo, tokens e datas.
        'app:inteligencia:expirar-conteudo' => [
            'comando' => 'app:inteligencia:expirar-conteudo --force --no-interaction',
            'cron'    => '20 0 * * *',
        ],
        // 0h40: purga dos eventos de desempenho com mais de 90 dias (LGPD, docs/specs/master-desempenho.md §2.1).
        'app:desempenho:purgar' => [
            'comando' => 'app:desempenho:purgar --no-interaction',
            'cron'    => '40 0 * * *',
        ],
        // 0h50: lixeira da aba Documentos. Apaga de verdade (linha e arquivo) o que está na lixeira há
        // mais de 30 dias (decisão do dono de 23/10/2026, S-10). Com o espelho ligado, a exclusão também
        // sai do R2 pela outbox (frente D6). Depois da purga de cadastros, antes dos índices.
        'app:documentos:purgar-lixeira' => [
            'comando' => 'app:documentos:purgar-lixeira --no-interaction',
            'cron'    => '50 0 * * *',
        ],
        // 1h10: faxina do conector de I.A. (docs/specs/mcp-remoto-oauth.md, 13.2). Apaga código e token vencidos há
        // mais de 1 dia, concessão vencida ou revogada há mais de 30 dias (a cascata leva o resto) e proposta decidida ou
        // vencida. Nada em uso sai. Depois das purgas da 0h.
        'app:conector:faxinar' => [
            'comando' => 'app:conector:faxinar --no-interaction',
            'cron'    => '10 1 * * *',
        ],
        // 1h30: guarda de 12 meses das batidas recusadas por GPS do ponto (docs/specs/ponto-recusas-de-gps.md, 10.1).
        // Apaga, de todos os escritórios, as linhas com mais de 12 meses; rodar de novo apaga 0. Depois das purgas da 0h.
        'app:ponto:limpar-recusas' => [
            'comando' => 'app:ponto:limpar-recusas --no-interaction',
            'cron'    => '30 1 * * *',
        ],
        // 1h40: guarda de 14 dias das redes vistas nas sedes do ponto (docs/specs/ponto-sem-gps-rede-do-escritorio.md,
        // 3.4). Apaga, de todos os escritórios, as observações com mais de 14 dias; rodar de novo apaga 0.
        'app:ponto:limpar-redes' => [
            'comando' => 'app:ponto:limpar-redes --no-interaction',
            'cron'    => '40 1 * * *',
        ],
        // 1h50: os ids de aviso da Meta já tratados (docs/specs/whatsapp-api-oficial-1812.md, 3.1). Apaga os com mais de 30
        // dias; a Meta só reenvia por 7. Não guardam conteúdo nenhum; rodar de novo apaga 0.
        'app:whatsapp:limpar-avisos' => [
            'comando' => 'app:whatsapp:limpar-avisos --no-interaction',
            'cron'    => '50 1 * * *',
        ],
        // Dias 1 e 11, 1h: importação dos índices do BCB (INPC, IPCA, taxa legal, Selic, IPCA-E, IGP-M, IGP-DI e
        // INCC), como no DEPLOY.md (04h UTC). Ligada por decisão do dono em 23/10/2026. O dia 11 pega o INPC e o
        // IPCA; o dia 1 pega o IGP-M e o IPCA-E, que saem no fim do mês. Série que falha não impede as outras.
        'app:importar-indices-monetarios' => [
            'comando' => 'app:importar-indices-monetarios --no-interaction',
            'cron'    => '0 1 1,11 * *',
        ],
        // 2h10: vínculos dos escritórios com os convênios (docs/specs/convenios.md, §5.1). Cria o vínculo OAB de quem
        // cabe, marca a prova pendente e encerra o que saiu (estado, UF sem convênio, 30 dias sem prova, validade).
        'app:convenios:sincronizar-vinculos' => [
            'comando' => 'app:convenios:sincronizar-vinculos --no-interaction',
            'cron'    => '10 2 * * *',
        ],
        // 3h: captação das comunicações do DJEN dos últimos 2 dias (como no crontab real, 06h UTC).
        'app:djen:sincronizar' => [
            'comando' => 'app:djen:sincronizar --dias=2 --no-interaction',
            'cron'    => '0 3 * * *',
        ],
        // Espelho R2 (P2.5 e P2.7, docs/specs/p2-gravacao-dupla.md): os três rodam com --se-ligado e, com
        // ARMAZENAMENTO_ESPELHO_CATEGORIAS vazia ou sem ESPELHO_R2_*, terminam com sucesso sem fazer nada.
        // 3h30: reconciliação diária. Presença e tamanho de tudo; SHA-256 só da fatia do dia da semana
        // (1/7 das referências, fatia estável), então a semana cobre tudo e nenhuma noite lê o acervo
        // inteiro. Falha, e avisa, quando há ausente, tamanho ou SHA divergente, erro de consulta ao R2
        // ou envio em "falhou" na outbox.
        'armazenamento:reconciliar-espelho' => [
            'comando' => 'armazenamento:reconciliar-espelho --se-ligado --fatia=auto --no-interaction',
            'cron'    => '30 3 * * *',
        ],
        // 4h30: retenção de 90 dias da outbox (LGPD, I4). Vale mesmo com a cópia desligada.
        'armazenamento:limpar-replicacao' => [
            'comando' => 'armazenamento:limpar-replicacao --se-ligado --no-interaction',
            'cron'    => '30 4 * * *',
        ],
        // 4h40: conferência diária do espelho do Master Med pelo retrato do Med (docs/specs/master-med.md 7.2(a)).
        // Sem MED_API_URL (ou sem o par MED_ORDENS_*) termina com sucesso sem chamar nada; no fim apaga as
        // conferências com mais de 180 dias. Depois da limpeza da replicação das 4h30.
        'app:master-med:conferir' => [
            'comando' => 'app:master-med:conferir --no-interaction',
            'cron'    => '40 4 * * *',
        ],
        // Segunda, 8h: resumo semanal ao cliente.
        'app:push:resumo-semanal-cliente' => [
            'comando' => 'app:push:resumo-semanal-cliente --no-interaction',
            'cron'    => '0 8 * * 1',
        ],
        // Segunda, 7h30: rotina da Controladoria. Lança no Registro de cada pasta ativa só o alerta novo
        // (spec central-documentos-controladoria.md, "Rotina de segunda-feira"). Antes do resumo das 8h.
        'app:pastas:rotina-controladoria' => [
            'comando' => 'app:pastas:rotina-controladoria --no-interaction',
            'cron'    => '30 7 * * 1',
        ],
        // Todo dia, 10h05 e 10h15: os relatórios mensais (o comando só envia na primeira
        // segunda-feira do mês, uma vez por escritório).
        'app:pastas:relatorio-sem-processo' => [
            'comando' => 'app:pastas:relatorio-sem-processo --no-interaction',
            'cron'    => '5 10 * * *',
        ],
        'app:pastas:relatorio-pastas-paradas' => [
            'comando' => 'app:pastas:relatorio-pastas-paradas --no-interaction',
            'cron'    => '15 10 * * *',
        ],
        // 23h50: foto diária das métricas do sistema (contas, usuários, pastas, armazenamento) para a visão
        // "Diário" do gráfico Crescimento do Painel do Master. Roda no fim do dia (Brasília), como a do Dashboard.
        'app:master:retratar-metricas' => [
            'comando' => 'app:master:retratar-metricas --no-interaction',
            'cron'    => '50 23 * * *',
        ],
        // 23h55: foto do estoque do Dashboard. O comando fotografa "hoje" no fuso do PHP
        // (Brasília), então roda no fim do dia, para a foto ter o dia inteiro.
        'app:dashboard:fotografar' => [
            'comando' => 'app:dashboard:fotografar --no-interaction',
            'cron'    => '55 23 * * *',
        ],
        // Aos 15 minutos de cada hora: conciliação das assinaturas de espaço do Contribua (cartão). Reprocessa
        // avisos de gateway pendentes, reconsulta as assinaturas que ainda podem mudar e devolve ao Free quem
        // passou do fim do mês pago. Rede de segurança do webhook; idempotente. Sai com erro só quando nenhuma
        // reconsulta deu certo (credencial errada ou gateway fora do ar).
        'app:contribua:conciliar-assinaturas' => [
            'comando' => 'app:contribua:conciliar-assinaturas --no-interaction',
            'cron'    => '15 * * * *',
        ],
        // A cada 15 minutos: conciliação do registro único de pagamentos (gateway, M0b). Reconsulta no banco as
        // cobranças que o aviso não trouxe, expira as vencidas e resume as divergentes. Sem integração
        // conectada, termina com sucesso sem fazer nada.
        'app:pagamento:conciliar' => [
            'comando' => 'app:pagamento:conciliar --no-interaction',
            'cron'    => '*/15 * * * *',
        ],
        // A cada minuto: o worker do espelho leva ao R2 até 50 envios pendentes e sai. O consumidor é um só
        // e roda uma tarefa por vez, então duas rodadas nunca correm juntas; uma rodada que passa do
        // minuto não acumula atrasadas (processOnlyLastMissedRun). Antes do Drive, que é o mais demorado.
        'armazenamento:replicar-espelho' => [
            'comando' => 'armazenamento:replicar-espelho --se-ligado --limite=50 --no-interaction',
            'cron'    => '* * * * *',
        ],
        // A cada minuto: lê o resultado do builder dos blogs (spec painel-artigos-blogs, seção 6.1). Sem pedido aberto,
        // termina na hora sem fazer nada. Sai com erro quando uma geração falhou, para o aviso chegar ao Master.
        'blog:conferir-publicacoes' => [
            'comando' => 'blog:conferir-publicacoes --no-interaction',
            'cron'    => '* * * * *',
        ],
        // A cada 5 minutos: publica os artigos dos blogs agendados cuja hora chegou (spec painel-artigos-blogs, P5).
        // Sem artigo vencido, termina na hora. Sai com erro quando algum falhou e voltou a rascunho.
        'blog:publicar-agendados' => [
            'comando' => 'blog:publicar-agendados --no-interaction',
            'cron'    => '*/5 * * * *',
        ],
        // A cada minuto: horário programado do Voto. Abre as pautas que chegaram na hora de abrir e encerra as que
        // chegaram na de encerrar (abre e encerra sozinha, sem ação da mesa). Sem pauta programada, termina na hora.
        'voto:executar-programacao' => [
            'comando' => 'voto:executar-programacao --no-interaction',
            'cron'    => '* * * * *',
        ],
        // Aos 25 minutos de cada hora: vence os backups prontos que passaram de 7 dias (apaga o ZIP depois do commit) e
        // marca como falhou o que ficou mais de 2 h em preparo (worker caiu). De hora em hora, fora dos minutos já
        // ocupados (:00 Drive, :15 Contribua); sem pedido para vencer, termina na hora (spec backup, seção 5).
        'app:backup:vencer' => [
            'comando' => 'app:backup:vencer --no-interaction',
            'cron'    => '25 * * * *',
        ],
        // De hora em hora: envio do sistema para o Drive (só sistema para Drive; importar nunca
        // é automático). Sem --tenant-id: percorre todos os escritórios com Drive conectado; o
        // escritório que desconecta para de enviar (decisão do dono, 24/10/2026). Sem nenhum
        // conectado, termina com sucesso. O --usuario-id é obrigatório no comando (só o modo
        // importar o usa).
        'app:sync:reconciliar' => [
            'comando' => 'app:sync:reconciliar --usuario-id=1 --modo=enviar --no-interaction',
            'cron'    => '0 * * * *',
        ],
    ];

    private ?Schedule $schedule = null;

    public function __construct(
        #[Autowire(service: 'cache.agendador')]
        private readonly CacheInterface $estado,
        #[Autowire(service: 'lock.agendador.factory')]
        private readonly LockFactory $travas,
    ) {
    }

    /** @return array<string, array{comando: string, cron: string}> chave = nome do comando */
    public static function tarefas(): array
    {
        return self::TAREFAS;
    }

    public function getSchedule(): Schedule
    {
        if ($this->schedule !== null) {
            return $this->schedule;
        }

        $fuso      = new \DateTimeZone(self::FUSO);
        $mensagens = [];
        foreach (self::tarefas() as $tarefa) {
            $mensagens[] = RecurringMessage::cron($tarefa['cron'], new RunCommandMessage($tarefa['comando']), $fuso);
        }

        return $this->schedule = (new Schedule())
            ->add(...$mensagens)
            ->stateful($this->estado)
            ->processOnlyLastMissedRun(true)
            ->lock($this->travas->createLock(self::TRAVA));
    }
}
