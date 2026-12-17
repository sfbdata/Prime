<?php

declare(strict_types=1);

namespace App\Voto\EventListener;

use App\Voto\Entity\Assembleia;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Service\AssembleiaDaRota;
use App\Voto\Service\AvisosDoVoto;
use App\Voto\Service\GuardaDaEquipeDoVoto;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * As rotas da casca (spec docs/specs/voto-excluir-historico-0912.md, seção 7, tabela "Rotas da casca"): com o histórico
 * da assembleia excluído, a rota que lê ou grava dado apagado, ou cria dado de eleição novo, recusa com o aviso "O
 * histórico desta assembleia foi excluído." ({@see Assembleia::exigirHistoricoPresente()}); a que mexe só no que a casca
 * mantém continua, e as de regra própria recusam pela regra delas. Toda rota `voto_assembleia_*` com `{id}` está em UMA
 * das duas listas, com o motivo (o `CascaDoHistoricoExcluidoTest` percorre o router e falha na que faltar).
 *
 * Roda depois da `BarreiraDaEquipeListener` (prioridade menor): quem está Oculto ou só lê já recebeu o 403 dela. A guarda
 * do módulo vem antes do aviso, para quem não tem o Voto não saber nem que a assembleia existe. As gravações recusam
 * também pelo método rico da entidade, nunca só pela rota. Cédula (`cedula*`) e portal (`portal*`) não passam por aqui:
 * a unidade apagada não acha o token, e o portal trata a casca como não encontrada.
 *
 * Resposta: tela com o toast vermelho do Voto na Gestão eleitoral; os dados ao vivo (JSON) recebem 409 com o aviso.
 */
#[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: -8)]
final class BarreiraDoHistoricoExcluidoListener
{
    /** @var array<string, string> lê ou grava o que a exclusão apagou, ou cria dado de eleição novo na casca */
    public const ROTAS_QUE_RECUSAM = [
        'voto_assembleia_assistir' => 'lê participação e resultado da pauta, que saíram.',
        'voto_assembleia_assistir_dados' => 'lê participação e resultado da pauta, que saíram.',
        'voto_assembleia_unidades' => 'lista de aptos, que saiu.',
        'voto_assembleia_unidades_ao_vivo' => 'lista nominal de quem votou, que saiu.',
        'voto_assembleia_ocorrencias' => 'ocorrências da votação, que saíram.',
        'voto_assembleia_avaliacoes' => 'avaliações do conselho (ocorrências da unidade), que saíram.',
        'voto_assembleia_telao' => 'conduz e mostra a votação e o resultado, que saíram.',
        'voto_assembleia_telao_dados' => 'dados ao vivo do telão, que saíram.',
        'voto_assembleia_lembrete' => 'quem não votou: lista de aptos e participações, que saíram.',
        'voto_assembleia_lembrete_csv' => 'quem não votou: lista de aptos e participações, que saíram.',
        'voto_assembleia_relatorio_pdf' => 'resumo do resultado, que saiu.',
        'voto_assembleia_relatorio_imagem' => 'resumo do resultado, que saiu.',
        'voto_assembleia_divulgacao' => 'link e QR Code para votar numa assembleia sem cédulas.',
        'voto_assembleia_divulgacao_arquivo' => 'cartaz para votar numa assembleia sem cédulas.',
        'voto_assembleia_ata' => 'relatório e ata com resultado e relação de votantes, que saíram.',
        'voto_assembleia_minuta' => 'minuta da ata com resultado e relação de votantes, que saíram.',
        'voto_assembleia_pauta_minuta' => 'minuta da ata de uma votação, com o resultado que saiu.',
        'voto_assembleia_documento_auditoria' => 'documento de auditoria: lista de votantes e códigos BJV, que saíram.',
        'voto_assembleia_lista_de_presenca' => 'lista de presença: lista de aptos e participações, que saíram.',
        'voto_assembleia_conferir_publicacao' => 'revisão para publicar: lê a lista de aptos e as opções, que saíram.',
        'voto_assembleia_unidades_importar' => 'grava lista de aptos nova na casca.',
        'voto_assembleia_unidade_incluir' => 'grava participante novo na casca.',
        'voto_assembleia_unidades_enviar' => 'envia links de voto de unidades que saíram.',
        'voto_assembleia_unidades_reenviar_falhas' => 'envia links de voto de unidades que saíram.',
        'voto_assembleia_unidades_andamento' => 'andamento do envio dos links das unidades que saíram.',
        'voto_assembleia_unidade_reenviar' => 'envia link de voto de unidade que saiu.',
        'voto_assembleia_unidade_novo_link' => 'grava link novo de unidade que saiu.',
        'voto_assembleia_unidade_editar' => 'grava unidade que saiu.',
        'voto_assembleia_unidade_corrigir_contato' => 'grava o contato de unidade que saiu.',
        'voto_assembleia_unidade_remover' => 'mexe na lista de aptos, que saiu.',
        'voto_assembleia_unidade_ocorrencia' => 'grava ocorrência de unidade que saiu.',
        'voto_assembleia_avaliacao_decidir' => 'grava decisão sobre ocorrência que saiu.',
        'voto_assembleia_pautas' => 'tela das pautas com opções e candidaturas, que saíram.',
        'voto_assembleia_passo' => 'assistente da configuração: lê lista de aptos e opções, que saíram.',
        'voto_assembleia_editar' => 'assistente da configuração (passo 1): lê a lista de aptos e as regras sobre o que saiu.',
        'voto_assembleia_pauta_criar' => 'cria pauta (dado de eleição novo) na casca.',
        'voto_assembleia_pauta_editar' => 'grava opções e candidaturas de pauta na casca.',
        'voto_assembleia_pauta_remover' => 'mexe nas pautas da casca como se fosse rascunho.',
        'voto_assembleia_pauta_abrir' => 'abre votação nova na casca.',
        'voto_assembleia_pautas_liberar' => 'abre várias votações novas na casca.',
        'voto_assembleia_pautas_encerrar' => 'encerra várias votações na casca.',
        'voto_assembleia_pauta_prazo' => 'grava prazo de votação na casca.',
        'voto_assembleia_pauta_encerrar' => 'encerra votação na casca.',
        'voto_assembleia_pauta_suspender' => 'grava suspensão de votação na casca.',
        'voto_assembleia_pauta_retomar' => 'grava retomada de votação na casca.',
        'voto_assembleia_pauta_cancelar' => 'grava cancelamento de votação na casca.',
        'voto_assembleia_pauta_retirar' => 'grava retirada de pauta na casca.',
        'voto_assembleia_pauta_devolver' => 'devolveria pauta retirada à ordem do dia: votação nova na casca.',
        'voto_assembleia_pauta_mover' => 'mexe na ordem das pautas da casca.',
        'voto_assembleia_pauta_duplicar' => 'copiaria pauta sem opções (dado de eleição novo).',
        'voto_assembleia_foto_candidatura' => 'foto de candidatura, que saiu.',
        'voto_assembleia_publicar' => 'publica (dado de eleição novo).',
        'voto_assembleia_duplicar' => 'copiaria pautas sem opções nem lista de aptos.',
        'voto_assembleia_excluir_historico' => 'o histórico já foi excluído.',
    ];

