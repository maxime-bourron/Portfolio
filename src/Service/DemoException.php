<?php

namespace App\Service;

/** Erreur renvoyée par l'orchestrateur de démos (ou impossibilité de le joindre). */
final class DemoException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $codeErreur,
        string $message = '',
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message !== '' ? $message : $codeErreur);
    }
}
