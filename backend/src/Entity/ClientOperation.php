<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * BL-142 (phase B) — une écriture d'encodage déjà appliquée, reconnue par l'identifiant que l'appareil lui a donné.
 * Écrite en SQL par ClientOperationStore, dans la transaction de l'écriture elle-même. Ni contenu, ni réponse : seulement
 * une empreinte de la demande et l'identifiant de l'élément produit. Supprimée après 30 jours.
 */
#[ORM\Entity]
#[ORM\Table(name: 'client_operation')]
#[ORM\Index(name: 'idx_client_operation_created', columns: ['created_at'])]
class ClientOperation
{
    #[ORM\Id]
    #[ORM\Column(length: 36, options: ['fixed' => true])]
    public string $id;

    #[ORM\Column]
    public int $userId;

    #[ORM\Column]
    public int $missionId;

    #[ORM\Column(length: 64, options: ['fixed' => true])]
    public string $fingerprint;

    #[ORM\Column(nullable: true)]
    public ?int $resultId = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;
}
