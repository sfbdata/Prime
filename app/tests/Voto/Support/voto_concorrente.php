<?php

declare(strict_types=1);

/*
 * O voto do OrdemDosBloqueiosDoVotoTest, num processo e numa conexão só dele. Pede as mesmas travas do
 * RegistrarVotoUseCase, na mesma ordem: a linha da pauta, avisa o teste, e depois a linha da unidade. Entre as duas,
 * espera até ver a conexão do teste parada numa trava: é o instante em que os dois fluxos se cruzam.
 *
 * Com "encerra", em vez de votar ele encerra a pauta: é a presença que chega no instante em que a mesa encerra a última.
 * Com "segundaPautaId" ele é a presença: lê as duas pautas com FOR SHARE, em id crescente, e depois pede a unidade.
 *
 * Os parâmetros chegam em JSON pela variável VOTO_TRAVA (conexão, ids e o pid da conexão do teste). Saída: "pauta" com
 * a primeira trava na mão e, no fim, "confirmou" ou o SQLSTATE da recusa (40P01 = deadlock).
 */

$p = json_decode((string) getenv('VOTO_TRAVA'), true, 512, \JSON_THROW_ON_ERROR);

$abrir = static fn (): PDO => new PDO(
    sprintf('pgsql:host=%s;port=%d;dbname=%s', $p['host'], $p['port'], $p['dbname']),
    $p['user'],
    $p['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$voto = $abrir();
$observador = $abrir();

// Se o teste falhar com a unidade presa, o voto desiste (55P03) em vez de esperar para sempre.
$voto->exec("SET lock_timeout = '15s'");
$voto->beginTransaction();
$segunda = $p['segundaPautaId'] ?? null;
$voto->prepare('SELECT id FROM voto.assembleia_pauta WHERE id = ? FOR ' . (null === $segunda ? 'UPDATE' : 'SHARE'))->execute([$p['pautaId']]);
fwrite(\STDOUT, "pauta\n");
fflush(\STDOUT);

$parado = $observador->prepare("SELECT 1 FROM pg_stat_activity WHERE pid = ? AND wait_event_type = 'Lock'");
$limite = microtime(true) + 10;
do {
    if (microtime(true) > $limite) {
        fwrite(\STDOUT, "o outro fluxo não esperou nenhuma trava\n");
        exit(1);
    }
    usleep(20_000);
    $parado->execute([$p['pid']]);
} while (false === $parado->fetchColumn());

try {
    if (null !== $segunda) {
        $voto->prepare('SELECT id FROM voto.assembleia_pauta WHERE id = ? FOR SHARE')->execute([$segunda]);
    }
    if ($p['encerra'] ?? false) {
        $voto->prepare("UPDATE voto.assembleia_pauta SET estado = 'encerrada', encerrada_em = now() WHERE id = ?")->execute([$p['pautaId']]);
    }
    $voto->prepare('SELECT id FROM voto.assembleia_unidade WHERE id = ? FOR UPDATE')->execute([$p['unidadeId']]);
    $voto->commit();
    fwrite(\STDOUT, "confirmou\n");
} catch (PDOException $recusa) {
    fwrite(\STDOUT, $recusa->getCode() . "\n");
}
