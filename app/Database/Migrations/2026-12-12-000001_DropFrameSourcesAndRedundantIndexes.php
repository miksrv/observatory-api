<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Shrink the two biggest tables (19 GB in all, 2026-12-11) without losing data.
 *
 *  - `frame_sources` held only (frame_id, source_id) pairs, the same ones `source_observations`
 *    keeps under its unique key uk_srcobs_frame_source: 18.8 M rows, 7 GB. Every reader now asks
 *    `source_observations`.
 *  - Three `source_observations` indexes nothing needs (3–4 GB):
 *    idx_srcobs_source (source_id) is the prefix of idx_srcobs_lightcurve (source_id, obs_time),
 *    idx_srcobs_frame (frame_id) the prefix of uk_srcobs_frame_source (frame_id, source_id), and
 *    no query filters on obs_time without source_id (idx_srcobs_time). The foreign keys on
 *    source_id and frame_id keep an index each: the two composite ones.
 *
 * DROP TABLE and DROP INDEX are in-place, near-instant changes. down() rebuilds both, which on
 * a full database copies 18 M rows in one statement: past the shared hosting's time limits, so
 * roll production back from a backup instead.
 */
class DropFrameSourcesAndRedundantIndexes extends Migration
{
    private const DROPPED_INDEXES = [
        'idx_srcobs_source' => '(source_id)',
        'idx_srcobs_frame'  => '(frame_id)',
        'idx_srcobs_time'   => '(obs_time)',
    ];

    public function up(): void
    {
        $this->forge->dropTable('frame_sources', true);

        foreach (array_keys(self::DROPPED_INDEXES) as $index) {
            $this->db->query("DROP INDEX IF EXISTS {$index} ON source_observations");
        }
    }

    public function down(): void
    {
        foreach (self::DROPPED_INDEXES as $index => $columns) {
            $this->db->query("CREATE INDEX IF NOT EXISTS {$index} ON source_observations {$columns}");
        }

        $this->forge->addField([
            'id'         => ['type' => 'CHAR', 'constraint' => 24],
            'frame_id'   => ['type' => 'CHAR', 'constraint' => 24],
            'source_id'  => ['type' => 'CHAR', 'constraint' => 24],
            'created_at' => ['type' => 'DATETIME', 'null' => true, 'default' => null],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('frame_id', false, false, 'idx_frmsrc_frame');
        $this->forge->addKey('source_id', false, false, 'idx_frmsrc_source');
        $this->forge->addUniqueKey(['frame_id', 'source_id'], 'uk_frame_source');
        $this->forge->addForeignKey('frame_id', 'frames', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('source_id', 'sources', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('frame_sources', true);
        $this->db->query('ALTER TABLE `frame_sources` MODIFY `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP');

        // An observation's own id is unique, so it serves as the link's id.
        $this->db->query(
            'INSERT INTO frame_sources (id, frame_id, source_id, created_at)'
            . ' SELECT id, frame_id, source_id, created_at FROM source_observations'
        );
    }
}
