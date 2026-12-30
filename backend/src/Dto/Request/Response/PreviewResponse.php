<?php

namespace App\Dto\Request\Response;

final class PreviewResponse
{
    /** @param PreviewLineResponse[] $lines */
    public function __construct(
        public array $lines,
        public PreviewSummaryResponse $summary,
        public string $previewVersion,
        public string $generatedAt,
        /** @var list<array<string, mixed>> D-198 — adjustments kept but whose line no longer exists or is locked */
        public array $unresolvedAdjustments = [],
    ) {
    }
}
