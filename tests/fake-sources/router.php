<?php

/**
 * Routeur de « php -S » : imite les quatre API (géocodage Open-Meteo, Open-Meteo, MET Norway, wttr.in), pour que
 * tests/verifier-pannes.sh essaie de vraies pannes sans jamais appeler internet.
 *
 * Les quatre sont distinguées par leur chemin (et servies sur quatre ports, voir compose.yaml). Les heures sont proches de maintenant, et les
 * en-têtes de cache sont ceux des vraies API : Expires et Last-Modified pour MET Norway, max-age=600 pour wttr.in,
 * aucun pour Open-Meteo.
 *
 *   POST /_mode/{source}/{mode}   source : geocoding | open-meteo | met-norway | wttr
 *                                 mode : ok | slow | 500 | slow500 | garbage
 *   POST /_reset                  tout en « ok », journal vidé
 *   GET  /_log                    les requêtes reçues, en JSON : source, chemin, requête, User-Agent
 *
 * ok : 200 normal. slow : 200 après 5 s (le processus de la source est occupé pendant ce temps). 500 : erreur immédiate, avec « Expires » dans une heure (et max-age pour
 * wttr.in), que le client HTTP ne doit pas garder. slow500 : cette erreur après 1,8 s. garbage : 200 avec une page
 * HTML, et les en-têtes de cache de la source.
 */
const SOURCES = ['geocoding', 'open-meteo', 'met-norway', 'wttr'];
const MODES = ['ok', 'slow', '500', 'slow500', 'garbage'];

$state = (getenv('FAKE_STATE_DIR') ?: sys_get_temp_dir().'/fake-sources');
if (!is_dir($state)) {
    @mkdir($state, 0o777, true);
}
$logFile = $state.'/log.jsonl';

// Sans keep-alive : une connexion gardée collerait la requête suivante à un processus encore occupé par un « slow ».
header('Connection: close');

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

$json = static function (mixed $data, int $status = 200): true {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    return true;
};

if ('POST' === $method && 1 === preg_match('#^/_mode/([a-z-]+)/([a-z0-9]+)$#', $path, $m)) {
    if (!in_array($m[1], SOURCES, true) || !in_array($m[2], MODES, true)) {
        return $json(['error' => 'source ou mode inconnu'], 400);
    }
    file_put_contents($state.'/mode-'.$m[1], $m[2]);

    return $json(['source' => $m[1], 'mode' => $m[2]]);
}
if ('POST' === $method && '/_reset' === $path) {
    foreach (SOURCES as $source) {
        @unlink($state.'/mode-'.$source);
    }
    file_put_contents($logFile, '');

    return $json(['reset' => true]);
}
if ('GET' === $method && '/_log' === $path) {
    $lines = is_file($logFile) ? file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];

    return $json(array_map(static fn (string $l): mixed => json_decode($l, true), $lines ?: []));
}

$source = match (true) {
    str_starts_with($path, '/v1/search'), str_starts_with($path, '/v1/get') => 'geocoding',
    str_starts_with($path, '/v1/forecast') => 'open-meteo',
    str_starts_with($path, '/weatherapi/locationforecast/2.0/compact') => 'met-norway',
    1 === preg_match('#^/-?\d+(\.\d+)?,-?\d+(\.\d+)?$#', $path) => 'wttr',
    default => null,
};
if (null === $source) {
    return $json(['error' => 'chemin inconnu : '.$path], 404);
}

file_put_contents($logFile, json_encode([
    'source' => $source,
    'at' => round(microtime(true), 3),
    'path' => $path,
    'query' => (string) ($_SERVER['QUERY_STRING'] ?? ''),
    'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND | LOCK_EX);

$mode = is_file($state.'/mode-'.$source) ? trim((string) file_get_contents($state.'/mode-'.$source)) : 'ok';

$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$httpDate = static fn (DateTimeImmutable $t): string => gmdate('D, d M Y H:i:s \G\M\T', $t->getTimestamp());

// Les en-têtes de cache de chaque vraie API.
$cacheHeaders = static function () use ($source, $now, $httpDate): void {
    if ('met-norway' === $source) {
        header('Expires: '.$httpDate($now->modify('+10 minutes')));
        header('Last-Modified: '.$httpDate($now));
    } elseif ('wttr' === $source) {
        header('Cache-Control: max-age=600');
    }
};

if (in_array($mode, ['500', 'slow500'], true)) {
    if ('slow500' === $mode) {
        usleep(1_800_000);
    }
    http_response_code(500);
    // Une erreur qui se ferait garder par un cache HTTP si on la laissait faire.
    header('Expires: '.$httpDate($now->modify('+1 hour')));
    header('Cache-Control: max-age=600');
    header('Content-Type: text/plain');
    echo 'Oups';

    return true;
}
if ('slow' === $mode) {
    sleep(5);
}
if ('garbage' === $mode) {
    $cacheHeaders();
    header('Content-Type: text/html');
    echo '<html><body><h1>Erreur</h1></body></html>';

    return true;
}

$paris = [
    'id' => 2988507, 'name' => 'Paris', 'latitude' => 48.85341, 'longitude' => 2.3488, 'elevation' => 42.0,
    'timezone' => 'Europe/Paris', 'country_code' => 'FR', 'admin1' => 'Île-de-France', 'country' => 'France',
];

if ('geocoding' === $source) {
    if (str_starts_with($path, '/v1/get')) {
        return (int) ($_GET['id'] ?? 0) === $paris['id']
            ? $json($paris + ['generationtime_ms' => 0.2])
            : $json(['error' => true, 'reason' => 'Location ID not found.'], 400);
    }

    // Sans résultat, la vraie API répond 200 sans clé « results ».
    return str_contains(mb_strtolower((string) ($_GET['name'] ?? '')), 'paris')
        ? $json(['results' => [$paris], 'generationtime_ms' => 0.3])
        : $json(['generationtime_ms' => 0.3]);
}

$cacheHeaders();

if ('wttr' === $source) {
    // Aucune date, heure UTC : quelques minutes en arrière, jamais dans le futur.
    header('Content-Type: text/plain; charset=utf-8');
    echo json_encode(['current_condition' => [[
        'temp_C' => '8', 'humidity' => '60', 'windspeedKmph' => '12',
        'observation_time' => $now->modify('-2 minutes')->format('h:i A'),
    ]]], JSON_THROW_ON_ERROR);

    return true;
}

if ('met-norway' === $source) {
    $series = [];
    foreach (['-90 minutes', '-1 minute', '+1 hour'] as $offset) {
        $at = $now->modify($offset);
        $series[] = ['time' => $at->format('Y-m-d\TH:i:s\Z'), 'data' => ['instant' => ['details' => [
            'air_temperature' => 6.5, 'relative_humidity' => 70.0, 'wind_speed' => 3.0,
        ]]]];
    }

    return $json(['type' => 'Feature', 'properties' => ['timeseries' => $series]]);
}

// Open-Meteo : aucun en-tête de cache, heure UTC sans décalage écrit, arrondie au quart d'heure.
$quarter = $now->setTime((int) $now->format('G'), intdiv((int) $now->format('i'), 15) * 15);

return $json(['current' => [
    'time' => $quarter->format('Y-m-d\TH:i'), 'interval' => 900,
    'temperature_2m' => 7.1, 'relative_humidity_2m' => 65, 'wind_speed_10m' => 11.2,
]]);
