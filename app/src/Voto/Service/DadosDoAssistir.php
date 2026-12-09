<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Voto\DTO\AssembleiaNoPainel;
use App\Voto\DTO\PautaNoPainel;
use App\Voto\Twig\EquipeExtension;
use App\Voto\Enum\SigiloDoVoto;
use App\Voto\Enum\TipoDaPauta;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Os números e os textos da janela "Assistir ao vivo" de uma pauta (desenho 18, vivoHtml), numa fonte só: a página
 * renderizada no servidor e o JSON que a atualiza (a cada 5 s) usam este mesmo array. Sem nome, e-mail nem unidade:
 * só contagens, peso, quórum, cronômetro, chip e, com a pauta apurada, o texto do resultado. Nunca parcial de votos.
 */
final class DadosDoAssistir
{
    public function __construct(
        private readonly TranslatorInterface $tradutor,
        private readonly Environment $twig,
        private readonly EquipeExtension $equipe,
    ) {
    }

    /** @return array<string, mixed> */
    public function montar(AssembleiaNoPainel $assembleia, PautaNoPainel $p, \DateTimeImmutable $agora): array
    {
        $segundos = $p->segundosRestantes($agora);
        $cronometro = null;
        if ($p->aberta() && !$p->suspensa()) {
            $cronometro = [
                'segundos' => $segundos,
                'texto' => null === $segundos
                    ? $this->tradutor->trans('voto.assembleia.gestor.mesa.sem_prazo_definido')
                    : $this->tradutor->trans('voto.assembleia.gestor.mesa.encerra_em', ['tempo' => sprintf('%02d:%02d', intdiv($segundos, 60), $segundos % 60)]),
            ];
        }

        return [
            'chip' => $this->chip($p),
            'chipCor' => $this->chipCor($p),
            'votantes' => $p->votantes,
            'aptos' => $p->unidadesAptas,
            'percentual' => $p->pctPesoTexto() . '%',
            'largura' => $p->larguraDaBarra(),
            'quorumMarca' => $p->exigeQuorum() ? $p->quorumTexto() : null,
            'quorumTexto' => $this->quorum($assembleia, $p),
            'quorumOk' => !$p->exigeQuorum() || $p->quorumAtingido(),
            'cronometro' => $cronometro,
            'resultado' => $this->resultado($p),
            'nominal' => $this->nominal($assembleia, $p),
            'atualizado' => $this->tradutor->trans('voto.assembleia.gestor.assistir.atualizado', ['hora' => $agora->format('H:i:s')]),
        ];
    }

    /**
     * A relação nominal só no voto aberto ao vivo e só para quem a vê em Resultados e na ata (`voto_ve_relacao`); nunca
     * no voto secreto nem em outro sigilo. Mesmo nome e mesmo texto do voto da relação.
     *
     * @return list<array{nome: string, voto: string}>
     */
    private function nominal(AssembleiaNoPainel $assembleia, PautaNoPainel $p): array
    {
        if (SigiloDoVoto::AbertoAoVivo !== $p->getSigilo() || null === $p->getNominal() || !$this->equipe->veRelacao($assembleia->id)) {
            return [];
        }
        $linhas = [];
        foreach ($p->getNominal() as $v) {
            $voto = match (true) {
                $v->nulo() => $this->tradutor->trans('voto.assembleia.gestor.nominal.nulo', ['numero' => $v->numeroNulo]),
                $v->abstencao => $this->tradutor->trans(TipoDaPauta::EleicaoDeCargo === $p->tipo ? 'voto.assembleia.cedula.voto_em_branco' : 'voto.assembleia.cedula.abstencao'),
                default => sprintf('%0' . $p->digitos . 'd', $v->numero) . ' ' . $v->rotulo,
            };
            $linhas[] = ['nome' => '' === $v->bloco ? $v->identificacao : $v->bloco . ' · ' . $v->identificacao, 'voto' => $voto];
        }

        return $linhas;
    }

    /** Cor do chip como o `stOf` do desenho: cancelada, suspensa, apurada (encerrada com resultado) ou a da situação. */
    private function chipCor(PautaNoPainel $p): string
    {
        return match (true) {
            $p->cancelada() => '#6b2a2e',
            $p->suspensa() => '#8a6200',
            $p->encerrada() && null !== $p->resultado => '#0b3550',
            default => $p->cor(),
        };
    }

    /** Texto do chip como o `stOf` do desenho: a pauta encerrada e apurada aparece como "Apurada". */
    private function chip(PautaNoPainel $p): string
    {
        if (!$p->cancelada() && !$p->suspensa() && $p->encerrada() && null !== $p->resultado) {
            return $this->tradutor->trans('voto.assembleia.gestor.assistir.apurada');
        }

        return $this->tradutor->trans($p->cancelada()
            ? 'voto.assembleia.gestor.chip_ciclo.cancelada'
            : ($p->suspensa() ? 'voto.assembleia.gestor.chip_ciclo.suspensa' : 'voto.assembleia.gestor.situacao.' . $p->situacao()));
    }

    /** Nulo enquanto a pauta não abriu: o quórum só é fixado na abertura (pela convocação), e antes disso nada é dito. */
    private function quorum(AssembleiaNoPainel $assembleia, PautaNoPainel $p): ?string
    {
        $base = 'voto.assembleia.gestor.assistir.';
        if (null === $p->quorumExigido) {
            return null;
        }
        if (!$p->exigeQuorum()) {
            return $this->tradutor->trans($base . 'sem_exigencia_de_quorum');
        }
        $q = $p->quorumTexto();
        if ($p->quorumAtingido()) {
            return $this->tradutor->trans($base . 'quorum_atingido', ['q' => $q]);
        }
        if ($assembleia->porFracao()) {
            // Por fração ideal: faltam (quórum - soma das frações de quem votou), o mesmo peso de pctPeso().
            $falta = bcsub($p->quorumExigido ?? '0', $p->pctPeso(), 2);
            if (bccomp($falta, '0', 2) > 0) {
                $texto = number_format((float) $falta, 2, ',', '.');
                $texto = str_contains($texto, ',') ? rtrim(rtrim($texto, '0'), ',') : $texto;

                return $this->tradutor->trans($base . 'quorum_exigido_faltam_fracao', ['q' => $q, 'x' => $texto]);
            }

            return $this->tradutor->trans($base . 'quorum_exigido', ['q' => $q]);
        }
        // ceil(aptos * q / 100) em inteiros (q em centésimos de ponto percentual), sem float
        $precisa = intdiv($p->unidadesAptas * (int) bcmul($p->quorumExigido ?? '0', '100', 0) + 9999, 10000);
        $faltam = max(0, $precisa - $p->votantes);

        return 0 === $faltam
            ? $this->tradutor->trans($base . 'quorum_exigido', ['q' => $q])
            : $this->tradutor->trans($base . 'quorum_exigido_faltam', ['q' => $q, 'n' => $faltam]);
    }

    /** O mesmo texto do relatório e do telão (macro `resumo`); só com a pauta encerrada e apurada, nunca parcial. */
    private function resultado(PautaNoPainel $p): ?string
    {
        if (!$p->encerrada() || null === $p->resultado) {
            return null;
        }
        $texto = $this->twig->render('voto/assembleia/_texto_do_resultado_puro.html.twig', ['r' => $p->resultado]);

        return html_entity_decode(trim($texto), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
