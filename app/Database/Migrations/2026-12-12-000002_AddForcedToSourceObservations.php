<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Add `source_observations.forced`: 1 when the row is forced photometry at a catalog position
 * (observatory-pipeline's forced_photometry.py), not a detection. Before this the pipeline
 * dropped the flag on the wire, and a forced row could only be guessed from `elongation = 1`.
 * Older rows stay 0; `php spark observations:purge-forced` finds the old forced rows by that guess.
 *
 * Appended as the last column without AFTER, so MariaDB 10.3+ / MySQL 8.0.12+ add it instantly
 * instead of copying the 18 M-row table.
 */
class AddForcedToSourceObservations extends Migration
{
    public function up(): void
    {
        if (! $this->db->fieldExists('forced', 'source_observations')) {
            $this->db->query('ALTER TABLE source_observations ADD COLUMN forced TINYINT(1) NOT NULL DEFAULT 0');
        }
    }

    public function down(): void
    {
        if ($this->db->fieldExists('forced', 'source_observations')) {
            $this->forge->dropColumn('source_observations', 'forced');
        }
    }
}
