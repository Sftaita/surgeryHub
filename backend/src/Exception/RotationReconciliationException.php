<?php

namespace App\Exception;

/**
 * D-197 (BL-123) — the rotation reconciliation refuses to write: the validated plan changed, a
 * correction is blocked, or a journal cannot be reverted. Nothing has been written.
 */
final class RotationReconciliationException extends \RuntimeException
{
}
