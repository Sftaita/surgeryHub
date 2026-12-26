<?php

namespace App\Enum;

/**
 * D-194 — statut d'un poste libre (`FreeSchedulePost`) : une plage opératoire récurrente sans
 * chirurgien désigné. Les transitions passent exclusivement par les endpoints dédiés
 * `/deactivate` et `/reactivate` (jamais par le PATCH générique).
 *
 * Fin de validité (date de fin passée) : état dérivé, pas un statut.
 *
 * Colonne VARCHAR(16) : ajouter un cas ne demande aucune migration.
 */
enum FreePostStatus: string
{
    case ACTIVE = 'ACTIVE';
    case INACTIVE = 'INACTIVE';
}
