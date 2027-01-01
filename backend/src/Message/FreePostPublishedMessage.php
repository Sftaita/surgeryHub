<?php

namespace App\Message;

/** D-194 (D-13) — un poste libre vient d'être créé ou réactivé : à annoncer aux chirurgiens du site. */
final class FreePostPublishedMessage
{
    public function __construct(
        public readonly int $freePostId,
        public readonly string $operationId,
    ) {
    }
}
