<?php

/**
 * Routeur de « php -S » pour les tests de durée : une fausse source météo, dont le comportement vient de l'environnement.
 *
 * FAKE_SOURCE   open-meteo | met-norway | wttr : le format du corps de la réponse 200
 * FAKE_MODE     ok | silent | drip | slow500 | fast500-then-silent | fast500-then-ok | retry-after | big-chunks
 * FAKE_COUNTER  fichier qui compte les requêtes (pour fast500-then-silent et fast500-then-ok)
 */
$source = getenv('FAKE_SOURCE') ?: 'open-meteo';
$mode = getenv('FAKE_MODE') ?: 'ok';
$counterFile = getenv('FAKE_COUNTER') ?: sys_get_temp_dir().'/fake-source-counter';

$count = (int) @file_get_contents($counterFile) + 1;
file_put_contents($counterFile, (string) $count, LOCK_EX);

// Un « silence » dure plus que la durée maximale de n'importe quel client.
$silence = static function (): never {
    sleep(30);
    exit();
};
$serverError = static function (): bool {
    http_response_code(500);
    // Une erreur qui se ferait garder par un cache HTTP si on la laissait faire.
    header('Cache-Control: max-age=600');
    echo 'Oups';

    return true;
};

$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$data = match ($source) {
    'met-norway' => ['properties' => ['timeseries' => [['time' => $now->format('Y-m-d\TH:i:s\Z'), 'data' => ['instant' => ['details' => [
        'air_temperature' => 6.0, 'relative_humidity' => 50, 'wind_speed' => 3,
    ]]]]]]],
    'wttr' => ['current_condition' => [[
        'temp_C' => '8', 'humidity' => '50', 'windspeedKmph' => '10', 'observation_time' => $now->format('h:i A'),
    ]]],
    default => ['current' => [
        'time' => $now->format('Y-m-d\TH:i'), 'temperature_2m' => 5.0, 'relative_humidity_2m' => 50, 'wind_speed_10m' => 10,
    ]],
};
if ('big-chunks' === $mode) {
    $data['padding'] = str_repeat('x', 45000); // le corps dépasse 40 Ko
}
$body = json_encode($data, JSON_THROW_ON_ERROR);

switch ($mode) {
    case 'silent':
        $silence();
        // no break
    case 'drip':
        // Un octet toutes les 100 ms, sans fin : la connexion n'est jamais muette, mais la réponse ne vient pas.
        header('Content-Type: application/json');
        for ($i = 0; $i < 300 && !connection_aborted(); ++$i) {
            echo ' ';
            flush();
            usleep(100_000);
        }

        return true;
    case 'slow500':
        usleep(1_800_000);

        return $serverError();
    case 'fast500-then-silent':
        if ($count > 1) {
            $silence();
        }

        return $serverError();
    case 'fast500-then-ok':
        if (1 === $count) {
            return $serverError();
        }
        break;
    case 'retry-after':
        http_response_code(429);
        header('Retry-After: 8');
        echo 'Too many requests';

        return true;
    case 'big-chunks':
        // Plus de 40 Ko, en blocs de 15 Ko avec 100 ms de pause : le client voit des pauses au milieu du corps.
        header('Content-Type: application/json');
        header('Cache-Control: max-age=1800');
        foreach (str_split($body, 15000) as $chunk) {
            echo $chunk;
            flush();
            usleep(100_000);
        }

        return true;
}

header('Content-Type: '.('wttr' === $source ? 'text/plain' : 'application/json'));
echo $body;

return true;
