<?php

namespace App\Weather;

enum SourceStatus: string
{
    /** Relevé obtenu à l'instant. */
    case Fresh = 'fresh';
    /** La source ne répond pas : dernier relevé valable gardé en mémoire. */
    case Stale = 'stale';
    /** La source ne répond pas et aucun relevé récent n'est gardé. */
    case Unavailable = 'unavailable';
}
