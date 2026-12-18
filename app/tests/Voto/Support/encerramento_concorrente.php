<?php

declare(strict_types=1);

/*
 * A mesa dos testes de duas conexões do Voto, num processo e numa conexão só dela: trava a linha da pauta, avisa o
 * teste, espera até ver a conexão dele parada nessa trava, faz a `acao` (encerrar, que é o padrão, arquivar ou abrir) e
 * confirma. `primeira`, com abrir, grava também a hora da lista na assembleia, como na primeira abertura.
 *
 * Os parâmetros chegam em JSON pela variável VOTO_TRAVA (conexão, ids e o pid da conexão do teste). Saída:
 * "pauta" com a trava na mão e, no fim, "confirmou" ou o motivo da falha.
 */

$p = json_decode((string) getenv('VOTO_TRAVA'), true, 512, \JSON_THROW_ON_ERROR);

$abrir = static fn (): PDO => new PDO(
    sprintf('pgsql:host=%s;port=%d;dbname=%s', $p['host'], $p['port'], $p['dbname']),
    $p['user'],
    $p['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$mesa = $abrir();
$observador = $abrir();

$mesa->exec("SET lock_timeout = '15s'");
$mesa->beginTransaction();
$mesa->prepare('SELECT id FROM voto.assembleia_pauta WHERE id = ? FOR UPDATE')->execute([$p['pautaId']]);
fwrite(\STDOUT, "pauta\n");
fflush(\STDOUT);

$parado = $observador->prepare("SELECT 1 FROM pg_stat_activity WHERE pid = ? AND wait_event_type = 'Lock'");
$limite = microtime(true) + 10;
do {
    if (microtime(true) > $limite) {
        fwrite(\STDOUT, "o teste não esperou a trava da pauta\n");
        exit(1);
    }
    usleep(20_000);
    $parado->execute([$p['pid']]);
} while (false === $parado->fetchColumn());

$acao = $p['acao'] ?? 'encerrar';
if ('arquivar' === $acao) {
    $mesa->prepare("UPDATE voto.assembleia SET arquivada_em = now(), arquivada_motivo = 'Criada em duplicidade', arquivada_por_nome = 'Mesa' WHERE id = ?")->execute([$p['assembleiaId']]);
} elseif ('abrir' === $acao) {
    if ($p['primeira'] ?? false) {
        $mesa->prepare("UPDATE voto.assembleia SET lista_travada_em = now(), hash_da_lista = repeat('a', 64) WHERE id = ?")->execute([$p['assembleiaId']]);
    }
    $mesa->prepare("UPDATE voto.assembleia_pauta SET estado = 'aberta', aberta_em = now(), aberta_por_nome = 'Mesa', convocacao = 1 WHERE id = ?")->execute([$p['pautaId']]);
} else {
    $mesa->prepare("UPDATE voto.assembleia_pauta SET estado = 'encerrada', encerrada_em = now(), encerrada_por_nome = 'Mesa' WHERE id = ?")->execute([$p['pautaId']]);
}
$mesa->commit();
fwrite(\STDOUT, "confirmou\n");
