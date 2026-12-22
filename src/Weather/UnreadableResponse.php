<?php

namespace App\Weather;

/**
 * Le corps reçu d'une source météo n'est pas un relevé exploitable (vide, HTML, champ manquant ou illisible).
 */
final class UnreadableResponse extends \RuntimeException
{
}
