<?php

/**
 * Routeur de « php -S » pour les tests de durée : une fausse source météo, dont le comportement vient de l'environnement.
 *
 * FAKE_SOURCE   open-meteo | met-norway | wttr : le format du corps de la réponse 200
 * FAKE_MODE     ok | silent | slow500 | slow500-then-silent | retry-after
 * FAKE_COUNTER  fichier qui compte les requêtes (pour slow500-then-silent)
 */
$source = getenv('FAKE_SOURCE') ?: 'open-meteo';
$mode = getenv('FAKE_MODE') ?: 'ok';
$counterFile = getenv('FAKE_COUNTER') ?: sys_get_temp_dir().'/fake-source-counter';

$count = (int) @file_get_contents($counterFile) + 1;
file_put_contents($counterFile, (string) $count, LOCK_EX);

// Un « silence » dure plus que la durée maximale de n'importe quel client.
$silence = static function (): never {
    sleep(30);
    exit;
};

switch ($mode) {
    case 'silent':
        $silence();
        // no break
    case 'slow500':
        usleep(1_800_000);
        http_response_code(500);
        echo 'Oups';

        return true;
    case 'slow500-then-silent':
        if ($count > 1) {
            $silence();
        }
        usleep(1_800_000);
        http_response_code(500);
        echo 'Oups';

        return true;
    case 'retry-after':
        http_response_code(429);
        header('Retry-After: 8');
        echo 'Too many requests';

        return true;
}

$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
header('Content-Type: '.('wttr' === $source ? 'text/plain' : 'application/json'));
echo json_encode(match ($source) {
    'met-norway' => ['properties' => ['timeseries' => [['time' => $now->format('Y-m-d\TH:i:s\Z'), 'data' => ['instant' => ['details' => [
        'air_temperature' => 6.0, 'relative_humidity' => 50, 'wind_speed' => 3,
    ]]]]]]],
    'wttr' => ['current_condition' => [[
        'temp_C' => '8', 'humidity' => '50', 'windspeedKmph' => '10', 'observation_time' => $now->format('h:i A'),
    ]]],
    default => ['current' => [
        'time' => $now->format('Y-m-d\TH:i'), 'temperature_2m' => 5.0, 'relative_humidity_2m' => 50, 'wind_speed_10m' => 10,
    ]],
}, JSON_THROW_ON_ERROR);

return true;
