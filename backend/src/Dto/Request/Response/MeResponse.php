<?php
// src/Dto/Response/MeResponse.php

namespace App\Dto\Request\Response;

final class MeResponse
{
    /**
     * @param array<int, array{id:int, name:string, timezone:string}> $sites
     */
    public function __construct(
        public int $id,
        public string $email,
        public ?string $firstname,
        public ?string $lastname,
        public ?string $phone,
        public ?string $profilePictureUrl,
        public string $role, // INSTRUMENTIST | SURGEON | MANAGER | ADMIN
        public ?InstrumentistProfileResponse $instrumentistProfile,
        public array $sites,
        public ?int $activeSiteId,
        public bool $instrumentistOnboardingCompleted,
        /** BL-142 — les saisies d'encodage sont gardées sur l'appareil jusqu'à leur confirmation. */
        public bool $encodingOfflineEnabled = false,
    ) {}
}