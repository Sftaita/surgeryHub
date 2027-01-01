<?php

namespace App\Service\Operation;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Clock;
use Symfony\Contracts\Service\ResetInterface;

/**
 * BL-142 (phase B) — l'opération portée par la requête en cours (en-tête X-Operation-Id) et le registre des
 * opérations déjà appliquées. Sans en-tête, ce service ne fait rien : les écrans plus anciens sont inchangés.
 *
 * MissionEncodingLock inscrit l'opération sous le verrou de la mission et dans la transaction de l'écriture : les
 * deux sont enregistrées, ou aucune.
 */
class ClientOperationStore implements ResetInterface
{
    public const RETENTION_DAYS = 30;

    /** @var array{id: string, userId: int, missionId: int, fingerprint: string}|null */
    private ?array $current = null;
    private bool $recorded = false;

    public function __construct(private readonly Connection $connection) {}

    public function begin(string $id, int $userId, int $missionId, string $fingerprint): void
    {
        $this->current = ['id' => $id, 'userId' => $userId, 'missionId' => $missionId, 'fingerprint' => $fingerprint];
        $this->recorded = false;
    }

    public function current(): ?string
    {
        return $this->current['id'] ?? null;
    }

    public function reset(): void
    {
        $this->current = null;
        $this->recorded = false;
    }

    /**
     * Résultat de l'opération en cours si elle a déjà été appliquée ; null sinon.
     *
     * @return array{resultId: ?int}|null
     * @throws OperationIdReusedException même identifiant pour une autre personne, une autre mission ou un autre contenu
     */
    public function applied(): ?array
    {
        if ($this->current === null) {
            return null;
        }
        $row = $this->connection->fetchAssociative('SELECT user_id, mission_id, fingerprint, result_id FROM client_operation WHERE id = ?', [$this->current['id']]);
        if ($row === false) {
            return null;
        }
        if ((int) $row['user_id'] !== $this->current['userId'] || (int) $row['mission_id'] !== $this->current['missionId']
            || !hash_equals((string) $row['fingerprint'], $this->current['fingerprint'])) {
            throw new OperationIdReusedException();
        }

        return ['resultId' => $row['result_id'] !== null ? (int) $row['result_id'] : null];
    }

    /** Sous le verrou de la mission, dans la transaction de l'écriture ; un doublon concurrent échoue sur la clé. */
    public function recordInTransaction(mixed $result): void
    {
        if ($this->current === null || $this->recorded) {
            return;
        }
        $this->connection->insert('client_operation', [
            'id'          => $this->current['id'],
            'user_id'     => $this->current['userId'],
            'mission_id'  => $this->current['missionId'],
            'fingerprint' => $this->current['fingerprint'],
            'result_id'   => is_object($result) && method_exists($result, 'getId') ? $result->getId() : null,
            'created_at'  => Clock::get()->now()->format('Y-m-d H:i:s'),
        ]);
        $this->recorded = true;
    }

    /**
     * @param list<string> $ids
     * @return list<string> ceux que le serveur n'a jamais appliqués pour cette personne et cette mission
     */
    public function missing(array $ids, int $userId, int $missionId): array
    {
        $known = $ids === [] ? [] : $this->connection->fetchFirstColumn(
            'SELECT id FROM client_operation WHERE id IN (?) AND user_id = ? AND mission_id = ?',
            [$ids, $userId, $missionId],
            [ArrayParameterType::STRING],
        );

        return array_values(array_diff($ids, $known));
    }

    public function purge(): void
    {
        $this->connection->executeStatement(
            'DELETE FROM client_operation WHERE created_at < ? LIMIT 200',
            [Clock::get()->now()->modify('-' . self::RETENTION_DAYS . ' days')->format('Y-m-d H:i:s')],
        );
    }
}