    /** @var array<string, string> mexe só no que a casca mantém, ou recusa pela regra própria */
    public const ROTAS_QUE_CONTINUAM = [
        'voto_assembleia_arquivar' => 'arquivar a casca mexe só na própria assembleia.',
        'voto_assembleia_desarquivar' => 'desarquivar a casca mexe só na própria assembleia.',
        'voto_assembleia_sala_virtual' => 'link da sala é da assembleia (a casca mantém).',
        'voto_assembleia_link_da_gravacao' => 'link da gravação é da assembleia (a casca mantém).',
        'voto_assembleia_edital' => 'o edital é a convocação, não dado da eleição (a casca mantém).',
        'voto_assembleia_edital_anexar' => 'o edital é a convocação; a regra própria trava a troca depois da votação.',
        'voto_assembleia_edital_remover' => 'o edital é a convocação; a regra própria trava a remoção depois da votação.',
        'voto_assembleia_apagar' => 'apagar a votação some com a casca inteira (continua valendo).',
        'voto_assembleia_unidades_modelo' => 'planilha modelo, sem dado.',
        'voto_assembleia_pauta_modelo' => 'modelo de pautas; a regra própria (só rascunho) recusa na casca.',
        'voto_assembleia_excluir_rascunho' => 'a regra própria recusa: a casca é publicada.',
        'voto_assembleia_excluir_simulacao' => 'a regra própria recusa: a casca não é simulação.',
        'voto_assembleia_reiniciar_simulacao' => 'a regra própria recusa: a casca não é simulação.',
    ];

    /** Rotas que respondem dados (JSON) para a tela ao vivo, e não uma tela. */
    private const ROTAS_DE_DADOS = ['voto_assembleia_assistir_dados', 'voto_assembleia_telao_dados', 'voto_assembleia_unidades_andamento'];

    public function __construct(
        private readonly AssembleiaDaRota $assembleiaDaRota,
        private readonly GuardaDaEquipeDoVoto $guarda,
        private readonly AvisosDoVoto $avisos,
        private readonly UrlGeneratorInterface $rotas,
    ) {
    }

    public function __invoke(ControllerArgumentsEvent $event): void
    {
        $request = $event->getRequest();
        $rota = (string) $request->attributes->get('_route');
        if (!$event->isMainRequest() || !isset(self::ROTAS_QUE_RECUSAM[$rota])) {
            return;
        }
        $assembleia = $this->assembleiaDaRota->resolver($event);
        if (null === $assembleia || !$assembleia->historicoExcluido()) {
            return;
        }
        $this->guarda->exigir();
        try {
            $assembleia->exigirHistoricoPresente();
        } catch (OperacaoInvalidaNaAssembleiaException $recusa) {
            $resposta = $this->recusa($request, $rota, (int) $assembleia->getId(), $recusa->getMessage());
            $event->setController(static fn (): Response => $resposta);
            $event->setArguments([]);
        }
    }

    private function recusa(Request $request, string $rota, int $id, string $aviso): Response
    {
        if (\in_array($rota, self::ROTAS_DE_DADOS, true) || $request->isXmlHttpRequest() || str_contains((string) $request->headers->get('Accept'), 'json')) {
            return new JsonResponse(['status' => 'erro', 'erro' => $aviso, 'mensagem' => $aviso], Response::HTTP_CONFLICT);
        }
        $this->avisos->erro($aviso);

        return new RedirectResponse($this->rotas->generate('voto_index', ['aba' => 'ges', '_fragment' => 'assembleia-' . $id]));
    }
}
