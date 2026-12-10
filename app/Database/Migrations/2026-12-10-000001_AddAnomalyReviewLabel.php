<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Add `anomaly_reviews.label`: what the reviewed detection was, a code from
 * App\Libraries\ReviewLabels (picked from a list in the web UI, unlike the free-text `note`,
 * which stays as an optional comment). Normalized so the reviews can label training data for a
 * real/bogus classifier. Reviews made before this keep their note and have no label (NULL).
 */
class AddAnomalyReviewLabel extends Migration
{
    public function up(): void
    {
        if (! $this->db->fieldExists('label', 'anomaly_reviews')) {
            $this->forge->addColumn('anomaly_reviews', [
                'label' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 32,
                    'null'       => true,
                    'after'      => 'anomaly_type',
                ],
            ]);
        }

        $this->db->query('CREATE INDEX IF NOT EXISTS idx_anomaly_reviews_label ON anomaly_reviews (label)');
    }

    public function down(): void
    {
        $this->db->query('DROP INDEX IF EXISTS idx_anomaly_reviews_label ON anomaly_reviews');
        $this->forge->dropColumn('anomaly_reviews', 'label');
    }
}
