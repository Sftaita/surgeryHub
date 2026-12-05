<?php

namespace App\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Release de repli D-192 (branche rollback/fb82cd4-d192-compat, jamais fusionnée) — code de
 * fb82cd4 exécuté sur le schéma migré par Version20261204150000, où les références des lignes de
 * calcul financier vers les interventions et le matériel sont ON DELETE SET NULL. Sans ce garde,
 * ce code supprimerait sans aucun contrôle financier un élément qu'une ligne de calcul référence
 * (la base ne l'en empêche plus) : il rétablit donc le comportement d'avant la migration — refus —
 * en 409 explicite au lieu d'un 500. Les suppressions contrôlées sont celles de D-192.
 */
final class FinancialReferenceDeletionGuard
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /** @param int[] $interventionIds @param int[] $materialLineIds */
    public function assertNotReferenced(array $interventionIds, array $materialLineIds): void
    {
        $count = (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM financial_calculation_line WHERE mission_intervention_id IN (?) OR material_line_id IN (?)',
            [$interventionIds ?: [0], $materialLineIds ?: [0]],
            [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER],
        );
        if ($count > 0) {
            throw new ConflictHttpException("Cet élément figure dans un calcul financier : il ne peut pas être supprimé dans cette version de repli. Rien n'a été supprimé.");
        }
    }
}
